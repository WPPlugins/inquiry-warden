<?php
namespace InquiryWarden\Rest;

use InquiryWarden\Database\Db;
use InquiryWarden\Monitoring\Scheduler;
use InquiryWarden\Permissions\Caps;

defined( 'ABSPATH' ) || exit;

/**
 * GET  /forms/{id}/monitoring   current schedule state
 * POST /forms/{id}/monitoring   action: start | pause | resume | stop | interval (+ interval)
 */
final class MonitoringController extends BaseController {

	public function register_routes(): void {
		register_rest_route( self::NAMESPACE, '/forms/(?P<id>\d+)/monitoring', array(
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_state' ),
				'permission_callback' => array( $this, 'can_view_monitoring' ),
			),
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'control' ),
				'permission_callback' => array( $this, 'can_manage_monitoring' ),
				'args'                => array(
					'action'   => array(
						'type' => 'string',
						'enum' => array( 'start', 'pause', 'resume', 'stop', 'interval' ),
						'required' => true,
					),
					'interval' => array(
						'type' => 'string',
						'enum' => array_keys( Scheduler::INTERVALS ),
					),
				),
			),
		) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function get_state( \WP_REST_Request $request ) {
		if ( ! Db::var( 'SELECT id FROM {forms} WHERE id = %d', array( (int) $request['id'] ) ) ) {
			return new \WP_Error( 'inqw_not_found', __( 'Form not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( Scheduler::state( (int) $request['id'] ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function control( \WP_REST_Request $request ) {
		$limited = $this->rate_limit( 'monitoring', 60, 60 );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}
		$r = Scheduler::control( (int) $request['id'], (string) $request['action'], $request['interval'] ? (string) $request['interval'] : null );
		return is_wp_error( $r ) ? $r : rest_ensure_response( $r );
	}
}
