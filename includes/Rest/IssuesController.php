<?php
namespace InquiryWarden\Rest;

use InquiryWarden\Detection\Issues;
use InquiryWarden\Permissions\Caps;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 78: switch and "run now".
 */
final class IssuesController extends BaseController {

	public function register_routes(): void {
		register_rest_route( self::NAMESPACE, '/settings/issue-detection', array(
			array(
				'methods' => \WP_REST_Server::READABLE,
				'callback' => static fn() => rest_ensure_response( array( 'enabled' => Issues::enabled() ) ),
				'permission_callback' => array( $this, 'can_manage_settings' ),
			),
			array(
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => static function ( \WP_REST_Request $r ) {
					$p = $r->get_json_params();
					if ( ! is_array( $p ) || ! array_key_exists( 'enabled', $p ) || ! is_bool( $p['enabled'] ) ) {
						return new \WP_Error( 'inqw_bad_value', __( 'Send {"enabled": true} or {"enabled": false}.', 'inquiry-warden' ), array( 'status' => 400 ) );
					}
					Issues::set_enabled( $p['enabled'] );
					return rest_ensure_response( array( 'enabled' => Issues::enabled() ) );
				},
				'permission_callback' => array( $this, 'can_manage_settings' ),
			),
		) );
		register_rest_route( self::NAMESPACE, '/issues/detect', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => function () {
				$limit = $this->rate_limit( 'issues_detect', 6, HOUR_IN_SECONDS );
				if ( is_wp_error( $limit ) ) {
					return $limit;
				}
				return rest_ensure_response( array( 'enabled' => Issues::enabled() ) + Issues::run() );
			},
			'permission_callback' => array( $this, 'can_manage_monitoring' ),
		) );
	}
}
