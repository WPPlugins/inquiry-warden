<?php
namespace InquiryWarden\Rest;

use InquiryWarden\Cloud\Connection;
use InquiryWarden\Permissions\Caps;

defined( 'ABSPATH' ) || exit;

/**
 * Cloud connection routes.
 *  GET  /cloud/status      admin: connection state (never returns the token)
 *  POST /cloud/connect     admin: pair with service (consent=true required)
 *  POST /cloud/disconnect  admin: wipe credentials
 *  POST /cloud/verify      service -> site: signed ownership check; authenticated by signature, not by login
 */
final class CloudController extends BaseController {

	public function register_routes(): void {
		register_rest_route( self::NAMESPACE, '/cloud/status', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => fn() => rest_ensure_response( Connection::public_state() ),
			'permission_callback' => array( $this, 'can_manage_settings' ),
		) );

		register_rest_route( self::NAMESPACE, '/cloud/connect', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'connect' ),
			'permission_callback' => array( $this, 'can_manage_settings' ),
			'args'                => array(
				'endpoint'     => array(
					'type' => 'string',
					'required' => true,
				),
				'pairing_code' => array(
					'type' => 'string',
					'required' => true,
					'minLength' => 6,
					'maxLength' => 128,
				),
				'consent'      => array(
					'type' => 'boolean',
					'required' => true,
				),
			),
		) );

		register_rest_route( self::NAMESPACE, '/cloud/disconnect', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => function () {
				Connection::disconnect();
				return rest_ensure_response( Connection::public_state() );
			},
			'permission_callback' => array( $this, 'can_manage_settings' ),
		) );

		register_rest_route( self::NAMESPACE, '/cloud/verify', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'verify' ),
			// Signed by the cloud service (HMAC), not a login.
			'permission_callback' => array( $this, 'check_signature' ),
		) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function connect( \WP_REST_Request $request ) {
		$limited = $this->rate_limit( 'cloud_connect', 5, 300 );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}
		$result = Connection::pair( (string) $request['endpoint'], (string) $request['pairing_code'], true === $request['consent'] );
		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 400 ) );
			return $result;
		}
		return rest_ensure_response( Connection::public_state() );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function verify() {
		return rest_ensure_response( array(
			'site_id' => Connection::site_id(),
			'plugin_version' => INQW_VERSION,
		) );
	}
}
