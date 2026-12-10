<?php
namespace InquiryWarden\Rest;

use InquiryWarden\Permissions\Caps;

defined( 'ABSPATH' ) || exit;

/**
 * Base for REST controllers. Every route MUST use one of the permission callbacks below so that no
 * route is ever registered without a capability check.
 * Authentication is WordPress's own (cookie + X-WP-Nonce, or application passwords).
 */
abstract class BaseController {

	public const NAMESPACE = 'inquiry-warden/v1';

	abstract public function register_routes(): void;

	/*
	 * Permission callbacks. Every route uses one of these public instance methods as its
	 * permission_callback, e.g. 'permission_callback' => array( $this, 'can_view_monitoring' ).
	 */

	/**
	 * Permission callback: the current user may view submissions.
	 *
	 * @return true|\WP_Error
	 */
	public function can_view_submissions() {
		return $this->check_capability( Caps::VIEW_SUBMISSIONS );
	}

	/**
	 * Permission callback: the current user may manage submissions.
	 *
	 * @return true|\WP_Error
	 */
	public function can_manage_submissions() {
		return $this->check_capability( Caps::MANAGE_SUBMISSIONS );
	}

	/**
	 * Permission callback: the current user may add notes to submissions.
	 *
	 * @return true|\WP_Error
	 */
	public function can_add_notes() {
		return $this->check_capability( Caps::ADD_NOTES );
	}

	/**
	 * Permission callback: the current user may export data.
	 *
	 * @return true|\WP_Error
	 */
	public function can_export() {
		return $this->check_capability( Caps::EXPORT );
	}

	/**
	 * Permission callback: the current user may import data.
	 *
	 * @return true|\WP_Error
	 */
	public function can_import() {
		return $this->check_capability( Caps::IMPORT );
	}

	/**
	 * Permission callback: the current user may delete data.
	 *
	 * @return true|\WP_Error
	 */
	public function can_delete_data() {
		return $this->check_capability( Caps::DELETE_DATA );
	}

	/**
	 * Permission callback: the current user may view private fields.
	 *
	 * @return true|\WP_Error
	 */
	public function can_view_private_fields() {
		return $this->check_capability( Caps::VIEW_PRIVATE_FIELDS );
	}

	/**
	 * Permission callback: the current user may view monitoring.
	 *
	 * @return true|\WP_Error
	 */
	public function can_view_monitoring() {
		return $this->check_capability( Caps::VIEW_MONITORING );
	}

	/**
	 * Permission callback: the current user may manage monitoring.
	 *
	 * @return true|\WP_Error
	 */
	public function can_manage_monitoring() {
		return $this->check_capability( Caps::MANAGE_MONITORING );
	}

	/**
	 * Permission callback: the current user may view logs.
	 *
	 * @return true|\WP_Error
	 */
	public function can_view_logs() {
		return $this->check_capability( Caps::VIEW_LOGS );
	}

	/**
	 * Permission callback: the current user may manage settings.
	 *
	 * @return true|\WP_Error
	 */
	public function can_manage_settings() {
		return $this->check_capability( Caps::MANAGE_SETTINGS );
	}

	/**
	 * Permission callback for requests signed by the paired browser worker or cloud service.
	 * Checks the HMAC signature (site id, timestamp, single-use nonce) instead of a login.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return true|\WP_Error
	 */
	public function check_signature( \WP_REST_Request $request ) {
		return \InquiryWarden\Cloud\RequestAuth::check( $request );
	}

	/**
	 * Require a logged-in user with a plugin capability.
	 *
	 * @param string $cap Plugin capability.
	 * @return true|\WP_Error
	 */
	protected function check_capability( string $cap ) {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error( 'inqw_unauthenticated', __( 'Authentication required.', 'inquiry-warden' ), array( 'status' => 401 ) );
		}
		if ( ! Caps::can( $cap ) ) {
			return new \WP_Error( 'inqw_forbidden', __( 'You are not allowed to do this.', 'inquiry-warden' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Simple per-user rate limit for write routes. Returns WP_Error when exceeded.
	 *
	 * @return true|\WP_Error
	 */
	protected function rate_limit( string $bucket, int $limit = 30, int $window = 60 ) {
		$key   = 'inqw_rl_' . md5( $bucket . '|' . get_current_user_id() );
		$count = (int) get_transient( $key );
		if ( $count >= $limit ) {
			return new \WP_Error( 'inqw_rate_limited', __( 'Too many requests. Please slow down.', 'inquiry-warden' ), array( 'status' => 429 ) );
		}
		set_transient( $key, $count + 1, $window );
		return true;
	}
}
