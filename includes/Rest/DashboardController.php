<?php
namespace InquiryWarden\Rest;

use InquiryWarden\Dashboard\Overview;
use InquiryWarden\Logging\Logger;
use InquiryWarden\Permissions\Caps;

defined( 'ABSPATH' ) || exit;

/**
 * GET /dashboard: aggregated state for the Overview screen (Feature 29).
 */
final class DashboardController extends BaseController {

	public function register_routes(): void {
		register_rest_route( self::NAMESPACE, '/dashboard', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'get' ),
			'permission_callback' => array( $this, 'can_view_monitoring' ),
		) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function get() {
		try {
			return rest_ensure_response( Overview::data() );
		} catch ( \Throwable $e ) {
			Logger::error( 'Overview failed: ' . $e->getMessage(), array(), 'integration', 'dashboard' );
			return new \WP_Error( 'inqw_dashboard_failed', __( 'The overview could not be loaded.', 'inquiry-warden' ), array( 'status' => 500 ) );
		}
	}
}
