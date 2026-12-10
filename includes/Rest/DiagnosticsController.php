<?php
namespace InquiryWarden\Rest;

use InquiryWarden\Alerts\Alerts;
use InquiryWarden\Database\Db;
use InquiryWarden\Diagnostics\Categorizer;
use InquiryWarden\Diagnostics\RootCause;
use InquiryWarden\Permissions\Caps;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 51: likely causes for a form, an alert, a log line or a free problem text.
 * GET /forms/{id}/root-causes, GET /alerts/{id}/causes, GET /logs/{id}/causes, POST /diagnostics/root-causes.
 */
final class DiagnosticsController extends BaseController {

	public function register_routes(): void {
		register_rest_route( self::NAMESPACE, '/forms/(?P<id>\d+)/root-causes', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'form' ),
			'permission_callback' => array( $this, 'can_view_monitoring' ),
		) );
		register_rest_route( self::NAMESPACE, '/forms/(?P<id>\d+)/health-score', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'form_score' ),
			'permission_callback' => array( $this, 'can_view_monitoring' ),
		) );
		register_rest_route( self::NAMESPACE, '/diagnostics/health-score', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => static fn() => rest_ensure_response( \InquiryWarden\Diagnostics\HealthScore::for_site() ),
			'permission_callback' => array( $this, 'can_view_monitoring' ),
		) );
		register_rest_route( self::NAMESPACE, '/diagnostics/report', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'report' ),
			'permission_callback' => array( $this, 'can_view_logs' ),
			'args'                => array(
				'form_id' => array(
					'type' => 'integer',
					'minimum' => 1,
				),
			),
		) );
		register_rest_route( self::NAMESPACE, '/guides', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => static fn() => rest_ensure_response( \InquiryWarden\Diagnostics\Guide::all() ),
			'permission_callback' => array( $this, 'can_view_monitoring' ),
		) );
		register_rest_route( self::NAMESPACE, '/guides/(?P<category>[a-z_]+)', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'guide' ),
			'permission_callback' => array( $this, 'can_view_monitoring' ),
		) );
		register_rest_route( self::NAMESPACE, '/guides/(?P<category>[a-z_]+)/progress', array(
			array(
				'methods' => \WP_REST_Server::CREATABLE,
				'callback' => array( $this, 'guide_save' ),
				'permission_callback' => array( $this, 'can_view_monitoring' ),
			),
			array(
				'methods' => \WP_REST_Server::DELETABLE,
				'callback' => array( $this, 'guide_reset' ),
				'permission_callback' => array( $this, 'can_view_monitoring' ),
			),
		) );
		register_rest_route( self::NAMESPACE, '/alerts/(?P<id>\d+)/causes', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'alert' ),
			'permission_callback' => array( $this, 'can_view_monitoring' ),
		) );
		register_rest_route( self::NAMESPACE, '/logs/(?P<id>\d+)/causes', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'log' ),
			'permission_callback' => array( $this, 'can_view_logs' ),
		) );
		register_rest_route( self::NAMESPACE, '/diagnostics/root-causes', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'text' ),
			'permission_callback' => array( $this, 'can_view_monitoring' ),
			'args'                => array(
				'message'  => array(
					'type' => 'string',
					'required' => true,
					'minLength' => 1,
					'maxLength' => 1000,
				),
				'category' => array(
					'type' => 'string',
					'enum' => array_keys( Categorizer::all() ),
				),
			),
		) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function form( \WP_REST_Request $r ) {
		$id = (int) $r['id'];
		if ( ! Db::var( 'SELECT id FROM {forms} WHERE id = %d', array( $id ) ) ) {
			return new \WP_Error( 'inqw_not_found', __( 'Form not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( array(
			'form_id' => $id,
			'problems' => RootCause::for_form( $id ),
		) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function form_score( \WP_REST_Request $r ) {
		$res = \InquiryWarden\Diagnostics\HealthScore::for_form( (int) $r['id'] );
		return null === $res ? new \WP_Error( 'inqw_not_found', __( 'Form not found.', 'inquiry-warden' ), array( 'status' => 404 ) ) : rest_ensure_response( $res );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function report( \WP_REST_Request $r ) {
		if ( ! \InquiryWarden\Permissions\Caps::can( Caps::VIEW_MONITORING ) ) {
			return new \WP_Error( 'inqw_forbidden', __( 'You are not allowed to do this.', 'inquiry-warden' ), array( 'status' => 403 ) );
		}
		$res = \InquiryWarden\Diagnostics\Report::build( $r['form_id'] ? (int) $r['form_id'] : null );
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function guide( \WP_REST_Request $r ) {
		$g = \InquiryWarden\Diagnostics\Guide::get( (string) $r['category'] );
		if ( ! $g ) {
			return new \WP_Error( 'inqw_not_found', __( 'Guide not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( $g + array( 'progress' => \InquiryWarden\Diagnostics\Guide::progress( get_current_user_id(), $g['category'] ) ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function guide_save( \WP_REST_Request $r ) {
		$p   = $r->get_json_params();
		$res = \InquiryWarden\Diagnostics\Guide::save( get_current_user_id(), (string) $r['category'], is_array( $p ) ? ( $p['done'] ?? null ) : null );
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function guide_reset( \WP_REST_Request $r ) {
		$res = \InquiryWarden\Diagnostics\Guide::save( get_current_user_id(), (string) $r['category'], array() );
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function alert( \WP_REST_Request $r ) {
		$a = Alerts::get( (int) $r['id'] );
		if ( ! $a ) {
			return new \WP_Error( 'inqw_not_found', __( 'Alert not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( array(
			'alert_id' => $a['id'],
			'problems' => RootCause::for_alert( $a ),
		) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function log( \WP_REST_Request $r ) {
		$row = Db::row( 'SELECT id, level, category, message FROM {logs} WHERE id = %d', array( (int) $r['id'] ) );
		if ( ! $row ) {
			return new \WP_Error( 'inqw_not_found', __( 'Log entry not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		$problem = array(
			'message' => $row->message,
			'category' => $row->category,
		);
		return rest_ensure_response( array(
			'log_id' => (int) $row->id,
			'problems' => array(
				array(
					'problem' => $problem + array( 'category_label' => Categorizer::label( (string) $row->category ) ),
					'causes' => RootCause::suggest( $problem ),
				),
			),
		) );
	}

	public function text( \WP_REST_Request $r ): \WP_REST_Response {
		$msg = sanitize_text_field( (string) $r['message'] );
		$cat = $r['category'] ? (string) $r['category'] : Categorizer::classify( $msg );
		$problem = array(
			'message' => $msg,
			'category' => $cat,
		);
		return rest_ensure_response( array(
			'problems' => array(
				array(
					'problem' => $problem + array( 'category_label' => Categorizer::label( $cat ) ),
					'causes' => RootCause::suggest( $problem ),
				),
			),
		) );
	}
}
