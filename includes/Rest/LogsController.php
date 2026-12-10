<?php
namespace InquiryWarden\Rest;

use InquiryWarden\Logging\Viewer;
use InquiryWarden\Permissions\Caps;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 49: log viewer API.
 * GET /logs (filters, paging), GET /logs/facets, DELETE /logs (clear).
 */
final class LogsController extends BaseController {

	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/logs',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_logs' ),
					'permission_callback' => array( $this, 'can_view_logs' ),
					'args'                => array(
						// No sanitize_callback on integers: WP skips schema validation (minimum/maximum) when one is set.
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
						'level'    => array(
							'type' => 'string',
							'enum' => \InquiryWarden\Logging\Logger::LEVELS,
						),
						'category' => array( 'type' => 'string' ),
						'source'   => array( 'type' => 'string' ),
						'form_id'  => array( 'type' => 'integer' ),
						'from'     => array( 'type' => 'string' ),
						'to'       => array( 'type' => 'string' ),
						'search'   => array( 'type' => 'string' ),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'clear' ),
					'permission_callback' => array( $this, 'can_manage_settings' ),
					'args'                => array(
						'older_than_days' => array(
							'type' => 'integer',
							'default' => 0,
							'minimum' => 0,
							'maximum' => 3650,
						),
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/logs/facets',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => static fn() => rest_ensure_response( Viewer::facets() ),
				'permission_callback' => array( $this, 'can_view_logs' ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/logs/categories',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => static fn( \WP_REST_Request $r ) => rest_ensure_response( array(
					'days' => (int) $r['days'],
					'categories' => Viewer::category_summary( (int) $r['days'] ),
					'definitions' => \InquiryWarden\Diagnostics\Categorizer::all(),
				) ),
				'permission_callback' => array( $this, 'can_view_logs' ),
				'args'                => array(
					'days' => array(
						'type' => 'integer',
						'default' => 7,
						'minimum' => 1,
						'maximum' => 365,
					),
				),
			)
		);
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function get_logs( \WP_REST_Request $request ) {
		$f = Viewer::filters( array_intersect_key( $request->get_params(), array_flip( array( 'level', 'category', 'source', 'form_id', 'from', 'to', 'search' ) ) ) );
		if ( is_wp_error( $f ) ) {
			return $f;
		}
		$per_page = min( 100, max( 1, (int) $request['per_page'] ) );
		$res      = Viewer::query( $f, (int) $request['page'], $per_page );
		$response = rest_ensure_response( $res['items'] );
		$response->header( 'X-WP-Total', (string) $res['total'] );
		$response->header( 'X-WP-TotalPages', (string) max( 1, (int) ceil( $res['total'] / $per_page ) ) );
		return $response;
	}

	public function clear( \WP_REST_Request $request ): \WP_REST_Response {
		return rest_ensure_response( array( 'deleted' => Viewer::clear( (int) $request['older_than_days'] ) ) );
	}
}
