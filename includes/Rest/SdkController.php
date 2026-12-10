<?php
namespace InquiryWarden\Rest;

use InquiryWarden\Permissions\Caps;
use InquiryWarden\Sdk;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 81: GET /sdk.
 */
final class SdkController extends BaseController {

	public function register_routes(): void {
		register_rest_route( self::NAMESPACE, '/sdk', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => static fn() => rest_ensure_response( Sdk::info() ),
			'permission_callback' => array( $this, 'can_view_monitoring' ),
		) );
	}
}
