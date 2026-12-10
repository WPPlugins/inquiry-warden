<?php
namespace InquiryWarden\Rest;

use InquiryWarden\Alerts\Alerts;
use InquiryWarden\Permissions\Caps;
use InquiryWarden\Recovery\Suggestions;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 80: GET /alerts/{id}/next-steps, POST /alerts/{id}/next-steps/{action}.
 */
final class RecoveryActionsController extends BaseController {

	public function register_routes(): void {
		register_rest_route( self::NAMESPACE, '/alerts/(?P<id>\d+)/next-steps', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => static function ( \WP_REST_Request $r ) {
				$a = Alerts::get( (int) $r['id'] );
				return $a ? rest_ensure_response( array(
					'alert_id' => $a['id'],
					'status' => $a['status'],
					'steps' => Suggestions::for_alert( $a ),
				) ) : new \WP_Error( 'inqw_not_found', __( 'Alert not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
			},
			'permission_callback' => array( $this, 'can_view_monitoring' ),
		) );
		register_rest_route( self::NAMESPACE, '/alerts/(?P<id>\d+)/next-steps/(?P<action>[a-z_]+)', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => function ( \WP_REST_Request $r ) {
				$limit = $this->rate_limit( 'next_steps', 6, HOUR_IN_SECONDS );
				if ( is_wp_error( $limit ) ) {
					return $limit;
				}
				$res = Suggestions::run_action( (int) $r['id'], (string) $r['action'], get_current_user_id() );
				return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
			},
			'permission_callback' => array( $this, 'can_manage_monitoring' ),
		) );
	}
}
