<?php
namespace InquiryWarden;

use InquiryWarden\Adapters\Registry;
use InquiryWarden\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 81: the small public extension API (version 1.0). Existing context keys will not be renamed or removed.
 */
final class Sdk {

	public const VERSION    = '1.0';
	public const MAX_CHECKS = 10;

	/** @var array<string,array{title:string,cb:callable}> */
	private static $checks = array();
	/** @var bool */
	private static $loaded = false;

	/** Fires `inqw_register_checks` once so other plugins can register. */
	private static function load(): void {
		if ( self::$loaded ) {
			return;
		}
		self::$loaded = true;
		/**
		 * Register custom checks here with inqw_register_check().
		 */
		do_action( 'inqw_register_checks' );
	}

	public static function register_check( string $key, string $title, callable $cb ): bool {
		if ( ! preg_match( '/^[a-z0-9_]{2,30}$/', $key ) || isset( self::$checks[ $key ] ) || count( self::$checks ) >= self::MAX_CHECKS || '' === trim( $title ) ) {
			Logger::warning( 'Custom check rejected', array( 'key' => mb_substr( $key, 0, 40 ) ), 'integration', 'sdk' );
			return false;
		}
		self::$checks[ $key ] = array(
			'title' => mb_substr( sanitize_text_field( $title ), 0, 120 ),
			'cb' => $cb,
		);
		return true;
	}

	/** @return array<string,array{title:string,cb:callable}> */
	public static function checks(): array {
		self::load();
		return self::$checks;
	}

	/** Test helper: forget registrations. */
	public static function reset(): void {
		self::$checks = array();
		self::$loaded = false;
	}

	/**
	 * Run every custom check; each result is normalised into the standard check shape. Never throws.
	 *
	 * @param array<string,mixed> $ctx url, html, form_html, markers, fields
	 * @return array<int,array<string,mixed>>
	 */
	public static function run_checks( array $ctx ): array {
		$out = array();
		foreach ( self::checks() as $key => $c ) {
			$t0     = microtime( true );
			$status = 'warn';
			$msg    = __( 'This custom check returned something Inquiry Warden could not read.', 'inquiry-warden' );
			$title  = $c['title'];
			$ev     = array();
			try {
				$r = ( $c['cb'] )( $ctx );
				if ( is_array( $r ) && isset( $r['status'] ) && in_array( $r['status'], array( 'pass', 'warn', 'fail' ), true ) && isset( $r['message'] ) && is_string( $r['message'] ) ) {
					$status = $r['status'];
					$msg    = wp_strip_all_tags( $r['message'] );
					if ( ! empty( $r['title'] ) && is_string( $r['title'] ) ) {
						$title = mb_substr( sanitize_text_field( $r['title'] ), 0, 120 );
					}
					foreach ( array_slice( (array) ( $r['evidence'] ?? array() ), 0, 10, true ) as $k => $v ) {
						if ( is_scalar( $v ) && is_string( $k ) && preg_match( '/^[a-z0-9_]{1,30}$/', $k ) ) {
							$ev[ $k ] = is_string( $v ) ? mb_substr( wp_strip_all_tags( $v ), 0, 200 ) : $v;
						}
					}
				}
			} catch ( \Throwable $e ) {
				$msg = __( 'This custom check crashed. The other checks were not affected.', 'inquiry-warden' );
				Logger::warning( 'Custom check crashed: ' . $key, array( 'error' => mb_substr( $e->getMessage(), 0, 200 ) ), 'integration', 'sdk' );
			}
			$out[] = array(
				'key'          => 'custom_' . $key,
				'status'       => $status,
				'title'        => $title,
				'message'      => mb_substr( $msg, 0, 500 ),
				'evidence'     => $ev,
				'duration_ms'  => (int) round( ( microtime( true ) - $t0 ) * 1000 ),
				'location_url' => (string) ( $ctx['url'] ?? '' ),
			);
		}
		return $out;
	}

	/** @return array<string,mixed> */
	public static function info(): array {
		$builtin  = array( 'cf7' );
		$adapters = array();
		foreach ( Registry::all() as $slug => $a ) {
			$adapters[] = array(
				'slug' => $slug,
				'label' => $a->label(),
				'available' => $a->is_available(),
				'builtin' => in_array( $slug, $builtin, true ),
			);
		}
		$checks = array();
		foreach ( self::checks() as $k => $c ) {
			$checks[] = array(
				'key' => $k,
				'title' => $c['title'],
			);
		}
		return array(
			'sdk_version'    => self::VERSION,
			'plugin_version' => INQW_VERSION,
			'adapters'       => $adapters,
			'checks'         => $checks,
			'hooks'          => array(
				'filters' => array( 'inqw_register_adapters', 'inqw_rest_controllers', 'inqw_role_caps', 'inqw_post_update_tests_enabled', 'inqw_retest_enabled' ),
				'actions' => array( 'inqw_loaded', 'inqw_register_checks' ),
				'events'  => array_map( static fn( $e ) => 'inqw_event_' . $e, array( 'form.tested', 'form.failure_confirmed', 'form.failure_transient', 'form.regressed_after_update', 'form.email_problem', 'form.email_recovered', 'form.changed', 'form.discovered', 'form.updated', 'form.deleted', 'alert.opened', 'alert.resolved', 'alert.escalated', 'alert.acknowledged', 'alert.assigned', 'submission.captured', 'submission.deleted', 'mail.tested' ) ),
			),
		);
	}
}
