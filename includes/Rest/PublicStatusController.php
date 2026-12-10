<?php
namespace InquiryWarden\Rest;

use InquiryWarden\Permissions\Caps;
use InquiryWarden\Status\Page;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 75: public GET /public-status (only while enabled) and the settings routes.
 */
final class PublicStatusController extends BaseController {

	public function register_routes(): void {
		register_rest_route( self::NAMESPACE, '/public-status', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => static function () {
				if ( ! Page::settings()['enabled'] ) {
					return new \WP_Error( 'inqw_status_off', __( 'The status page is not public.', 'inquiry-warden' ), array( 'status' => 404 ) );
				}
				$r = rest_ensure_response( Page::data() );
				$r->header( 'Cache-Control', 'public, max-age=60' );
				return $r;
			},
			'permission_callback' => '__return_true', // Public by the owner's choice; returns states only.
		) );
		register_rest_route( self::NAMESPACE, '/settings/status-page', array(
			array(
				'methods' => \WP_REST_Server::READABLE,
				'callback' => static fn() => rest_ensure_response( Page::settings() + array(
					'shortcode' => '[inquiry_warden_status]',
					'json_url' => rest_url( 'inquiry-warden/v1/public-status' ),
				) ),
				'permission_callback' => array( $this, 'can_manage_settings' ),
			),
			array(
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => static function ( \WP_REST_Request $r ) {
					$p   = $r->get_json_params();
					$res = Page::save( is_array( $p ) ? $p : array() );
					return is_wp_error( $res ) ? $res : rest_ensure_response( $res + array(
						'shortcode' => '[inquiry_warden_status]',
						'json_url' => rest_url( 'inquiry-warden/v1/public-status' ),
					) );
				},
				'permission_callback' => array( $this, 'can_manage_settings' ),
			),
		) );
	}
}
