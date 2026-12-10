<?php
namespace InquiryWarden\Rest;

use InquiryWarden\Permissions\Caps;

defined( 'ABSPATH' ) || exit;

/**
 * GET /status — plugin and environment facts (only real values, nothing invented).
 */
final class StatusController extends BaseController {

	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/status',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_status' ),
				'permission_callback' => array( $this, 'can_view_monitoring' ),
			)
		);
	}

	public function get_status(): \WP_REST_Response {
		global $wp_version;

		$adapters = array();
		foreach ( \InquiryWarden\Adapters\Registry::all() as $slug => $adapter ) {
			$adapters[] = array(
				'slug'         => $slug,
				'label'        => $adapter->label(),
				'available'    => $adapter->is_available(),
				'version'      => $adapter->version(),
				'capabilities' => $adapter->capabilities(),
			);
		}

		return rest_ensure_response(
			array(
				'plugin_version' => INQW_VERSION,
				'db_version'     => (int) get_option( \InquiryWarden\Database\Migrator::OPTION, 0 ),
				'db_expected'    => \InquiryWarden\Database\Migrator::SCHEMA_VERSION,
				'wp_version'     => $wp_version,
				'php_version'    => PHP_VERSION,
				'cloud_connected' => \InquiryWarden\Cloud\Connection::is_connected(),
				'adapters'       => $adapters,
			)
		);
	}
}
