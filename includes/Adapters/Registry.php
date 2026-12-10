<?php
namespace InquiryWarden\Adapters;

defined( 'ABSPATH' ) || exit;

/**
 * Holds adapters. Third-party adapters register through the
 * `inqw_register_adapters` filter (Custom Integration SDK, Feature 81).
 */
final class Registry {

	private const ALLOWED_CAPS = array( 'discover', 'fields', 'locations', 'capture', 'attachments', 'errors', 'test_submit', 'notification_settings' );

	/** @var array<string,AdapterInterface> */
	private static array $adapters = array();

	private static bool $loaded = false;

	public static function register( AdapterInterface $adapter ): bool {
		$slug = $adapter->slug();
		if ( ! preg_match( '/^[a-z0-9_]{2,40}$/', $slug ) ) {
			\InquiryWarden\Logging\Logger::warning( 'Adapter rejected: invalid slug', array( 'slug' => $slug ), 'integration', 'adapter_registry' );
			return false;
		}
		$invalid = array_diff( $adapter->capabilities(), self::ALLOWED_CAPS );
		if ( $invalid ) {
			\InquiryWarden\Logging\Logger::warning( 'Adapter rejected: unknown capabilities', array(
				'slug' => $slug,
				'caps' => array_values( $invalid ),
			), 'integration', 'adapter_registry' );
			return false;
		}
		self::$adapters[ $slug ] = $adapter;
		return true;
	}

	/** Load built-in + third-party adapters once. */
	public static function load(): void {
		if ( self::$loaded ) {
			return;
		}
		self::$loaded = true;

		/**
		 * @param AdapterInterface[] $adapters Built-in adapters (added per integration).
		 */
		$list = apply_filters( 'inqw_register_adapters', array() );
		foreach ( (array) $list as $adapter ) {
			if ( $adapter instanceof AdapterInterface ) {
				self::register( $adapter );
			}
		}
	}

	/** @return array<string,AdapterInterface> */
	public static function all(): array {
		self::load();
		return self::$adapters;
	}

	/** @return array<string,AdapterInterface> */
	public static function available(): array {
		return array_filter( self::all(), static fn( AdapterInterface $a ) => $a->is_available() );
	}

	public static function get( string $slug ): ?AdapterInterface {
		return self::all()[ $slug ] ?? null;
	}

	/** Test helper. */
	public static function reset(): void {
		self::$adapters = array();
		self::$loaded   = false;
	}
}
