<?php
namespace InquiryWarden\Rest;

use InquiryWarden\Permissions\Caps;
use InquiryWarden\Privacy\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * GET/POST /settings/privacy.
 * POST validates against a strict schema; unknown keys are rejected.
 */
final class SettingsController extends BaseController {

	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/settings/privacy',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_privacy' ),
					'permission_callback' => array( $this, 'can_manage_settings' ),
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_privacy' ),
					'permission_callback' => array( $this, 'can_manage_settings' ),
					'args'                => array(
						'ip_mode'             => array(
							'type' => 'string',
							'enum' => array( 'off', 'anonymized', 'full' ),
						),
						'store_user_agent'    => array( 'type' => 'boolean' ),
						'mask_private'        => array( 'type' => 'boolean' ),
						'retention_days'      => array(
							'type' => 'integer',
							'minimum' => 0,
							'maximum' => 36500,
						),
						'retention_keep_starred' => array( 'type' => 'boolean' ),
						'duplicate_window_minutes' => array(
							'type' => 'integer',
							'minimum' => 1,
							'maximum' => 1440,
						),
						'cloud_sync_data'     => array( 'type' => 'boolean' ),
						'delete_on_uninstall' => array( 'type' => 'boolean' ),
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/settings/testing',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => static fn() => rest_ensure_response( array(
						'post_update_tests' => \InquiryWarden\Monitoring\PostUpdate::enabled(),
						'history_days' => \InquiryWarden\Testing\History::days(),
						'retest_enabled' => \InquiryWarden\Testing\Retest::enabled(),
						'retest_delay_minutes' => \InquiryWarden\Testing\Retest::delay_minutes(),
						'retest_max' => \InquiryWarden\Testing\Retest::max_retests(),
					) ),
					'permission_callback' => array( $this, 'can_manage_settings' ),
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => static function ( \WP_REST_Request $r ) {
						if ( null !== $r['post_update_tests'] ) {
							update_option( \InquiryWarden\Monitoring\PostUpdate::OPTION, $r['post_update_tests'] ? 1 : 0, false );
						}
						if ( null !== $r['history_days'] ) {
							update_option( \InquiryWarden\Testing\History::OPTION, (int) $r['history_days'], false );
						}
						foreach ( array(
							'retest_enabled' => \InquiryWarden\Testing\Retest::OPT_ENABLED,
							'retest_delay_minutes' => \InquiryWarden\Testing\Retest::OPT_DELAY,
							'retest_max' => \InquiryWarden\Testing\Retest::OPT_MAX,
						) as $param => $opt ) {
							if ( null !== $r[ $param ] ) {
								update_option( $opt, is_bool( $r[ $param ] ) ? (int) $r[ $param ] : (int) $r[ $param ], false );
							}
						}
						return rest_ensure_response( array(
							'post_update_tests' => \InquiryWarden\Monitoring\PostUpdate::enabled(),
							'history_days' => \InquiryWarden\Testing\History::days(),
							'retest_enabled' => \InquiryWarden\Testing\Retest::enabled(),
							'retest_delay_minutes' => \InquiryWarden\Testing\Retest::delay_minutes(),
							'retest_max' => \InquiryWarden\Testing\Retest::max_retests(),
						) );
					},
					'permission_callback' => array( $this, 'can_manage_settings' ),
					'args'                => array(
						'post_update_tests' => array( 'type' => 'boolean' ),
						'history_days'      => array(
							'type' => 'integer',
							'minimum' => 0,
							'maximum' => 3650,
						),
						'retest_enabled'    => array( 'type' => 'boolean' ),
						'retest_delay_minutes' => array(
							'type' => 'integer',
							'minimum' => 1,
							'maximum' => 60,
						),
						'retest_max'        => array(
							'type' => 'integer',
							'minimum' => 1,
							'maximum' => 3,
						),
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/settings/storage-check',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => static fn() => rest_ensure_response( \InquiryWarden\Support\Storage::probe_direct_access() ),
				'permission_callback' => array( $this, 'can_manage_settings' ),
			)
		);
	}

	public function get_privacy(): \WP_REST_Response {
		return rest_ensure_response( Settings::get() );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function update_privacy( \WP_REST_Request $request ) {
		$limited = $this->rate_limit( 'settings_privacy', 20, 60 );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}
		$known   = array_keys( Settings::defaults() );
		$unknown = array_diff( array_keys( (array) $request->get_json_params() + (array) $request->get_body_params() ), $known );
		if ( $unknown ) {
			return new \WP_Error( 'inqw_unknown_fields', __( 'Unknown settings fields.', 'inquiry-warden' ), array(
				'status' => 400,
				'fields' => array_values( $unknown ),
			) );
		}
		$incoming = array();
		foreach ( $known as $key ) {
			if ( null !== $request->get_param( $key ) ) {
				$incoming[ $key ] = $request->get_param( $key );
			}
		}
		Settings::save( array_merge( Settings::get(), $incoming ) );
		return rest_ensure_response( Settings::get() );
	}
}
