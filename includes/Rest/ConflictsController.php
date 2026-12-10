<?php
namespace InquiryWarden\Rest;

use InquiryWarden\Conflicts\Detector;
use InquiryWarden\Conflicts\Journal;
use InquiryWarden\Database\Db;
use InquiryWarden\Permissions\Caps;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 79: GET /forms/{id}/conflicts and GET /diagnostics/changes.
 */
final class ConflictsController extends BaseController {

	public function register_routes(): void {
		register_rest_route( self::NAMESPACE, '/forms/(?P<id>\d+)/conflicts', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => static function ( \WP_REST_Request $r ) {
				if ( ! Db::var( 'SELECT id FROM {forms} WHERE id = %d', array( (int) $r['id'] ) ) ) {
					return new \WP_Error( 'inqw_not_found', __( 'Form not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
				}
				return rest_ensure_response( Detector::for_form( (int) $r['id'] ) );
			},
			'permission_callback' => array( $this, 'can_view_monitoring' ),
		) );
		register_rest_route( self::NAMESPACE, '/diagnostics/changes', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => static fn( \WP_REST_Request $r ) => rest_ensure_response( array_map( static fn( $j ) => $j + array( 'label' => Journal::label( (string) $j['kind'] ) ), Journal::all( (int) $r['limit'] ) ) ),
			'permission_callback' => array( $this, 'can_view_monitoring' ),
			'args'                => array(
				'limit' => array(
					'type' => 'integer',
					'default' => 50,
					'minimum' => 1,
					'maximum' => 100,
				),
			),
		) );
	}
}
