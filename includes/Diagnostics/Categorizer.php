<?php
namespace InquiryWarden\Diagnostics;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 50: puts every problem into one of a fixed set of plain-language categories.
 * Deterministic rules only (no guessing service, no network): first the strongest signals in the text, then the kind of check.
 */
final class Categorizer {

	/** Order matters: the first rule that matches wins. category => regex over the lower-cased text. */
	private const TEXT_RULES = array(
		'captcha'      => '/re-?captcha|h-?captcha|turnstile|captcha|anti-?spam token|honeypot/',
		'dns'          => '/could not resolve|name or service not known|nxdomain|getaddrinfo|dns (lookup|error|record|answer|check)|no (spf|dkim|dmarc) record|spf|dkim|dmarc|mx record/',
		'smtp'         => '/smtp|\b(535|534|550|553|554)\b.*(auth|relay|mailbox|rejected)|authentication (failed|unsuccessful)|could not connect to (the )?(mail|smtp)|connection refused.*\b(25|465|587)\b|starttls/',
		'wp_mail'      => '/wp_mail|phpmailer|mail could not be sent|notification email|email (was )?not (sent|delivered|received)|mail (handoff|failed)|did not arrive/',
		'javascript'   => '/uncaught|typeerror|referenceerror|syntaxerror|javascript error|console error|script error|is not a function|undefined is not/',
		'ajax'         => '/admin-ajax|xmlhttprequest|\bxhr\b|fetch failed|rest[_ ]api|wp-json|rest_(forbidden|no_route|invalid)|ajax/',
		'validation'   => '/validation|required field|is required|invalid (email|value|field|input)|must (be|contain)|please fill/',
		'rendering'    => '/form (was )?not (found|rendered|shown)|no form (on|found)|missing (form|field|submit)|shortcode|not rendered|submit button|fields? (is|are) missing|field.*not (found|present)/',
		'cloud'        => '/cloud|worker|pairing|signature (invalid|mismatch)|site token|connection to the (service|server)/',
		'availability' => '/\bhttp (status )?[45]\d\d\b|\b(404|500|502|503|504)\b|timed? ?out|unreachable|ssl|certificate|redirect|not reachable|connection (reset|refused)|page (is )?(down|unavailable)|slow response/',
	);

	/** Check key (or part of it) => category, used when the text gives no strong signal. */
	private const KEY_MAP = array(
		'page_availability'     => 'availability',
		'page_speed'            => 'availability',
		'server_responsiveness' => 'availability',
		'browser_page_load'     => 'availability',
		'form_present'          => 'rendering',
		'fields_present'        => 'rendering',
		'submit_present'        => 'rendering',
		'anti_spam'             => 'captcha',
		'browser_antispam'      => 'captcha',
		'captured'              => 'ajax',
		'submitted'             => 'ajax',
		'notification'          => 'wp_mail',
		'arrival'               => 'wp_mail',
		'form_security'         => 'integration',
		'synthetic_step'        => 'rendering',
		'synthetic_flow'        => 'rendering',
		'synthetic_group'       => 'rendering',
	);

	/** @return array<string,array{label:string,description:string}> */
	public static function all(): array {
		return array(
			'availability' => array(
				'label' => __( 'Page availability', 'inquiry-warden' ),
				'description' => __( 'The page with the form could not be reached, answered with an error or was too slow.', 'inquiry-warden' ),
			),
			'rendering'    => array(
				'label' => __( 'Form display', 'inquiry-warden' ),
				'description' => __( 'The form, a field or the submit button is missing or does not show.', 'inquiry-warden' ),
			),
			'javascript'   => array(
				'label' => __( 'JavaScript', 'inquiry-warden' ),
				'description' => __( 'A script on the page failed, which can stop the form from working.', 'inquiry-warden' ),
			),
			'ajax'         => array(
				'label' => __( 'Form sending (AJAX/REST)', 'inquiry-warden' ),
				'description' => __( 'The request that sends the form to the website failed or was blocked.', 'inquiry-warden' ),
			),
			'validation'   => array(
				'label' => __( 'Validation', 'inquiry-warden' ),
				'description' => __( 'The form refused the data (a required or invalid field).', 'inquiry-warden' ),
			),
			'captcha'      => array(
				'label' => __( 'Spam protection', 'inquiry-warden' ),
				'description' => __( 'A captcha or anti-spam check blocked or broke the form.', 'inquiry-warden' ),
			),
			'wp_mail'      => array(
				'label' => __( 'Email sending', 'inquiry-warden' ),
				'description' => __( 'WordPress could not send, or nobody received, the notification email.', 'inquiry-warden' ),
			),
			'smtp'         => array(
				'label' => __( 'Mail server (SMTP)', 'inquiry-warden' ),
				'description' => __( 'The mail server refused the login or the message, or could not be reached.', 'inquiry-warden' ),
			),
			'dns'          => array(
				'label' => __( 'Domain / DNS', 'inquiry-warden' ),
				'description' => __( 'A domain name did not resolve or its email records (SPF, DKIM, DMARC) are missing or wrong.', 'inquiry-warden' ),
			),
			'cloud'        => array(
				'label' => __( 'Cloud connection', 'inquiry-warden' ),
				'description' => __( 'The connection to the optional cloud service failed.', 'inquiry-warden' ),
			),
			'integration'  => array(
				'label' => __( 'Plugin / integration', 'inquiry-warden' ),
				'description' => __( 'Something inside the plugin or a form-builder integration, not matching a more specific category.', 'inquiry-warden' ),
			),
		);
	}

	public static function is_valid( string $c ): bool {
		return isset( self::all()[ $c ] );
	}

	public static function label( string $c ): string {
		return self::all()[ $c ]['label'] ?? ucfirst( str_replace( '_', ' ', $c ) );
	}

	/**
	 * @param string $text   message, title or error text
	 * @param string $key    optional check key (page_speed, form_present, ...)
	 */
	public static function classify( string $text, string $key = '' ): string {
		$t = strtolower( $text );
		foreach ( self::TEXT_RULES as $cat => $re ) {
			if ( preg_match( $re, $t ) ) {
				return $cat;
			}
		}
		if ( '' !== $key && isset( self::KEY_MAP[ $key ] ) ) {
			return self::KEY_MAP[ $key ];
		}
		return 'integration';
	}

	/**
	 * Category of a stored test check. A trustworthy category in the evidence (set by the plugin itself) wins for availability checks.
	 *
	 * @param array<string,mixed> $evidence
	 */
	public static function for_check( string $key, string $status, string $message, array $evidence = array() ): ?string {
		if ( ! in_array( $status, array( 'fail', 'warn' ), true ) ) {
			return null; // Only problems are categorised.
		}
		if ( isset( $evidence['category'] ) && in_array( $key, array( 'page_availability', 'browser_page_load' ), true ) ) {
			return 'availability';
		}
		// A check's own kind decides for presence checks even when the message mentions "form not found" etc.
		if ( in_array( $key, array( 'page_availability', 'page_speed', 'server_responsiveness', 'browser_page_load' ), true ) ) {
			return 'availability';
		}
		return self::classify( $message, $key );
	}
}
