<?php
namespace InquiryWarden\Rest;

use InquiryWarden\Permissions\Caps;

defined( 'ABSPATH' ) || exit;

/**
 * POST /discovery/run  — run discovery synchronously ("Rescan now").
 * GET  /discovery/last — result of the last run.
 */
final class DiscoveryController extends BaseController {

	public function register_routes(): void {
		register_rest_route( self::NAMESPACE, '/discovery/run', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'run' ),
			'permission_callback' => array( $this, 'can_manage_monitoring' ),
		) );
		register_rest_route( self::NAMESPACE, '/discovery/last', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => fn() => rest_ensure_response( (object) (array) get_option( \InquiryWarden\Discovery\Discovery::OPTION_LAST, array() ) ),
			'permission_callback' => array( $this, 'can_view_monitoring' ),
		) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function run() {
		$limited = $this->rate_limit( 'discovery_run', 10, 60 );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}
		return rest_ensure_response( \InquiryWarden\Discovery\Discovery::run() );
	}
}
