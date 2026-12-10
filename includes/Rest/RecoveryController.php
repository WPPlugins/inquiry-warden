<?php
namespace InquiryWarden\Rest;

use InquiryWarden\Permissions\Caps;
use InquiryWarden\Submissions\Recovery;

defined( 'ABSPATH' ) || exit;

/**
 * GET    /recovery                list entries that could not be stored
 * POST   /recovery/{id}/retry     try to store the captured data now
 * DELETE /recovery/{id}           discard an entry permanently
 */
final class RecoveryController extends BaseController {

	public function register_routes(): void {
		register_rest_route( self::NAMESPACE, '/recovery', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => static fn() => rest_ensure_response( Recovery::items() ),
			'permission_callback' => array( $this, 'can_manage_submissions' ),
		) );
		register_rest_route( self::NAMESPACE, '/recovery/(?P<id>\d+)/retry', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'retry' ),
			'permission_callback' => array( $this, 'can_manage_submissions' ),
		) );
		register_rest_route( self::NAMESPACE, '/recovery/(?P<id>\d+)', array(
			'methods'             => \WP_REST_Server::DELETABLE,
			'callback'            => array( $this, 'dismiss' ),
			'permission_callback' => array( $this, 'can_delete_data' ),
		) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function retry( \WP_REST_Request $request ) {
		$limited = $this->rate_limit( 'recovery_retry', 30, 60 );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}
		$r = Recovery::retry( (int) $request['id'] );
		return is_wp_error( $r ) ? $r : rest_ensure_response( $r );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function dismiss( \WP_REST_Request $request ) {
		if ( ! Recovery::dismiss( (int) $request['id'] ) ) {
			return new \WP_Error( 'inqw_not_found', __( 'Entry not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( array( 'deleted' => true ) );
	}
}
