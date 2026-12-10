<?php
namespace InquiryWarden\Rest;

use InquiryWarden\Permissions\Caps;
use InquiryWarden\Support\Request;
use InquiryWarden\Tracking\Views;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 59: POST /track/view (public, anonymous, rate-limited by design) and the opt-in switch.
 */
final class TrackingController extends BaseController {

	public function register_routes(): void {
		register_rest_route( self::NAMESPACE, '/track/view', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'view' ),
			'permission_callback' => '__return_true', // Anonymous by design; it only increments a counter and says nothing about why it did not count.
			'args'                => array(
				'form_id' => array(
					'type' => 'integer',
					'required' => true,
					'minimum' => 1,
				),
			),
		) );
		register_rest_route( self::NAMESPACE, '/settings/conversion-tracking', array(
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => static fn() => rest_ensure_response( array( 'enabled' => Views::enabled() ) ),
				'permission_callback' => array( $this, 'can_manage_settings' ),
			),
			array(
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => static function ( \WP_REST_Request $r ) {
					$p = $r->get_json_params();
					if ( ! is_array( $p ) || ! array_key_exists( 'enabled', $p ) || ! is_bool( $p['enabled'] ) ) {
						return new \WP_Error( 'inqw_bad_value', __( 'Send {"enabled": true} or {"enabled": false}.', 'inquiry-warden' ), array( 'status' => 400 ) );
					}
					Views::set_enabled( $p['enabled'] );
					return rest_ensure_response( array( 'enabled' => Views::enabled() ) );
				},
				'permission_callback' => array( $this, 'can_manage_settings' ),
			),
		) );
	}

	public function view( \WP_REST_Request $r ): \WP_REST_Response {
		$ok  = Views::record(
			(int) $r['form_id'],
			array(
				// The browser signals are only hashed and pattern-matched, never stored.
				'ua'  => Request::header( 'User-Agent' ),
				'ip'  => Request::ip(),
				'dnt' => Request::header( 'DNT' ),
				'gpc' => Request::header( 'Sec-GPC' ),
			)
		);
		$res = rest_ensure_response( array( 'recorded' => $ok ) );
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}
}
