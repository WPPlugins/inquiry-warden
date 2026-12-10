<?php
namespace InquiryWarden\Rest;

use InquiryWarden\Database\Db;
use InquiryWarden\Permissions\Caps;
use InquiryWarden\Testing\Availability;
use InquiryWarden\Testing\Protection;
use InquiryWarden\Testing\Runner;

defined( 'ABSPATH' ) || exit;

/**
 * POST /forms/{id}/test     run a basic check now (Feature 18)
 * GET  /forms/{id}/tests    run history for a form (newest first)
 * GET  /tests/{run_id}      one run with all checks
 */
final class TestsController extends BaseController {

	public function register_routes(): void {
		register_rest_route( self::NAMESPACE, '/forms/(?P<id>\d+)/test', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'run' ),
			'permission_callback' => array( $this, 'can_manage_monitoring' ),
		) );
		register_rest_route( self::NAMESPACE, '/forms/(?P<id>\d+)/availability', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'availability' ),
			'permission_callback' => array( $this, 'can_view_monitoring' ),
		) );
		register_rest_route( self::NAMESPACE, '/forms/(?P<id>\d+)/protection', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'protection' ),
			'permission_callback' => array( $this, 'can_view_monitoring' ),
		) );
		register_rest_route( self::NAMESPACE, '/forms/(?P<id>\d+)/tests', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'history' ),
			'permission_callback' => array( $this, 'can_view_monitoring' ),
			'args'                => array(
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
				'status'   => array(
					'type' => 'string',
					'enum' => array( 'passed', 'warning', 'failed', 'error' ),
				),
				'run_type' => array(
					'type' => 'string',
					'enum' => array( 'manual', 'scheduled', 'post_update', 'retest' ),
				),
				'engine'   => array(
					'type' => 'string',
					'enum' => array( 'basic', 'browser' ),
				),
				'from'     => array(
					'type' => 'string',
					'pattern' => '^\d{4}-\d{2}-\d{2}$',
				),
				'to'       => array(
					'type' => 'string',
					'pattern' => '^\d{4}-\d{2}-\d{2}$',
				),
			),
		) );
		register_rest_route( self::NAMESPACE, '/forms/(?P<id>\d+)/tests/stats', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'stats' ),
			'permission_callback' => array( $this, 'can_view_monitoring' ),
		) );
		register_rest_route( self::NAMESPACE, '/tests/(?P<a>\d+)/compare/(?P<b>\d+)', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => static function ( \WP_REST_Request $r ) {
				$res = \InquiryWarden\Testing\History::compare( (int) $r['a'], (int) $r['b'] );
				return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
			},
			'permission_callback' => array( $this, 'can_view_monitoring' ),
		) );
		register_rest_route( self::NAMESPACE, '/forms/(?P<id>\d+)/compare-latest', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => static function ( \WP_REST_Request $r ) {
				if ( ! Db::var( 'SELECT id FROM {forms} WHERE id = %d', array( (int) $r['id'] ) ) ) {
					return new \WP_Error( 'inqw_not_found', __( 'Form not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
				}
				$res = \InquiryWarden\Testing\History::compare_baseline( (int) $r['id'], (string) ( $r['baseline'] ?: 'previous' ) );
				return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
			},
			'permission_callback' => array( $this, 'can_view_monitoring' ),
			'args'                => array( 'baseline' => array( 'type' => 'string' ) ),
		) );
		register_rest_route( self::NAMESPACE, '/tests/(?P<run_id>\d+)', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'get_run' ),
			'permission_callback' => array( $this, 'can_view_monitoring' ),
		) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function run( \WP_REST_Request $request ) {
		// One test per form every 10 seconds, and 30 per minute overall.
		$form_id = (int) $request['id'];
		$lock    = 'inqw_testlock_' . $form_id;
		if ( false !== get_transient( $lock ) ) {
			return new \WP_Error( 'inqw_test_too_soon', __( 'A test for this form just ran. Please wait a few seconds.', 'inquiry-warden' ), array( 'status' => 429 ) );
		}
		$limited = $this->rate_limit( 'form_test', 30, 60 );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}
		set_transient( $lock, 1, 10 );
		$run = Runner::run_basic( $form_id, 'manual', get_current_user_id() );
		if ( is_wp_error( $run ) ) {
			delete_transient( $lock );
			return $run;
		}
		return rest_ensure_response( $run );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function stats( \WP_REST_Request $request ) {
		$form_id = (int) $request['id'];
		if ( ! Db::var( 'SELECT id FROM {forms} WHERE id = %d', array( $form_id ) ) ) {
			return new \WP_Error( 'inqw_not_found', __( 'Form not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( \InquiryWarden\Testing\History::stats( $form_id ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function protection( \WP_REST_Request $request ) {
		$form_id = (int) $request['id'];
		if ( ! Db::var( 'SELECT id FROM {forms} WHERE id = %d', array( $form_id ) ) ) {
			return new \WP_Error( 'inqw_not_found', __( 'Form not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( Protection::for_form( $form_id ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function availability( \WP_REST_Request $request ) {
		$form_id = (int) $request['id'];
		if ( ! Db::var( 'SELECT id FROM {forms} WHERE id = %d', array( $form_id ) ) ) {
			return new \WP_Error( 'inqw_not_found', __( 'Form not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( Availability::for_form( $form_id ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function history( \WP_REST_Request $request ) {
		$form_id = (int) $request['id'];
		if ( ! Db::var( 'SELECT id FROM {forms} WHERE id = %d', array( $form_id ) ) ) {
			return new \WP_Error( 'inqw_not_found', __( 'Form not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		$per   = min( 100, max( 1, (int) $request['per_page'] ) );
		$page  = max( 1, (int) $request['page'] );
		$query = Db::from( 'test_runs' )->where_eq( 'form_id', $form_id );
		foreach ( array( 'status', 'run_type', 'engine' ) as $col ) {
			if ( ! empty( $request[ $col ] ) ) {
				$query->where_eq( $col, (string) $request[ $col ] );
			}
		}
		if ( ! empty( $request['from'] ) ) {
			$query->where( 'started_at >= %s', $request['from'] . ' 00:00:00' );
		}
		if ( ! empty( $request['to'] ) ) {
			$query->where( 'started_at <= %s', $request['to'] . ' 23:59:59' );
		}
		$total = $query->count();
		$rows  = $query->order_by( 'id', 'DESC' )->limit( $per )->offset( ( $page - 1 ) * $per )->results();
		$resp  = rest_ensure_response( array_map( static fn( $r ) => Runner::present( $r ), $rows ) );
		$resp->header( 'X-WP-Total', (string) $total );
		$resp->header( 'X-WP-TotalPages', (string) max( 1, (int) ceil( $total / $per ) ) );
		return $resp;
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function get_run( \WP_REST_Request $request ) {
		$run = Runner::get( (int) $request['run_id'] );
		return $run ? rest_ensure_response( $run ) : new \WP_Error( 'inqw_not_found', __( 'Test run not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
	}
}
