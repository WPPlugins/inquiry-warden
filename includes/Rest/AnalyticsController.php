<?php
namespace InquiryWarden\Rest;

use InquiryWarden\Analytics\Submissions;
use InquiryWarden\Database\Db;
use InquiryWarden\Permissions\Caps;

defined( 'ABSPATH' ) || exit;

/**
 * Features 56-60: aggregate analytics. GET /analytics/submissions (Feature 56).
 */
final class AnalyticsController extends BaseController {

	public function register_routes(): void {
		register_rest_route( self::NAMESPACE, '/analytics/performance', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'performance' ),
			'permission_callback' => array( $this, 'can_view_monitoring' ),
			'args'                => array(
				'days'    => array(
					'type' => 'integer',
					'default' => 30,
					'minimum' => 1,
					'maximum' => 365,
				),
				'form_id' => array(
					'type' => 'integer',
					'minimum' => 1,
				),
			),
		) );
		register_rest_route( self::NAMESPACE, '/analytics/conversion', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'conversion' ),
			'permission_callback' => array( $this, 'can_view_monitoring' ),
			'args'                => array(
				'days'    => array(
					'type' => 'integer',
					'default' => 30,
					'minimum' => 1,
					'maximum' => 365,
				),
				'form_id' => array(
					'type' => 'integer',
					'minimum' => 1,
				),
			),
		) );
		register_rest_route( self::NAMESPACE, '/analytics/email', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'email' ),
			'permission_callback' => array( $this, 'can_view_monitoring' ),
			'args'                => array(
				'days'    => array(
					'type' => 'integer',
					'default' => 30,
					'minimum' => 1,
					'maximum' => 365,
				),
				'form_id' => array(
					'type' => 'integer',
					'minimum' => 1,
				),
			),
		) );
		register_rest_route( self::NAMESPACE, '/analytics/failures', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'failures' ),
			'permission_callback' => array( $this, 'can_view_monitoring' ),
			'args'                => array(
				'days'    => array(
					'type' => 'integer',
					'default' => 30,
					'minimum' => 1,
					'maximum' => 365,
				),
				'form_id' => array(
					'type' => 'integer',
					'minimum' => 1,
				),
			),
		) );
		register_rest_route( self::NAMESPACE, '/analytics/submissions', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'submissions' ),
			'permission_callback' => array( $this, 'can_view_submissions' ),
			'args'                => array(
				'days'    => array(
					'type' => 'integer',
					'default' => 30,
					'minimum' => 1,
					'maximum' => 365,
				),
				'form_id' => array(
					'type' => 'integer',
					'minimum' => 1,
				),
			),
		) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function performance( \WP_REST_Request $r ) {
		$form = $r['form_id'] ? (int) $r['form_id'] : null;
		if ( $form && ! Db::var( 'SELECT id FROM {forms} WHERE id = %d', array( $form ) ) ) {
			return new \WP_Error( 'inqw_not_found', __( 'Form not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( \InquiryWarden\Analytics\Performance::build( (int) $r['days'], $form ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function conversion( \WP_REST_Request $r ) {
		$form = $r['form_id'] ? (int) $r['form_id'] : null;
		if ( $form && ! Db::var( 'SELECT id FROM {forms} WHERE id = %d', array( $form ) ) ) {
			return new \WP_Error( 'inqw_not_found', __( 'Form not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( \InquiryWarden\Analytics\Conversion::build( (int) $r['days'], $form ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function email( \WP_REST_Request $r ) {
		$form = $r['form_id'] ? (int) $r['form_id'] : null;
		if ( $form && ! Db::var( 'SELECT id FROM {forms} WHERE id = %d', array( $form ) ) ) {
			return new \WP_Error( 'inqw_not_found', __( 'Form not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( \InquiryWarden\Analytics\Email::build( (int) $r['days'], $form ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function failures( \WP_REST_Request $r ) {
		$form = $r['form_id'] ? (int) $r['form_id'] : null;
		if ( $form && ! Db::var( 'SELECT id FROM {forms} WHERE id = %d', array( $form ) ) ) {
			return new \WP_Error( 'inqw_not_found', __( 'Form not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( \InquiryWarden\Analytics\Failures::build( (int) $r['days'], $form ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function submissions( \WP_REST_Request $r ) {
		$form = $r['form_id'] ? (int) $r['form_id'] : null;
		if ( $form && ! Db::var( 'SELECT id FROM {forms} WHERE id = %d', array( $form ) ) ) {
			return new \WP_Error( 'inqw_not_found', __( 'Form not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( Submissions::build( (int) $r['days'], $form ) );
	}
}
