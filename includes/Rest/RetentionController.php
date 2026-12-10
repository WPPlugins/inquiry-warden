<?php
namespace InquiryWarden\Rest;

use InquiryWarden\Permissions\Caps;
use InquiryWarden\Submissions\Retention;

defined( 'ABSPATH' ) || exit;

/**
 * GET  /retention/preview  what the cleanup would delete (optional ?days & ?keep_starred to preview unsaved values)
 * POST /retention/run      run the cleanup now (needs inqw_delete_data)
 */
final class RetentionController extends BaseController {

	public function register_routes(): void {
		register_rest_route( self::NAMESPACE, '/retention/preview', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'preview' ),
			'permission_callback' => array( $this, 'can_manage_settings' ),
			'args'                => array(
				'days'         => array(
					'type' => 'integer',
					'minimum' => 0,
					'maximum' => 36500,
				),
				'keep_starred' => array( 'type' => 'boolean' ),
			),
		) );
		register_rest_route( self::NAMESPACE, '/retention/run', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'run' ),
			'permission_callback' => array( $this, 'can_delete_data' ),
		) );
	}

	public function preview( \WP_REST_Request $request ): \WP_REST_Response {
		$days = null !== $request->get_param( 'days' ) ? (int) $request->get_param( 'days' ) : null;
		$keep = null !== $request->get_param( 'keep_starred' ) ? (bool) $request->get_param( 'keep_starred' ) : null;
		return rest_ensure_response( Retention::preview( $days, $keep ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function run() {
		$limited = $this->rate_limit( 'retention_run', 5, 60 );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}
		$deleted = Retention::run();
		return rest_ensure_response( array(
			'deleted' => $deleted,
			'preview' => Retention::preview(),
		) );
	}
}
