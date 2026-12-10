<?php
namespace InquiryWarden\Testing;

use InquiryWarden\Adapters\Registry;
use InquiryWarden\Database\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 25: spam protection detection (CAPTCHA widgets, quiz, honeypot, Akismet).
 * Read-only: nothing is solved, bypassed or sent; secrets are never read.
 */
final class Protection {

	public const TYPES = array( 'recaptcha', 'hcaptcha', 'turnstile', 'quiz', 'honeypot', 'akismet' );

	/** Types a visitor's page is expected to contain when they are configured. */
	public const PAGE_TYPES = array( 'recaptcha', 'hcaptcha', 'turnstile', 'quiz' );

	/** XPath signatures of widgets in page HTML (the worker uses CSS equivalents in the rendered page). */
	private const XPATH = array(
		'recaptcha' => "//*[contains(concat(' ',normalize-space(@class),' '),' g-recaptcha ')] | //iframe[contains(@src,'recaptcha')] | //script[contains(@src,'recaptcha')]",
		'hcaptcha'  => "//*[contains(concat(' ',normalize-space(@class),' '),' h-captcha ')] | //iframe[contains(@src,'hcaptcha')] | //script[contains(@src,'hcaptcha')]",
		'turnstile' => "//*[contains(concat(' ',normalize-space(@class),' '),' cf-turnstile ')] | //iframe[contains(@src,'challenges.cloudflare')] | //script[contains(@src,'turnstile')]",
		'quiz'      => "//*[contains(concat(' ',normalize-space(@class),' '),' wpcf7-quiz ')] | //input[starts-with(@name,'quiz')]",
		'honeypot'  => "//input[contains(translate(@name,'HONEYPT','honeypt'),'honeypot') or translate(@name,'HP','hp')='hp']",
	);

	public static function label( string $type ): string {
		$labels = array(
			'recaptcha' => __( 'Google reCAPTCHA', 'inquiry-warden' ),
			'hcaptcha'  => __( 'hCaptcha', 'inquiry-warden' ),
			'turnstile' => __( 'Cloudflare Turnstile', 'inquiry-warden' ),
			'quiz'      => __( 'Quiz question', 'inquiry-warden' ),
			'honeypot'  => __( 'Honeypot field', 'inquiry-warden' ),
			'akismet'   => __( 'Akismet spam filter', 'inquiry-warden' ),
		);
		return $labels[ $type ] ?? $type;
	}

	/**
	 * Protection types found in page HTML.
	 *
	 * @return array<int,string>
	 */
	public static function detect_dom( \DOMXPath $xp ): array {
		$found = array();
		foreach ( self::XPATH as $type => $query ) {
			$nodes = @$xp->query( $query ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- static queries; failure just means "not found".
			if ( $nodes && $nodes->length > 0 ) {
				$found[] = $type;
			}
		}
		return $found;
	}

	/**
	 * Keep only known types (anything else from a worker is dropped).
	 *
	 * @param mixed $list
	 * @return array<int,string>
	 */
	public static function sanitize_types( $list ): array {
		return is_array( $list ) ? array_values( array_unique( array_intersect( array_map( 'strval', $list ), self::TYPES ) ) ) : array();
	}

	/**
	 * Configured protections from the builder plus what the newest test saw.
	 *
	 * @return array<string,mixed>
	 */
	public static function for_form( int $form_id ): array {
		$form = Db::row( 'SELECT builder, external_id FROM {forms} WHERE id = %d', array( $form_id ) );
		$out  = array(
			'form_id' => $form_id,
			'configured' => array(),
			'seen' => array(),
			'run_id' => null,
			'engine' => null,
			'checked_at' => null,
		);
		if ( ! $form ) {
			return $out;
		}
		$adapter = Registry::get( (string) $form->builder );
		if ( $adapter && method_exists( $adapter, 'protections' ) ) {
			foreach ( (array) $adapter->protections( (string) $form->external_id ) as $p ) {
				$out['configured'][] = array(
					'type' => $p['type'],
					'label' => self::label( $p['type'] ),
					'source' => $p['source'],
				);
			}
		}
		$row = Db::row( "SELECT c.evidence_json, r.id AS run_id, r.engine, r.finished_at FROM {test_checks} c JOIN {test_runs} r ON r.id = c.run_id WHERE r.form_id = %d AND c.check_key IN ('anti_spam','browser_antispam') AND r.status IN ('passed','warning','failed') ORDER BY r.id DESC, c.id DESC LIMIT 1", array( $form_id ) );
		if ( $row ) {
			$ev  = $row->evidence_json ? (array) json_decode( $row->evidence_json, true ) : array();
			$not = self::sanitize_types( $ev['not_loaded'] ?? array() );
			foreach ( self::sanitize_types( $ev['types'] ?? array() ) as $t ) {
				$out['seen'][] = array(
					'type' => $t,
					'label' => self::label( $t ),
					'loaded' => 'browser' === $row->engine ? ! in_array( $t, $not, true ) : null,
				);
			}
			$out['run_id']     = (int) $row->run_id;
			$out['engine']     = (string) $row->engine;
			$out['checked_at'] = $row->finished_at ? gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $row->finished_at . ' UTC' ) ) : null;
		}
		return $out;
	}
}
