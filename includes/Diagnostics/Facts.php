<?php
namespace InquiryWarden\Diagnostics;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 51: facts about this website that make one explanation more likely than another.
 * Read-only, local, no network; plugin folder names are matched against short fixed lists.
 */
final class Facts {

	private const CACHE     = array(
		'wp-super-cache' => 'WP Super Cache',
		'w3-total-cache' => 'W3 Total Cache',
		'wp-rocket' => 'WP Rocket',
		'litespeed-cache' => 'LiteSpeed Cache',
		'wp-fastest-cache' => 'WP Fastest Cache',
		'sg-cachepress' => 'SiteGround Optimizer',
		'cache-enabler' => 'Cache Enabler',
		'hummingbird-performance' => 'Hummingbird',
		'breeze' => 'Breeze',
		'comet-cache' => 'Comet Cache',
	);
	private const OPTIMIZER = array(
		'autoptimize' => 'Autoptimize',
		'wp-rocket' => 'WP Rocket',
		'litespeed-cache' => 'LiteSpeed Cache',
		'sg-cachepress' => 'SiteGround Optimizer',
		'w3-total-cache' => 'W3 Total Cache',
		'wp-optimize' => 'WP-Optimize',
		'fast-velocity-minify' => 'Fast Velocity Minify',
		'perfmatters' => 'Perfmatters',
		'hummingbird-performance' => 'Hummingbird',
	);
	private const SECURITY  = array(
		'wordfence' => 'Wordfence',
		'sucuri-scanner' => 'Sucuri',
		'better-wp-security' => 'Solid Security',
		'all-in-one-wp-security-and-firewall' => 'All In One WP Security',
		'bulletproof-security' => 'BulletProof Security',
		'wp-cerber' => 'WP Cerber',
		'ninja-firewall' => 'NinjaFirewall',
		'disable-xml-rpc' => 'Disable XML-RPC',
		'disable-wp-rest-api' => 'Disable REST API',
	);
	private const MAINT     = array(
		'maintenance' => 'Maintenance',
		'coming-soon' => 'Coming Soon',
		'wp-maintenance-mode' => 'WP Maintenance Mode',
		'seedprod-coming-soon-page-maintenance-mode' => 'SeedProd',
		'under-construction-page' => 'Under Construction',
	);
	private const CAPTCHA   = array(
		'google-captcha' => 'reCaptcha by BestWebSoft',
		'advanced-nocaptcha-recaptcha' => 'Advanced noCaptcha & reCaptcha',
		'simple-cloudflare-turnstile' => 'Simple Cloudflare Turnstile',
		'hcaptcha-for-forms-and-more' => 'hCaptcha',
		'wpforms-lite' => '',
		'recaptcha-for-woocommerce' => 'reCaptcha for WooCommerce',
		'cf7-recaptcha' => 'CF7 reCaptcha',
	);

	/** @var array<string,mixed>|null */
	private static $cache = null;

	public static function reset(): void {
		self::$cache = null;
	}

	/** @return array<string,mixed> */
	public static function collect(): array {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		$active = array_map( static fn( $f ) => strtolower( (string) strtok( (string) $f, '/' ) ), (array) get_option( 'active_plugins', array() ) );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_map( static fn( $f ) => strtolower( (string) strtok( (string) $f, '/' ) ), array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) ) );
		}
		$find = static function ( array $list ) use ( $active ): ?string {
			foreach ( $list as $slug => $name ) {
				if ( '' !== $name && in_array( $slug, $active, true ) ) {
					return $name;
				}
			}
			return null;
		};
		$smtp = null;
		$last = null;
		try {
			$rep  = \InquiryWarden\Email\SmtpCompat::report();
			$smtp = ! empty( $rep['plugins'] ) ? (string) $rep['plugins'][0]['name'] : null;
			$last = isset( $rep['last_test']['status'] ) ? (string) $rep['last_test']['status'] : null;
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		self::$cache = array(
			'cache_plugin'       => $find( self::CACHE ),
			'optimizer_plugin'   => $find( self::OPTIMIZER ),
			'security_plugin'    => $find( self::SECURITY ),
			'maintenance_plugin' => $find( self::MAINT ),
			'captcha_plugin'     => $find( self::CAPTCHA ),
			'smtp_plugin'        => $smtp,
			'last_mail_test'     => $last,
			'local_site'         => (bool) preg_match( '/(^localhost$|\.local$|\.test$|\.localhost$|^127\.|^10\.|^192\.168\.)/', $host ),
			'https'              => 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME ),
			'permalinks_plain'   => '' === (string) get_option( 'permalink_structure', '' ),
			'wp_debug'           => defined( 'WP_DEBUG' ) && WP_DEBUG,
		);
		return self::$cache;
	}
}
