<?php
namespace InquiryWarden\Discovery;

use InquiryWarden\Adapters\Registry;
use InquiryWarden\Database\Db;
use InquiryWarden\Support\Catalogue;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 5: records form builders that are installed and active but have no
 * working adapter, so the UI never implies they are protected.
 */
final class UnsupportedDetector {

	/**
	 * @return array{added:string[],removed:string[]}
	 */
	public static function run(): array {
		$now    = gmdate( 'Y-m-d H:i:s' );
		$added  = array();
		$active = array();

		foreach ( Catalogue::builders() as $slug => $info ) {
			if ( Registry::get( $slug ) ) {
				continue; // A registered adapter exists; it is reported as supported.
			}
			$version = self::installed_version( $info );
			if ( null === $version ) {
				continue; // Not installed/active.
			}
			$active[] = $slug;
			$reason   = $info['premium']
				? 'Premium product. No integration exists yet, and building one needs authorised access to a licensed copy for testing.'
				: 'No integration exists yet, so its forms cannot be listed, captured or monitored.';
			$existing = Db::var( 'SELECT id FROM {unsupported_forms} WHERE builder = %s', array( $slug ) );
			$data     = array(
				'builder'          => $slug,
				'plugin_version'   => '' === $version ? null : $version,
				'reason'           => $reason,
				'unavailable_json' => wp_json_encode( Catalogue::all_capabilities() ),
				'manual_monitoring' => 0, // Not available until the custom test builder (Feature 82) exists.
				'planned'          => 1,  // Listed on the integration roadmap.
			);
			if ( $existing ) {
				Db::update( 'unsupported_forms', $data, array( 'id' => (int) $existing ) );
			} else {
				Db::insert( 'unsupported_forms', array_merge( $data, array( 'detected_at' => $now ) ) );
				$added[] = $slug;
			}
		}

		$removed = array();
		foreach ( (array) Db::col( 'SELECT builder FROM {unsupported_forms}' ) as $slug ) {
			if ( ! in_array( $slug, $active, true ) ) {
				Db::delete( 'unsupported_forms', array( 'builder' => $slug ) );
				$removed[] = $slug;
			}
		}
		return array(
			'added' => $added,
			'removed' => $removed,
		);
	}

	/**
	 * @param array<string,mixed> $info
	 * @return string|null version ('' when active but unknown), null when not active.
	 */
	private static function installed_version( array $info ): ?string {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( $info['plugins'] as $file ) {
			if ( is_plugin_active( $file ) ) {
				$path = WP_PLUGIN_DIR . '/' . $file;
				$data = is_readable( $path ) ? get_plugin_data( $path, false, false ) : array();
				return (string) ( $data['Version'] ?? '' );
			}
		}
		$theme = wp_get_theme();
		foreach ( $info['themes'] as $name ) {
			if ( 0 === strcasecmp( (string) $theme->get_template(), $name ) || 0 === strcasecmp( (string) $theme->get_stylesheet(), $name ) ) {
				return (string) $theme->get( 'Version' );
			}
		}
		return null;
	}
}
