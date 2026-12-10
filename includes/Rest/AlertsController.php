<?php
namespace InquiryWarden\Rest;

use InquiryWarden\Alerts\Alerts;
use InquiryWarden\Database\Db;
use InquiryWarden\Permissions\Caps;

defined( 'ABSPATH' ) || exit;

/**
 * GET /alerts, GET/POST /settings/alerts (Feature 41).
 */
final class AlertsController extends BaseController {

	public function register_routes(): void {
		$this->channel_routes();
		$this->rule_routes();
		$this->assignment_routes();
		$this->escalation_routes();
		$this->quiet_routes();
		register_rest_route( self::NAMESPACE, '/alerts', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'list' ),
			'permission_callback' => array( $this, 'can_view_monitoring' ),
			'args'                => array(
				'status'   => array(
					'type' => 'string',
					'enum' => array( 'open', 'resolved', 'all' ),
					'default' => 'open',
				),
				'page'     => array(
					'type' => 'integer',
					'default' => 1,
					'minimum' => 1,
				),
				'per_page' => array(
					'type' => 'integer',
					'default' => 20,
					'minimum' => 1,
					'maximum' => 100,
				),
				'kind'     => array(
					'type' => 'string',
					'enum' => \InquiryWarden\Alerts\Rules::KINDS,
				),
				'severity' => array(
					'type' => 'string',
					'enum' => array( 'info', 'warning', 'critical' ),
				),
				'form_id'  => array(
					'type' => 'integer',
					'minimum' => 1,
				),
				'from'     => array(
					'type' => 'string',
					'pattern' => '^\\d{4}-\\d{2}-\\d{2}$',
				),
				'to'       => array(
					'type' => 'string',
					'pattern' => '^\\d{4}-\\d{2}-\\d{2}$',
				),
			),
		) );
		register_rest_route( self::NAMESPACE, '/alerts/(?P<id>\\d+)/history', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => static function ( \WP_REST_Request $r ) {
				$h = Alerts::history( (int) $r['id'] );
				return null === $h ? new \WP_Error( 'inqw_not_found', __( 'Alert not found.', 'inquiry-warden' ), array( 'status' => 404 ) ) : rest_ensure_response( $h );
			},
			'permission_callback' => array( $this, 'can_view_monitoring' ),
		) );
		register_rest_route( self::NAMESPACE, '/settings/alerts', array(
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => fn() => rest_ensure_response( $this->settings() ),
				'permission_callback' => array( $this, 'can_manage_settings' ),
			),
			array(
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'save' ),
				'permission_callback' => array( $this, 'can_manage_settings' ),
				'args'                => array(
					'enabled'    => array( 'type' => 'boolean' ),
					'recipients' => array(
						'type' => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'recovery'   => array( 'type' => 'boolean' ),
				),
			),
		) );
	}

	private function quiet_routes(): void {
		register_rest_route( self::NAMESPACE, '/settings/quiet-hours', array(
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => static fn() => rest_ensure_response( array_merge( \InquiryWarden\Alerts\Quiet::settings(), array(
					'active_now' => \InquiryWarden\Alerts\Quiet::is_quiet(),
					'timezone' => wp_timezone_string(),
				) ) ),
				'permission_callback' => array( $this, 'can_manage_settings' ),
			),
			array(
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => static function ( \WP_REST_Request $r ) {
					$res = \InquiryWarden\Alerts\Quiet::save( $r->get_json_params() ?: $r->get_params() );
					return is_wp_error( $res ) ? $res : rest_ensure_response( array_merge( $res, array(
						'active_now' => \InquiryWarden\Alerts\Quiet::is_quiet(),
						'timezone' => wp_timezone_string(),
					) ) );
				},
				'permission_callback' => array( $this, 'can_manage_settings' ),
			),
		) );
	}

	private function escalation_routes(): void {
		register_rest_route( self::NAMESPACE, '/settings/escalation', array(
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => static fn() => rest_ensure_response( array_merge( \InquiryWarden\Alerts\Escalation::settings(), array( 'effective_recipients' => \InquiryWarden\Alerts\Escalation::recipients() ) ) ),
				'permission_callback' => array( $this, 'can_manage_settings' ),
			),
			array(
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => static function ( \WP_REST_Request $r ) {
					$res = \InquiryWarden\Alerts\Escalation::save( $r->get_json_params() ?: $r->get_params() );
					return is_wp_error( $res ) ? $res : rest_ensure_response( array_merge( $res, array( 'effective_recipients' => \InquiryWarden\Alerts\Escalation::recipients() ) ) );
				},
				'permission_callback' => array( $this, 'can_manage_settings' ),
			),
		) );
	}

	private function assignment_routes(): void {
		register_rest_route( self::NAMESPACE, '/alerts/assignees', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => static fn() => rest_ensure_response( \InquiryWarden\Alerts\Owners::assignees() ),
			'permission_callback' => array( $this, 'can_view_monitoring' ),
		) );
		register_rest_route( self::NAMESPACE, '/alerts/(?P<id>\d+)/assign', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => static function ( \WP_REST_Request $r ) {
				$uid = $r->get_param( 'user_id' );
				$res = Alerts::assign( (int) $r['id'], null === $uid || '' === $uid ? null : (int) $uid, get_current_user_id() );
				return is_wp_error( $res ) ? $res : rest_ensure_response( Alerts::get( (int) $r['id'] ) );
			},
			'permission_callback' => array( $this, 'can_manage_monitoring' ),
		) );
		register_rest_route( self::NAMESPACE, '/alerts/(?P<id>\d+)/acknowledge', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => static function ( \WP_REST_Request $r ) {
				$res = Alerts::acknowledge( (int) $r['id'], get_current_user_id() );
				return is_wp_error( $res ) ? $res : rest_ensure_response( Alerts::get( (int) $r['id'] ) );
			},
			'permission_callback' => array( $this, 'can_manage_monitoring' ),
		) );
		register_rest_route( self::NAMESPACE, '/forms/(?P<id>\d+)/alert-owner', array(
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => static fn( \WP_REST_Request $r ) => rest_ensure_response( array( 'user_id' => \InquiryWarden\Alerts\Owners::for_form( (int) $r['id'] ) ) ),
				'permission_callback' => array( $this, 'can_view_monitoring' ),
			),
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => static function ( \WP_REST_Request $r ) {
					if ( ! Db::var( 'SELECT id FROM {forms} WHERE id = %d', array( (int) $r['id'] ) ) ) {
						return new \WP_Error( 'inqw_not_found', __( 'Form not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
					}
					$uid = $r->get_param( 'user_id' );
					$res = \InquiryWarden\Alerts\Owners::set( (int) $r['id'], null === $uid || '' === $uid ? null : (int) $uid );
					return is_wp_error( $res ) ? $res : rest_ensure_response( array( 'user_id' => \InquiryWarden\Alerts\Owners::for_form( (int) $r['id'] ) ) );
				},
				'permission_callback' => array( $this, 'can_manage_monitoring' ),
			),
		) );
	}

	private function rule_routes(): void {
		register_rest_route( self::NAMESPACE, '/settings/alert-rules', array(
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => static fn() => rest_ensure_response( \InquiryWarden\Alerts\Rules::public_list() ),
				'permission_callback' => array( $this, 'can_manage_settings' ),
			),
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => static function ( \WP_REST_Request $r ) {
					$res = \InquiryWarden\Alerts\Rules::add( $r->get_json_params() ?: $r->get_params() );
					return is_wp_error( $res ) ? $res : rest_ensure_response( \InquiryWarden\Alerts\Rules::public_list() );
				},
				'permission_callback' => array( $this, 'can_manage_settings' ),
			),
		) );
		register_rest_route( self::NAMESPACE, '/settings/alert-rules/(?P<id>[a-z0-9]{6,12})', array(
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => static fn( \WP_REST_Request $r ) => \InquiryWarden\Alerts\Rules::update( (string) $r['id'], array(
					'enabled' => $r['enabled'],
					'name' => $r['name'],
				) ) ? rest_ensure_response( \InquiryWarden\Alerts\Rules::public_list() ) : new \WP_Error( 'inqw_not_found', __( 'Rule not found.', 'inquiry-warden' ), array( 'status' => 404 ) ),
				'permission_callback' => array( $this, 'can_manage_settings' ),
				'args'                => array(
					'enabled' => array( 'type' => 'boolean' ),
					'name' => array(
						'type' => 'string',
						'maxLength' => 60,
					),
				),
			),
			array(
				'methods'             => \WP_REST_Server::DELETABLE,
				'callback'            => static fn( \WP_REST_Request $r ) => \InquiryWarden\Alerts\Rules::remove( (string) $r['id'] ) ? rest_ensure_response( \InquiryWarden\Alerts\Rules::public_list() ) : new \WP_Error( 'inqw_not_found', __( 'Rule not found.', 'inquiry-warden' ), array( 'status' => 404 ) ),
				'permission_callback' => array( $this, 'can_manage_settings' ),
			),
		) );
	}

	private function channel_routes(): void {
		register_rest_route( self::NAMESPACE, '/settings/alert-channels', array(
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => static fn() => rest_ensure_response( \InquiryWarden\Alerts\Channels\Registry::all_public() ),
				'permission_callback' => array( $this, 'can_manage_settings' ),
			),
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => static function ( \WP_REST_Request $r ) {
					$res = \InquiryWarden\Alerts\Channels\Registry::add( (string) $r['type'], (string) $r['name'], (string) $r['url'], null === $r['enabled'] ? true : (bool) $r['enabled'] );
					return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
				},
				'permission_callback' => array( $this, 'can_manage_settings' ),
				'args'                => array(
					'type'    => array(
						'type' => 'string',
						'required' => true,
					),
					'name'    => array(
						'type' => 'string',
						'required' => true,
						'maxLength' => 60,
					),
					'url'     => array(
						'type' => 'string',
						'required' => true,
						'maxLength' => 500,
					),
					'enabled' => array( 'type' => 'boolean' ),
				),
			),
		) );
		register_rest_route( self::NAMESPACE, '/settings/alert-channels/(?P<id>[a-z0-9]{6,20})', array(
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => static function ( \WP_REST_Request $r ) {
					return \InquiryWarden\Alerts\Channels\Registry::update( (string) $r['id'], array(
						'enabled' => $r['enabled'],
						'name' => $r['name'],
					) ) ? rest_ensure_response( \InquiryWarden\Alerts\Channels\Registry::all_public() ) : new \WP_Error( 'inqw_not_found', __( 'Channel not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
				},
				'permission_callback' => array( $this, 'can_manage_settings' ),
				'args'                => array(
					'enabled' => array( 'type' => 'boolean' ),
					'name' => array(
						'type' => 'string',
						'maxLength' => 60,
					),
				),
			),
			array(
				'methods'             => \WP_REST_Server::DELETABLE,
				'callback'            => static fn( \WP_REST_Request $r ) => \InquiryWarden\Alerts\Channels\Registry::remove( (string) $r['id'] ) ? rest_ensure_response( \InquiryWarden\Alerts\Channels\Registry::all_public() ) : new \WP_Error( 'inqw_not_found', __( 'Channel not found.', 'inquiry-warden' ), array( 'status' => 404 ) ),
				'permission_callback' => array( $this, 'can_manage_settings' ),
			),
		) );
		register_rest_route( self::NAMESPACE, '/settings/alert-channels/(?P<id>[a-z0-9]{6,20})/test', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => function ( \WP_REST_Request $r ) {
				$ch = \InquiryWarden\Alerts\Channels\Registry::find( (string) $r['id'] );
				if ( ! $ch || '' === $ch['url'] ) {
					return new \WP_Error( 'inqw_not_found', __( 'Channel not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
				}
				$limited = $this->rate_limit( 'alert_channel_test', 10, 600 );
				if ( is_wp_error( $limited ) ) {
					return $limited;
				}
				$now   = gmdate( 'Y-m-d\TH:i:s\Z' );
				$alert = array(
					'id' => 0,
					'form_id' => 0,
					'form_name' => '-',
					'kind' => 'test',
					'severity' => 'info',
					'title' => __( 'Test message from Inquiry Warden', 'inquiry-warden' ),
					'message' => __( 'This is a test. Your alert channel is working. No action is needed.', 'inquiry-warden' ),
					'status' => 'open',
					'occurrences' => 1,
					'first_at' => $now,
				);
				return rest_ensure_response( \InquiryWarden\Alerts\Channels\Webhook::send( $ch, 'alert.test', $alert ) );
			},
			'permission_callback' => array( $this, 'can_manage_settings' ),
		) );
	}

	/** @return array<string,mixed> */
	private function settings(): array {
		return array(
			'enabled' => Alerts::enabled(),
			'recovery' => Alerts::recovery_enabled(),
			'recipients' => array_values( array_filter( array_map( 'sanitize_email', (array) get_option( Alerts::OPT_RECIPIENTS, array() ) ) ) ),
			'effective_recipients' => Alerts::recipients(),
		);
	}

	public function list( \WP_REST_Request $r ): \WP_REST_Response {
		$f    = array();
		foreach ( array( 'kind', 'severity', 'form_id', 'from', 'to' ) as $k ) {
			if ( null !== $r[ $k ] && '' !== $r[ $k ] ) {
				$f[ $k ] = $r[ $k ];
			}
		}
		$d    = Alerts::list( (string) $r['status'], (int) $r['page'], (int) $r['per_page'], $f );
		$resp = rest_ensure_response( $d['items'] );
		$resp->header( 'X-WP-Total', (string) $d['total'] );
		$resp->header( 'X-WP-TotalPages', (string) max( 1, (int) ceil( $d['total'] / max( 1, (int) $r['per_page'] ) ) ) );
		return $resp;
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function save( \WP_REST_Request $r ) {
		if ( null !== $r['recipients'] ) {
			$list = Alerts::sanitize_recipients( $r['recipients'] );
			if ( is_wp_error( $list ) ) {
				return $list;
			}
			update_option( Alerts::OPT_RECIPIENTS, $list, false );
		}
		if ( null !== $r['recovery'] ) {
			update_option( Alerts::OPT_RECOVERY, $r['recovery'] ? 1 : 0, false );
		}
		if ( null !== $r['enabled'] ) {
			update_option( Alerts::OPT_ENABLED, $r['enabled'] ? 1 : 0, false );
		}
		return rest_ensure_response( $this->settings() );
	}
}
