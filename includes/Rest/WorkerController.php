<?php
namespace InquiryWarden\Rest;

use InquiryWarden\Adapters\Registry;
use InquiryWarden\Database\Db;
use InquiryWarden\Discovery\Discovery;
use InquiryWarden\Testing\BasicChecker;
use InquiryWarden\Testing\BrowserResults;

defined( 'ABSPATH' ) || exit;

/**
 * Routes used by the browser worker. They are public in the WordPress sense and
 * protected by the HMAC signature of the paired site token (Cloud\RequestAuth).
 *
 * GET  /worker/job?form_id=   what to test
 * POST /worker/result         the outcome (JSON body)
 */
final class WorkerController extends BaseController {

	public const MAX_BODY = 4194304;

	public function register_routes(): void {
		register_rest_route( self::NAMESPACE, '/worker/job', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'job' ),
			'permission_callback' => array( $this, 'check_signature' ), // Signed by the paired worker, not a login.
			'args'                => array(
				'form_id' => array(
					'type' => 'integer',
					'required' => true,
					'minimum' => 1,
				),
			),
		) );
		register_rest_route( self::NAMESPACE, '/worker/result', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'result' ),
			'permission_callback' => array( $this, 'check_result_request' ), // Size limit, then the worker signature.
		) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function job( \WP_REST_Request $request ) {
		$form = Db::row( 'SELECT * FROM {forms} WHERE id = %d', array( (int) $request['form_id'] ) );
		if ( ! $form || 'active' !== $form->status ) {
			return new \WP_Error( 'inqw_unknown_form', __( 'Unknown or inactive form.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		$adapter = Registry::get( (string) $form->builder );
		if ( ! $adapter || ! method_exists( $adapter, 'frontend_markers' ) ) {
			return new \WP_Error( 'inqw_not_testable', __( 'This builder cannot be tested yet.', 'inquiry-warden' ), array( 'status' => 422 ) );
		}
		$urls = array();
		foreach ( Discovery::stored_locations( (int) $form->id ) as $l ) {
			if ( BasicChecker::is_own_site( (string) $l['url'] ) ) {
				$urls[] = (string) $l['url'];
			}
		}
		if ( ! $urls ) {
			return new \WP_Error( 'inqw_not_testable', __( 'No page of this site is known for this form.', 'inquiry-warden' ), array( 'status' => 422 ) );
		}
		return rest_ensure_response(
			/** Add-ons (Pro) may add data for the browser worker, e.g. custom test steps. */
			apply_filters(
				'inqw_worker_job',
				array(
					'form'         => array(
						'id' => (int) $form->id,
						'name' => (string) $form->name,
					),
					'locations'    => $urls,
					'markers'      => (array) $adapter->frontend_markers( (string) $form->external_id ),
					'fields'       => (array) json_decode( (string) $form->fields_json, true ),
					'allowed_host' => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
					'timeout_ms'   => 20000,
				),
				$form
			)
		);
	}

	/**
	 * Permission callback for POST /worker/result: refuse oversized bodies before checking the signature.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return true|\WP_Error
	 */
	public function check_result_request( \WP_REST_Request $request ) {
		if ( strlen( (string) $request->get_body() ) > self::MAX_BODY ) {
			return new \WP_Error( 'inqw_too_large', __( 'The result is too large.', 'inquiry-warden' ), array( 'status' => 413 ) );
		}
		return $this->check_signature( $request );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function result( \WP_REST_Request $request ) {
		$body    = (string) $request->get_body();
		$payload = json_decode( $body, true );
		if ( ! is_array( $payload ) ) {
			return new \WP_Error( 'inqw_bad_json', __( 'The body must be JSON.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		$run = BrowserResults::ingest( $payload );
		if ( is_wp_error( $run ) ) {
			return $run;
		}
		$resp = rest_ensure_response( array(
			'run_id' => $run['id'],
			'status' => $run['status'],
		) );
		$resp->set_status( 201 );
		return $resp;
	}
}
