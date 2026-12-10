<?php
namespace InquiryWarden\Rest;

use InquiryWarden\Permissions\Access;
use InquiryWarden\Permissions\Caps;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 67: GET /settings/access, POST|DELETE /settings/access/{role}.
 */
final class AccessController extends BaseController {

	public function register_routes(): void {
		register_rest_route( self::NAMESPACE, '/settings/access', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => static fn() => rest_ensure_response( Access::overview() ),
			'permission_callback' => array( $this, 'can_manage_settings' ),
		) );
		register_rest_route( self::NAMESPACE, '/settings/access/(?P<role>[a-z0-9_\-]+)', array(
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => static function ( \WP_REST_Request $r ) {
					$p   = $r->get_json_params();
					$res = Access::save( (string) $r['role'], is_array( $p ) ? ( $p['capabilities'] ?? null ) : null, get_current_user_id() );
					return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
				},
				'permission_callback' => array( $this, 'can_manage_settings' ),
			),
			array(
				'methods'             => \WP_REST_Server::DELETABLE,
				'callback'            => static function ( \WP_REST_Request $r ) {
					$res = Access::reset( (string) $r['role'], get_current_user_id() );
					return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
				},
				'permission_callback' => array( $this, 'can_manage_settings' ),
			),
		) );
	}
}
