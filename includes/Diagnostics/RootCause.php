<?php
namespace InquiryWarden\Diagnostics;

use InquiryWarden\Database\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 51: ranked, plain-language explanations of why a problem probably happened, with steps to fix it.
 * A fixed knowledge base: every cause has a base weight, words in the problem text that raise it, and site facts
 * (Facts) that raise it. Nothing is guessed by a remote service. Each suggestion says which evidence it used.
 */
final class RootCause {

	private const MAX = 5;

	/** @return array<string,array<int,array<string,mixed>>> the cause knowledge base (also used by the troubleshooting guides) */
	public static function knowledge(): array {
		return self::kb();
	}

	/**
	 * Cause definitions per category. Keys: t = title, s = steps, b = base score, x = regex => extra score on the
	 * lower-cased problem text, f = fact => extra score (a leading "!" means the fact is absent).
	 *
	 * @return array<string,array<int,array<string,mixed>>>
	 */
	private static function kb(): array {
		return array(
			'availability' => array(
				array(
					'id' => 'maintenance_mode',
					'b' => 15,
					'x' => array( '/503|maintenance|briefly unavailable/' => 45 ),
					'f' => array( 'maintenance_plugin' => 25 ),
					't' => __( 'The site is in maintenance or "coming soon" mode', 'inquiry-warden' ),
					's' => array( __( 'Turn off maintenance or coming-soon mode (plugin setting or a .maintenance file in the WordPress folder).', 'inquiry-warden' ), __( 'Open the page in a private window to see what visitors see.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'page_missing',
					'b' => 10,
					'x' => array( '/404|not found|\bgone\b|410/' => 55 ),
					't' => __( 'The page was deleted, unpublished or its address changed', 'inquiry-warden' ),
					's' => array( __( 'Check the page is published and the address in the form location is still right.', 'inquiry-warden' ), __( 'Open Settings > Permalinks and press Save to refresh the address rules.', 'inquiry-warden' ), __( 'Add a redirect if the page moved.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'server_error',
					'b' => 10,
					'x' => array( '/\b(500|502|504)\b|server error|fatal|bad gateway/' => 55 ),
					'f' => array( 'wp_debug' => 5 ),
					't' => __( 'The website itself is failing (a server or PHP error)', 'inquiry-warden' ),
					's' => array( __( 'Look at the PHP error log of your hosting for the exact error.', 'inquiry-warden' ), __( 'Deactivate the plugin or theme you updated most recently and test again.', 'inquiry-warden' ), __( 'Ask your host whether memory or CPU limits were reached.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'slow_host',
					'b' => 10,
					'x' => array( '/timed? ?out|too long|slow|speed|took/' => 50 ),
					'f' => array( '!cache_plugin' => 10 ),
					't' => __( 'The page is too slow for the checker', 'inquiry-warden' ),
					's' => array( __( 'Turn on page caching (a caching plugin or your host\'s cache).', 'inquiry-warden' ), __( 'Check for heavy plugins and large images on that page.', 'inquiry-warden' ), __( 'Ask your host if the server is overloaded.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'ssl_problem',
					'b' => 5,
					'x' => array( '/ssl|certificate|tls|https/' => 55 ),
					'f' => array( '!https' => 15 ),
					't' => __( 'The secure connection (HTTPS certificate) has a problem', 'inquiry-warden' ),
					's' => array( __( 'Check the certificate has not expired and covers this exact domain name.', 'inquiry-warden' ), __( 'Make the site address in Settings > General use https.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'firewall_blocks',
					'b' => 10,
					'x' => array( '/403|forbidden|blocked|denied|rate limit|too many/' => 40 ),
					'f' => array( 'security_plugin' => 25 ),
					't' => __( 'A firewall or security plugin is blocking the checker', 'inquiry-warden' ),
					's' => array( __( 'Allow the address of your own server (or the checker) in the firewall or security plugin.', 'inquiry-warden' ), __( 'Check the logs of the security plugin for blocked requests from this site.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'login_wall',
					'b' => 5,
					'x' => array( '/401|login|private|password/' => 55 ),
					't' => __( 'The page needs a login or a password', 'inquiry-warden' ),
					's' => array( __( 'Make the page public, or exclude it from monitoring.', 'inquiry-warden' ) ),
				),
			),
			'rendering' => array(
				array(
					'id' => 'form_removed',
					'b' => 15,
					'x' => array( '/form (was )?not (found|rendered|shown)|no form|missing form|shortcode|not rendered/' => 45 ),
					't' => __( 'The form was removed from the page, or its shortcode or block is broken', 'inquiry-warden' ),
					's' => array( __( 'Open the page in the editor and check the form shortcode or block is still there.', 'inquiry-warden' ), __( 'Check the form still exists in your form plugin and its ID did not change.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'stale_cache',
					'b' => 10,
					'x' => array( '/not (found|shown)|missing/' => 10 ),
					'f' => array( 'cache_plugin' => 35 ),
					't' => __( 'An old cached copy of the page is being served', 'inquiry-warden' ),
					's' => array( __( 'Clear the page cache (your caching plugin and your host\'s cache).', 'inquiry-warden' ), __( 'Exclude the form page from caching if the problem returns.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'field_or_button_missing',
					'b' => 10,
					'x' => array( '/submit button|field/' => 40 ),
					't' => __( 'A field or the submit button was changed or removed in the form', 'inquiry-warden' ),
					's' => array( __( 'Open the form in its editor and compare it with the last known good version (see Form Changes).', 'inquiry-warden' ), __( 'Restore the missing field or button.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'theme_hides_form',
					'b' => 10,
					't' => __( 'The theme or custom CSS hides the form', 'inquiry-warden' ),
					's' => array( __( 'Check for custom CSS that hides forms or buttons.', 'inquiry-warden' ), __( 'Preview the page with a default theme to compare.', 'inquiry-warden' ) ),
				),
			),
			'javascript' => array(
				array(
					'id' => 'optimizer_breaks_js',
					'b' => 15,
					'f' => array( 'optimizer_plugin' => 40 ),
					't' => __( 'A speed plugin is combining or delaying scripts and breaks the form', 'inquiry-warden' ),
					's' => array( __( 'In the speed plugin, exclude the form plugin\'s scripts and jQuery from minify, combine and delay/defer.', 'inquiry-warden' ), __( 'Clear the cache and test again.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'jquery_missing',
					'b' => 5,
					'x' => array( '/jquery|\$ is not|\$\(/' => 55 ),
					't' => __( 'jQuery is missing or loaded twice', 'inquiry-warden' ),
					's' => array( __( 'Make sure only one copy of jQuery is loaded and it loads before the form scripts.', 'inquiry-warden' ), __( 'Check the theme did not remove WordPress\'s own jQuery.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'plugin_conflict',
					'b' => 25,
					'x' => array( '/uncaught|typeerror|referenceerror|is not a function/' => 20 ),
					't' => __( 'Another plugin\'s script conflicts with the form', 'inquiry-warden' ),
					's' => array( __( 'Deactivate other plugins one at a time and test the form after each.', 'inquiry-warden' ), __( 'Look at the browser console (F12) on the form page for the file name in the error.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'theme_script_error',
					'b' => 15,
					't' => __( 'A theme script has an error', 'inquiry-warden' ),
					's' => array( __( 'Switch temporarily to a default theme and test again.', 'inquiry-warden' ) ),
				),
			),
			'ajax' => array(
				array(
					'id' => 'security_blocks_ajax',
					'b' => 10,
					'x' => array( '/403|forbidden|rest_forbidden|blocked/' => 30 ),
					'f' => array( 'security_plugin' => 30 ),
					't' => __( 'A security plugin or firewall blocks the form\'s request', 'inquiry-warden' ),
					's' => array( __( 'Allow admin-ajax.php and /wp-json/ in your firewall and security plugin.', 'inquiry-warden' ), __( 'Check the security plugin\'s log for blocked requests.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'rest_disabled',
					'b' => 10,
					'x' => array( '/rest_|wp-json|no_route|rest api/' => 45 ),
					't' => __( 'The WordPress REST API is disabled or not reachable', 'inquiry-warden' ),
					's' => array( __( 'Check that no plugin disables the REST API.', 'inquiry-warden' ), __( 'Open /wp-json/ on your site; it should show data, not an error.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'cached_nonce',
					'b' => 10,
					'x' => array( '/nonce|expired|403|400/' => 30 ),
					'f' => array( 'cache_plugin' => 25 ),
					't' => __( 'A cached page contains an expired security token', 'inquiry-warden' ),
					's' => array( __( 'Exclude the form page from page caching, or shorten the cache lifetime to under 12 hours.', 'inquiry-warden' ), __( 'Clear the cache.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'plain_permalinks',
					'b' => 5,
					'f' => array( 'permalinks_plain' => 40 ),
					't' => __( 'Permalinks are set to "Plain", which can break the REST API', 'inquiry-warden' ),
					's' => array( __( 'Open Settings > Permalinks, choose "Post name" and save.', 'inquiry-warden' ) ),
				),
			),
			'validation' => array(
				array(
					'id' => 'required_field_changed',
					'b' => 15,
					'x' => array( '/required|is required|empty|please fill/' => 45 ),
					't' => __( 'A field became required or its rules changed', 'inquiry-warden' ),
					's' => array( __( 'Check the form field settings for newly required fields.', 'inquiry-warden' ), __( 'Check the test uses valid sample data for every required field.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'format_rule',
					'b' => 10,
					'x' => array( '/invalid|format|must (be|contain)/' => 40 ),
					't' => __( 'A field format rule (email, phone, number) rejects the test data', 'inquiry-warden' ),
					's' => array( __( 'Compare the field rules with the sample data used by the test.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'custom_validation',
					'b' => 10,
					't' => __( 'A custom validation add-on or code snippet rejects the submission', 'inquiry-warden' ),
					's' => array( __( 'Look for add-ons or code that change validation (for example a "validate" filter in your theme).', 'inquiry-warden' ) ),
				),
			),
			'captcha' => array(
				array(
					'id' => 'captcha_keys',
					'b' => 15,
					'x' => array( '/key|secret|invalid|domain/' => 40 ),
					't' => __( 'The captcha keys are wrong, or the domain is not registered with the captcha service', 'inquiry-warden' ),
					's' => array( __( 'Enter the site key and secret again and make sure this domain is registered.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'captcha_script_blocked',
					'b' => 10,
					'x' => array( '/load|blocked|script|widget/' => 35 ),
					'f' => array( 'optimizer_plugin' => 15 ),
					't' => __( 'The captcha script does not load (blocked, delayed or removed)', 'inquiry-warden' ),
					's' => array( __( 'Exclude the captcha script from delay/defer and from cookie or privacy blockers.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'captcha_blocks_test',
					'b' => 30,
					'f' => array( 'captcha_plugin' => 10 ),
					't' => __( 'The captcha blocks automated tests by design', 'inquiry-warden' ),
					's' => array( __( 'Use the captcha provider\'s test keys on a staging copy, or accept that this form cannot be fully tested automatically.', 'inquiry-warden' ) ),
				),
			),
			'wp_mail' => array(
				array(
					'id' => 'no_smtp',
					'b' => 20,
					'f' => array( '!smtp_plugin' => 25 ),
					'x' => array( '/mail\(\)|could not instantiate|function.*disabled|not sent/' => 25 ),
					't' => __( 'WordPress sends mail without a proper mail service (no SMTP plugin)', 'inquiry-warden' ),
					's' => array( __( 'Install an SMTP or email-service plugin and connect it to a real mailbox or mail provider.', 'inquiry-warden' ), __( 'Send a test email from Settings > Email test.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'smtp_misconfigured',
					'b' => 10,
					'f' => array( 'smtp_plugin' => 20 ),
					't' => __( 'The SMTP plugin is installed but its settings are wrong', 'inquiry-warden' ),
					's' => array( __( 'Open the SMTP plugin settings and re-check host, port, encryption, username and password.', 'inquiry-warden' ), __( 'Use its own "send test email" button.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'sender_not_authorized',
					'b' => 15,
					'x' => array( '/from|sender|spf|dkim|dmarc|reject|unauthori[sz]ed/' => 35 ),
					't' => __( 'The sender address is not allowed to send for your domain', 'inquiry-warden' ),
					's' => array( __( 'Use a "From" address on your own domain.', 'inquiry-warden' ), __( 'Set up SPF, DKIM and DMARC records (see Settings > DNS check).', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'goes_to_spam',
					'b' => 15,
					'x' => array( '/spam|junk|did not arrive|not (received|delivered)|missing/' => 45 ),
					't' => __( 'The email was sent but landed in spam or was dropped', 'inquiry-warden' ),
					's' => array( __( 'Check the spam folder of the recipient.', 'inquiry-warden' ), __( 'Add the sender to the recipient\'s allow list and fix SPF/DKIM/DMARC.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'wrong_recipient',
					'b' => 10,
					'x' => array( '/recipient|to address|invalid address/' => 40 ),
					't' => __( 'The recipient address in the form\'s mail settings is wrong', 'inquiry-warden' ),
					's' => array( __( 'Open the form\'s mail settings and check the "To" address.', 'inquiry-warden' ) ),
				),
			),
			'smtp' => array(
				array(
					'id' => 'bad_credentials',
					'b' => 10,
					'x' => array( '/auth|password|535|login|credential|denied/' => 55 ),
					't' => __( 'The SMTP username or password is wrong or was changed', 'inquiry-warden' ),
					's' => array( __( 'Re-enter the SMTP username and password (many providers need an app password).', 'inquiry-warden' ), __( 'Check the mailbox was not locked or the password reset.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'port_or_encryption',
					'b' => 10,
					'x' => array( '/connect|port|ssl|tls|refused|timed? ?out|starttls/' => 45 ),
					't' => __( 'The port or encryption setting does not match the mail server', 'inquiry-warden' ),
					's' => array( __( 'Try port 587 with TLS, or 465 with SSL, as your provider documents.', 'inquiry-warden' ), __( 'Ask your host whether outgoing mail ports are blocked.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'provider_limit',
					'b' => 5,
					'x' => array( '/limit|quota|rate|too many|exceeded/' => 50 ),
					't' => __( 'The mail provider\'s sending limit was reached', 'inquiry-warden' ),
					's' => array( __( 'Check the provider dashboard for limits and blocked messages.', 'inquiry-warden' ), __( 'Wait for the limit to reset or upgrade the plan.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'app_not_allowed',
					'b' => 5,
					'x' => array( '/app password|less secure|oauth|2-?step|two-?factor/' => 55 ),
					't' => __( 'The provider requires an app password or OAuth sign-in', 'inquiry-warden' ),
					's' => array( __( 'Create an app password in the mail account security settings, or use the provider\'s API plugin.', 'inquiry-warden' ) ),
				),
			),
			'dns' => array(
				array(
					'id' => 'spf_missing',
					'b' => 5,
					'x' => array( '/spf/' => 60 ),
					't' => __( 'The SPF record is missing or does not include your mail service', 'inquiry-warden' ),
					's' => array( __( 'Add or fix the SPF TXT record so it lists your mail provider.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'dkim_missing',
					'b' => 5,
					'x' => array( '/dkim/' => 60 ),
					't' => __( 'The DKIM record is missing or wrong', 'inquiry-warden' ),
					's' => array( __( 'Publish the DKIM key your mail provider gives you as a TXT record.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'dmarc_missing',
					'b' => 5,
					'x' => array( '/dmarc/' => 60 ),
					't' => __( 'There is no DMARC policy', 'inquiry-warden' ),
					's' => array( __( 'Add a DMARC TXT record (start with a "none" policy and a report address).', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'domain_unresolved',
					'b' => 10,
					'x' => array( '/resolve|nxdomain|name or service|lookup/' => 55 ),
					't' => __( 'The domain name does not resolve', 'inquiry-warden' ),
					's' => array( __( 'Check the domain is registered, not expired, and its name servers are correct.', 'inquiry-warden' ), __( 'DNS changes can take up to 48 hours to spread.', 'inquiry-warden' ) ),
				),
			),
			'cloud' => array(
				array(
					'id' => 'pairing_expired',
					'b' => 15,
					'x' => array( '/pair|token|expired|signature|unauthori[sz]ed/' => 45 ),
					't' => __( 'The connection to the cloud service expired or was revoked', 'inquiry-warden' ),
					's' => array( __( 'Disconnect and connect the site again in Settings.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'network_blocked',
					'b' => 10,
					'x' => array( '/connect|timed? ?out|resolve|refused|unreachable/' => 40 ),
					't' => __( 'This server cannot reach the cloud service (network or firewall)', 'inquiry-warden' ),
					's' => array( __( 'Allow outgoing HTTPS requests from this server.', 'inquiry-warden' ), __( 'Check your host does not block outgoing connections.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'clock_skew',
					'b' => 5,
					'x' => array( '/clock|timestamp|skew|expired/' => 40 ),
					't' => __( 'The server clock is wrong', 'inquiry-warden' ),
					's' => array( __( 'Make sure the server time is correct (time sync / NTP).', 'inquiry-warden' ) ),
				),
			),
			'integration' => array(
				array(
					'id' => 'update_changed',
					'b' => 20,
					'x' => array( '/changed|updated|upgrade|version|deprecated/' => 30 ),
					't' => __( 'A recent plugin, theme or WordPress update changed behaviour', 'inquiry-warden' ),
					's' => array( __( 'Check which plugins or themes were updated recently and roll back the likely one on a copy of the site.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'permissions',
					'b' => 5,
					'x' => array( '/permission|denied|writable|not writable/' => 55 ),
					't' => __( 'A file or folder is not writable', 'inquiry-warden' ),
					's' => array( __( 'Check the uploads and plugin folders are writable by the web server.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'database_problem',
					'b' => 5,
					'x' => array( '/database|mysql|table|query/' => 55 ),
					't' => __( 'A database problem', 'inquiry-warden' ),
					's' => array( __( 'Check the database is reachable and has free space; ask your host to repair tables if needed.', 'inquiry-warden' ) ),
				),
				array(
					'id' => 'plugin_conflict_general',
					'b' => 20,
					't' => __( 'Another plugin conflicts with this one', 'inquiry-warden' ),
					's' => array( __( 'Deactivate other plugins one at a time to find the conflict.', 'inquiry-warden' ) ),
				),
			),
		);
	}

	/** @return array<string,string> fact => sentence used as evidence ("%s" = value) */
	private static function fact_text(): array {
		return array(
			'cache_plugin'       => /* translators: %s: plugin name */ __( 'A caching plugin is active (%s).', 'inquiry-warden' ),
			'optimizer_plugin'   => /* translators: %s: plugin name */ __( 'A speed or script-optimising plugin is active (%s).', 'inquiry-warden' ),
			'security_plugin'    => /* translators: %s: plugin name */ __( 'A security or firewall plugin is active (%s).', 'inquiry-warden' ),
			'maintenance_plugin' => /* translators: %s: plugin name */ __( 'A maintenance-mode plugin is active (%s).', 'inquiry-warden' ),
			'captcha_plugin'     => /* translators: %s: plugin name */ __( 'A captcha plugin is active (%s).', 'inquiry-warden' ),
			'smtp_plugin'        => /* translators: %s: plugin name */ __( 'A mail plugin is active (%s).', 'inquiry-warden' ),
			'!cache_plugin'      => __( 'No caching plugin was found.', 'inquiry-warden' ),
			'!smtp_plugin'       => __( 'No SMTP or mail-service plugin was found.', 'inquiry-warden' ),
			'!https'             => __( 'The site address does not use https.', 'inquiry-warden' ),
			'permalinks_plain'   => __( 'Permalinks are set to "Plain".', 'inquiry-warden' ),
			'wp_debug'           => __( 'WP_DEBUG is on, so PHP errors may be visible.', 'inquiry-warden' ),
		);
	}

	/**
	 * @param array<string,mixed>      $problem category, message, key (check key, optional)
	 * @param array<string,mixed>|null $facts injected for tests; defaults to this site's facts
	 * @return array<int,array<string,mixed>> causes ranked by likelihood: id, title, likelihood (high|medium|low), score, why[], steps[]
	 */
	public static function suggest( array $problem, ?array $facts = null ): array {
		$facts = $facts ?? Facts::collect();
		$cat   = (string) ( $problem['category'] ?? '' );
		$text  = strtolower( (string) ( $problem['message'] ?? '' ) . ' ' . (string) ( $problem['title'] ?? '' ) );
		$kb    = self::kb();
		if ( ! isset( $kb[ $cat ] ) ) {
			$cat = Categorizer::classify( $text, (string) ( $problem['key'] ?? '' ) );
		}
		$ft  = self::fact_text();
		$out = array();
		foreach ( $kb[ $cat ] as $c ) {
			$score = (int) $c['b'];
			$why   = array();
			foreach ( (array) ( $c['x'] ?? array() ) as $re => $add ) {
				if ( preg_match( $re, $text, $m ) ) {
					$score += (int) $add;
					/* translators: %s: a word from the error message */
					$why[] = sprintf( __( 'The problem text mentions "%s".', 'inquiry-warden' ), trim( $m[0] ) );
				}
			}
			foreach ( (array) ( $c['f'] ?? array() ) as $fact => $add ) {
				$neg = 0 === strpos( $fact, '!' );
				$key = $neg ? substr( $fact, 1 ) : $fact;
				$val = $facts[ $key ] ?? null;
				if ( $neg ? ! $val : (bool) $val ) {
					$score += (int) $add;
					$line   = $ft[ $fact ] ?? '';
					$why[]  = false !== strpos( $line, '%s' ) ? sprintf( $line, (string) $val ) : $line;
				}
			}
			$score = min( 95, $score );
			$out[] = array(
				'id'         => $c['id'],
				'title'      => $c['t'],
				'likelihood' => $score >= 65 ? 'high' : ( $score >= 40 ? 'medium' : 'low' ),
				'score'      => $score,
				'why'        => array_values( array_filter( $why ) ),
				'steps'      => $c['s'],
			);
		}
		usort( $out, static fn( $a, $b ) => $b['score'] <=> $a['score'] );
		$top = array_slice( array_filter( $out, static fn( $c ) => $c['score'] >= 15 ), 0, self::MAX );
		return array_values( $top ? $top : array_slice( $out, 0, 1 ) );
	}

	/**
	 * Causes for one alert: a test failure uses the form's latest failing checks; email alerts use the email categories.
	 *
	 * @param array<string,mixed> $alert from Alerts::get()
	 * @return array<int,array<string,mixed>>
	 */
	public static function for_alert( array $alert ): array {
		if ( 'test_failure' === $alert['kind'] ) {
			$p = self::for_form( (int) $alert['form_id'] );
			if ( $p ) {
				return $p;
			}
		}
		$kind_cat = array(
			'volume_drop' => 'rendering',
			'slow_down' => 'availability',
			'flapping' => 'availability',
			'tests_stale' => 'integration',
			'webhook_failing' => 'integration',
		);
		if ( isset( $kind_cat[ $alert['kind'] ] ) ) {
			$problem = array(
				'title' => (string) $alert['title'],
				'message' => (string) $alert['message'],
				'category' => $kind_cat[ $alert['kind'] ],
			);
			return array(
				array(
					'problem' => $problem + array( 'category_label' => Categorizer::label( $problem['category'] ) ),
					'causes' => self::suggest( $problem ),
				),
			);
		}
		$text    = (string) $alert['title'] . ' ' . (string) $alert['message'];
		$cat     = 'test_failure' === $alert['kind'] ? Categorizer::classify( $text ) : ( in_array( Categorizer::classify( $text ), array( 'smtp', 'dns', 'wp_mail' ), true ) ? Categorizer::classify( $text ) : 'wp_mail' );
		$problem = array(
			'title' => (string) $alert['title'],
			'message' => (string) $alert['message'],
			'category' => $cat,
		);
		return array(
			array(
				'problem' => $problem + array( 'category_label' => Categorizer::label( $cat ) ),
				'causes' => self::suggest( $problem ),
			),
		);
	}

	/**
	 * Causes for every failed or warning check of the form's latest finished test run.
	 *
	 * @return array<int,array<string,mixed>> each: problem {key,title,message,category,category_label,location_url}, causes[]
	 */
	public static function for_form( int $form_id ): array {
		$run = Db::var( "SELECT id FROM {test_runs} WHERE form_id = %d AND status IN ('passed','failed','warning') ORDER BY id DESC LIMIT 1", array( $form_id ) );
		if ( ! $run ) {
			return array();
		}
		$data = \InquiryWarden\Testing\Runner::get( (int) $run );
		$out  = array();
		foreach ( (array) ( $data['checks'] ?? array() ) as $c ) {
			if ( empty( $c['error_category'] ) ) {
				continue;
			}
			$problem = array(
				'key' => $c['key'],
				'title' => $c['title'],
				'message' => $c['message'],
				'category' => $c['error_category'],
			);
			$out[]   = array(
				'problem' => $problem + array(
					'category_label' => Categorizer::label( (string) $c['error_category'] ),
					'location_url' => $c['location_url'],
				),
				'causes'  => self::suggest( $problem ),
			);
		}
		return $out;
	}
}
