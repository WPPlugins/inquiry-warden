<?php
namespace InquiryWarden\Rest;

use InquiryWarden\Adapters\Registry;
use InquiryWarden\Database\Db;
use InquiryWarden\Permissions\Caps;

defined( 'ABSPATH' ) || exit;

/**
 * GET /forms        list (search, filter, sort, paginate)
 * GET /forms/{id}   details (fields, locations)
 *
 * Statistics come only from stored records. When there is no data the API
 * returns null (never a made-up number): last_successful_test_at is null and
 * health is "unknown" until monitoring exists.
 */
final class FormsController extends BaseController {

	private const ORDERBY = array(
		'name'            => 'f.name',
		'builder'         => 'f.builder',
		'status'          => 'f.status',
		'id'              => 'f.id',
		'submissions'     => 'submission_count',
		'last_submission' => 'last_submission_at',
		'first_seen'      => 'f.first_seen_at',
	);

	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/forms',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_forms' ),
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
					'search'   => array(
						'type' => 'string',
						'maxLength' => 200,
					),
					'builder'  => array(
						'type' => 'string',
						'pattern' => '^[a-z0-9_]{0,40}$',
					),
					'status'   => array(
						'type' => 'string',
						'enum' => array( '', 'all', 'active', 'draft', 'trashed', 'deleted' ),
					),
					'orderby'  => array(
						'type' => 'string',
						'enum' => array_keys( self::ORDERBY ),
						'default' => 'name',
					),
					'order'    => array(
						'type' => 'string',
						'enum' => array( 'asc', 'desc' ),
						'default' => 'asc',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/forms/(?P<id>\d+)/changes',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_changes' ),
				'permission_callback' => array( $this, 'can_view_monitoring' ),
				'args'                => array(
					'page'     => array(
						'type' => 'integer',
						'default' => 1,
						'minimum' => 1,
					),
					'per_page' => array(
						'type' => 'integer',
						'default' => 50,
						'minimum' => 1,
						'maximum' => 100,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/forms/(?P<id>\d+)',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_form' ),
				'permission_callback' => array( $this, 'can_view_monitoring' ),
			)
		);
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function get_changes( \WP_REST_Request $request ) {
		$form_id = (int) $request['id'];
		if ( ! Db::var( 'SELECT id FROM {forms} WHERE id = %d', array( $form_id ) ) ) {
			return new \WP_Error( 'inqw_not_found', __( 'Form not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		$per_page = min( 100, max( 1, (int) $request['per_page'] ) );
		$page     = max( 1, (int) $request['page'] );
		$total    = (int) Db::var( 'SELECT COUNT(*) FROM {form_changes} WHERE form_id = %d', array( $form_id ) );
		$rows     = Db::results( 'SELECT * FROM {form_changes} WHERE form_id = %d ORDER BY id DESC LIMIT %d OFFSET %d', array( $form_id, $per_page, ( $page - 1 ) * $per_page ) );

		$items = array_map(
			function ( $r ) {
				$detail = $r->detail_json ? json_decode( $r->detail_json, true ) : array();
				$detail = is_array( $detail ) ? $detail : array();
				return array(
					'id'                 => (int) $r->id,
					'type'               => (string) $r->change_type,
					'summary'            => \InquiryWarden\Discovery\ChangeDetector::describe( (string) $r->change_type, $detail ),
					'detail'             => (object) $detail,
					'affects_monitoring' => (bool) $r->affects_monitoring,
					'created_at'         => $this->iso( $r->created_at ),
				);
			},
			$rows
		);
		$response = rest_ensure_response( $items );
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) max( 1, (int) ceil( $total / $per_page ) ) );
		return $response;
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function list_forms( \WP_REST_Request $request ) {
		$base = Db::from( 'forms', 'f' );

		$status = (string) $request['status'];
		if ( 'all' !== $status ) {
			if ( '' === $status ) {
				$base->where( "f.status <> 'deleted'" );
			} else {
				$base->where_eq( 'f.status', $status );
			}
		}
		if ( '' !== (string) $request['builder'] ) {
			$base->where_eq( 'f.builder', (string) $request['builder'] );
		}
		if ( '' !== trim( (string) $request['search'] ) ) {
			$like = '%' . Db::like( trim( (string) $request['search'] ) ) . '%';
			$base->where( '( f.name LIKE %s OR f.external_id LIKE %s OR EXISTS ( SELECT 1 FROM {form_locations} l WHERE l.form_id = f.id AND l.url LIKE %s ) )', $like, $like, $like );
		}

		$orderby = self::ORDERBY[ $request['orderby'] ] ?? 'f.name';
		$order   = 'desc' === $request['order'] ? 'DESC' : 'ASC';

		$per_page = min( 100, max( 1, (int) $request['per_page'] ) );
		$page     = max( 1, (int) $request['page'] );

		$total = $base->count();
		$query = $this->with_summary( clone $base );
		if ( 'last_submission_at' === $orderby ) {
			// NULL values (no submissions yet) always sort last.
			$query->order_by_raw( 'last_submission_at IS NULL' );
		}
		$rows = $query->order_by( $orderby, $order )->order_by( 'f.id', 'ASC' )->limit( $per_page )->offset( ( $page - 1 ) * $per_page )->results();

		if ( '' !== Db::last_error() ) {
			// Never present a database failure as an empty list.
			\InquiryWarden\Logging\Logger::error( 'Forms list query failed', array( 'db_error' => Db::last_error() ), 'integration', 'forms_api' );
			return new \WP_Error( 'inqw_db_error', __( 'The forms list could not be loaded.', 'inquiry-warden' ), array( 'status' => 500 ) );
		}

		$locations = $this->locations_for( wp_list_pluck( $rows, 'id' ) );
		$items     = array_map( fn( $r ) => $this->present( $r, $locations[ (int) $r->id ] ?? array(), false ), $rows );

		$response = rest_ensure_response( $items );
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) max( 1, (int) ceil( $total / $per_page ) ) );
		return $response;
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function get_form( \WP_REST_Request $request ) {
		$row = $this->with_summary( Db::from( 'forms', 'f' )->where_eq( 'f.id', (int) $request['id'] ) )->row();
		if ( ! $row ) {
			return new \WP_Error( 'inqw_not_found', __( 'Form not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		$locations = $this->locations_for( array( (int) $row->id ) );
		return rest_ensure_response( $this->present( $row, $locations[ (int) $row->id ] ?? array(), true ) );
	}

	/**
	 * Add what a form card shows besides the form itself: submission counts, recent changes and the last test runs.
	 */
	private function with_summary( \InquiryWarden\Database\QueryBuilder $query ): \InquiryWarden\Database\QueryBuilder {
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
		return $query
			->select(
				'f.*',
				'( SELECT COUNT(*) FROM {submissions} s WHERE s.form_id = f.id AND s.is_synthetic = 0 ) AS submission_count',
				'( SELECT MAX(s2.submitted_at) FROM {submissions} s2 WHERE s2.form_id = f.id AND s2.is_synthetic = 0 ) AS last_submission_at'
			)
			->select_raw( '( SELECT COUNT(*) FROM {form_changes} c WHERE c.form_id = f.id AND c.affects_monitoring = 1 AND c.created_at >= %s ) AS recent_changes', $cutoff )
			->select(
				"( SELECT r.status FROM {test_runs} r WHERE r.form_id = f.id AND r.status IN ('passed','warning','failed') ORDER BY r.id DESC LIMIT 1 ) AS last_run_status",
				"( SELECT r.engine FROM {test_runs} r WHERE r.form_id = f.id AND r.status IN ('passed','warning','failed') ORDER BY r.id DESC LIMIT 1 ) AS last_run_engine",
				"( SELECT r.finished_at FROM {test_runs} r WHERE r.form_id = f.id AND r.status IN ('passed','warning','failed') ORDER BY r.id DESC LIMIT 1 ) AS last_run_at",
				"( SELECT MAX(r.finished_at) FROM {test_runs} r WHERE r.form_id = f.id AND r.status = 'passed' ) AS last_passed_at"
			);
	}

	/**
	 * @param int[] $ids
	 * @return array<int,array<int,array<string,mixed>>>
	 */
	private function locations_for( array $ids ): array {
		$ids = array_map( 'intval', $ids );
		if ( ! $ids ) {
			return array();
		}
		$rows = Db::from( 'form_locations' )->select( 'form_id', 'post_id', 'url', 'source' )->where_in( 'form_id', $ids )->order_by( 'url', 'ASC' )->results();
		$out  = array();
		foreach ( $rows as $r ) {
			$out[ (int) $r->form_id ][] = array(
				'post_id' => null === $r->post_id ? null : (int) $r->post_id,
				'url'     => $r->url,
				'source'  => $r->source,
			);
		}
		return $out;
	}

	/**
	 * @param object                         $r
	 * @param array<int,array<string,mixed>> $locations
	 * @return array<string,mixed>
	 */
	private function present( $r, array $locations, bool $detail ): array {
		$adapter = Registry::get( (string) $r->builder );
		$item    = array(
			'id'                     => (int) $r->id,
			'external_id'            => (string) $r->external_id,
			'name'                   => (string) $r->name,
			'builder'                => (string) $r->builder,
			'builder_label'          => $adapter ? $adapter->label() : (string) $r->builder,
			'builder_active'         => $adapter ? $adapter->is_available() : false,
			'status'                 => (string) $r->status,
			'locations'              => $locations,
			'monitoring_status'      => (string) $r->monitoring_status,
			'monitor_interval'       => (string) ( $r->monitor_interval ?? 'daily' ),
			'next_test_at'           => 'active' === (string) $r->monitoring_status ? $this->iso( $r->monitor_next_at ?? null ) : null,
			'submission_count'       => (int) $r->submission_count,
			'last_submission_at'     => $this->iso( $r->last_submission_at ),
			'last_successful_test_at' => $this->iso( $r->last_passed_at ?? null ),
			'health'                 => self::health_of( $r->last_run_status ?? null ),
			'last_test_at'           => $this->iso( $r->last_run_at ?? null ),
			'last_test_engine'       => $r->last_run_engine ?? null,
			'recent_changes'         => (int) ( $r->recent_changes ?? 0 ), // Changes in the last 30 days that may affect monitoring.
			'first_seen_at'          => $this->iso( $r->first_seen_at ),
			'last_seen_at'           => $this->iso( $r->last_seen_at ),
		);
		if ( $detail ) {
			$fields         = json_decode( (string) $r->fields_json, true );
			$item['fields'] = is_array( $fields ) ? $fields : array();
		}
		return $item;
	}

	/** Health comes only from the latest finished test run; no run means unknown. */
	public static function health_of( ?string $status ): string {
		return array(
			'passed' => 'healthy',
			'warning' => 'warning',
			'failed' => 'failing',
		)[ (string) $status ] ?? 'unknown';
	}

	private function iso( ?string $mysql_utc ): ?string {
		return $mysql_utc ? gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $mysql_utc . ' UTC' ) ) : null;
	}
}
