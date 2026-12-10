<?php
namespace InquiryWarden\Rest;

use InquiryWarden\Adapters\Registry;
use InquiryWarden\Database\Db;
use InquiryWarden\Permissions\Caps;
use InquiryWarden\Privacy\FieldClassifier;
use InquiryWarden\Privacy\Privacy;

defined( 'ABSPATH' ) || exit;

/**
 * GET /submissions        inbox list (Features 7, 8)
 * GET /submissions/{id}   details (Feature 9)
 *
 * Private values are masked unless the user has inqw_view_private_fields.
 * To stop masked users from unmasking values through search, search and
 * custom-field filters for them only match non-private data (form name,
 * source URL) and the response says so in X-Inqw-Search-Scope.
 */
final class SubmissionsController extends BaseController {

	private const ORDERBY = array(
		'submitted_at' => 's.submitted_at',
		'form'         => 'f.name',
		'builder'      => 's.builder',
	);

	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/submissions',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_items' ),
				'permission_callback' => array( $this, 'can_view_submissions' ),
				'args'                => array(
					'page'        => array(
						'type' => 'integer',
						'default' => 1,
						'minimum' => 1,
					),
					'per_page'    => array(
						'type' => 'integer',
						'default' => 20,
						'minimum' => 1,
						'maximum' => 100,
					),
					'tab'         => array(
						'type' => 'string',
						'enum' => array( 'inbox', 'starred', 'archived', 'all' ),
						'default' => 'inbox',
					),
					'search'      => array(
						'type' => 'string',
						'maxLength' => 200,
					),
					'form_id'     => array(
						'type' => 'integer',
						'minimum' => 1,
					),
					'builder'     => array(
						'type' => 'string',
						'pattern' => '^[a-z0-9_]{0,40}$',
					),
					'status'      => array(
						'type' => 'string',
						'enum' => array( '', 'unread', 'read' ),
					),
					'duplicate'   => array(
						'type' => 'string',
						'enum' => array( '', 'suspected', 'confirmed', 'not_duplicate' ),
					),
					'date_from'   => array(
						'type' => 'string',
						'pattern' => '^(\d{4}-\d{2}-\d{2})?$',
					),
					'date_to'     => array(
						'type' => 'string',
						'pattern' => '^(\d{4}-\d{2}-\d{2})?$',
					),
					'field_key'   => array(
						'type' => 'string',
						'pattern' => '^[A-Za-z0-9_-]{0,64}$',
					),
					'field_value' => array(
						'type' => 'string',
						'maxLength' => 200,
					),
					'orderby'     => array(
						'type' => 'string',
						'enum' => array_keys( self::ORDERBY ),
						'default' => 'submitted_at',
					),
					'order'       => array(
						'type' => 'string',
						'enum' => array( 'asc', 'desc' ),
						'default' => 'desc',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/submissions/(?P<id>\d+)',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_item' ),
				'permission_callback' => array( $this, 'can_view_submissions' ),
			)
		);
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function list_items( \WP_REST_Request $request ) {
		$private = Caps::can( Caps::VIEW_PRIVATE_FIELDS );
		$scope   = \InquiryWarden\Submissions\Query::scope(
			array(
				'tab'         => $request['tab'],
				'form_id'     => $request['form_id'],
				'builder'     => $request['builder'],
				'status'      => $request['status'],
				'duplicate'   => $request['duplicate'],
				'date_from'   => $request['date_from'],
				'date_to'     => $request['date_to'],
				'search'      => $request['search'],
				'field_key'   => $request['field_key'],
				'field_value' => $request['field_value'],
			),
			$private
		);
		$term = trim( (string) $request['search'] );

		$orderby = self::ORDERBY[ $request['orderby'] ] ?? 's.submitted_at';
		$order   = 'asc' === $request['order'] ? 'ASC' : 'DESC';
		$per     = min( 100, max( 1, (int) $request['per_page'] ) );
		$page    = max( 1, (int) $request['page'] );

		$total = $scope->count();
		$rows  = $scope
			->select( 's.id', 's.form_id', 's.builder', 's.fields_json', 's.status', 's.is_starred', 's.is_archived', 's.is_synthetic', 's.duplicate_of', 's.duplicate_class', 's.source_url', 's.submitted_at', 'f.name AS form_name', 'x.name AS x_name', 'x.email AS x_email', 'x.phone AS x_phone' )
			->order_by( $orderby, $order )
			->order_by( 's.id', 'DESC' )
			->limit( $per )
			->offset( ( $page - 1 ) * $per )
			->results();

		if ( '' !== Db::last_error() ) {
			\InquiryWarden\Logging\Logger::error( 'Submissions list query failed', array( 'db_error' => Db::last_error() ), 'integration', 'submissions_api' );
			return new \WP_Error( 'inqw_db_error', __( 'The submissions could not be loaded.', 'inquiry-warden' ), array( 'status' => 500 ) );
		}

		$items    = array_map( fn( $r ) => $this->present_row( $r ), $rows );
		$response = rest_ensure_response( $items );
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) max( 1, (int) ceil( $total / $per ) ) );
		$limited = ! $private && ( '' !== $term || '' !== (string) $request['field_key'] );
		$response->header( 'X-Inqw-Search-Scope', $limited ? 'limited' : 'full' );
		return $response;
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function get_item( \WP_REST_Request $request ) {
		$row = Db::row( 'SELECT s.*, f.name AS form_name, f.external_id AS form_external_id FROM {submissions} s LEFT JOIN {forms} f ON f.id = s.form_id WHERE s.id = %d', array(
			(int) $request['id'],
		) );
		if ( ! $row ) {
			return new \WP_Error( 'inqw_not_found', __( 'Submission not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}

		$private = Caps::can( Caps::VIEW_PRIVATE_FIELDS );
		$fields  = array();
		foreach ( (array) json_decode( (string) $row->fields_json, true ) as $fld ) {
			$class    = (string) ( $fld['class'] ?? FieldClassifier::classify( (string) ( $fld['key'] ?? '' ), (string) ( $fld['label'] ?? '' ), (string) ( $fld['type'] ?? '' ) ) );
			$fields[] = array(
				'key'        => (string) ( $fld['key'] ?? '' ),
				'label'      => (string) ( $fld['label'] ?? $fld['key'] ?? '' ),
				'type'       => (string) ( $fld['type'] ?? '' ),
				'class'      => $class,
				'not_stored' => ! empty( $fld['not_stored'] ),
				'value'      => Privacy::display_value( $class, $fld['value'] ?? '' ),
			);
		}

		$meta = (array) json_decode( (string) $row->meta_json, true );
		if ( ! $private ) {
			unset( $meta['ip'], $meta['user_agent'] );
		}

		$atts = array();
		foreach ( (array) Db::results( 'SELECT id, original_name, mime_type, size_bytes, status FROM {submission_attachments} WHERE submission_id = %d', array( (int) $row->id ) ) as $a ) {
			$atts[] = array(
				'id'           => (int) $a->id,
				'name'         => $a->original_name,
				'mime_type'    => $a->mime_type,
				'size_bytes'   => (int) $a->size_bytes,
				'status'       => $a->status,
				'download_url' => 'stored' === $a->status ? \InquiryWarden\Submissions\Download::url( (int) $a->id ) : '',
			);
		}

		$history = array();
		foreach ( (array) Db::results( 'SELECT from_status, to_status, user_id, created_at FROM {submission_status_history} WHERE submission_id = %d ORDER BY id ASC', array( (int) $row->id ) ) as $h ) {
			$history[] = array(
				'from' => $h->from_status,
				'to' => $h->to_status,
				'user_id' => $h->user_id ? (int) $h->user_id : null,
				'at' => $this->iso( $h->created_at ),
			);
		}

		$logs = array();
		$id   = (int) $row->id;
		foreach ( (array) Db::results( 'SELECT level, source, message, created_at FROM {logs} WHERE context_json LIKE %s OR context_json LIKE %s ORDER BY id ASC LIMIT 50', array( '%' . Db::like( '"submission_id":' . $id . '}' ) . '%', '%' . Db::like( '"submission_id":' . $id . ',' ) . '%' ) ) as $l ) {
			$logs[] = array(
				'level' => $l->level,
				'source' => $l->source,
				'message' => $l->message,
				'at' => $this->iso( $l->created_at ),
			);
		}

		return rest_ensure_response(
			array(
				'id'                => $id,
				'form'              => array(
					'id' => (int) $row->form_id,
					'name' => (string) $row->form_name,
					'external_id' => (string) $row->form_external_id,
				),
				'builder'           => (string) $row->builder,
				'builder_label'     => Registry::get( (string) $row->builder ) ? Registry::get( (string) $row->builder )->label() : (string) $row->builder,
				'fields'            => $fields,
				'meta'              => (object) $meta,
				'source_url'        => $row->source_url,
				'status'            => (string) $row->status,
				'is_starred'        => (bool) $row->is_starred,
				'is_archived'       => (bool) $row->is_archived,
				'is_synthetic'      => (bool) $row->is_synthetic,
				'duplicate_of'      => $row->duplicate_of ? (int) $row->duplicate_of : null,
				'duplicate_class'   => $row->duplicate_class ?: null,
				'processing_status' => (string) $row->processing_status,
				'sync_status'       => (string) $row->sync_status,
				'submitted_at'      => $this->iso( $row->submitted_at ),
				'captured_at'       => $this->iso( $row->captured_at ),
				'attachments'       => $atts,
				'notes'             => \InquiryWarden\Submissions\Notes::for_submission( $id ),
				'can_manage'        => Caps::can( Caps::MANAGE_SUBMISSIONS ),
				'can_note'          => Caps::can( Caps::ADD_NOTES ),
				'status_history'    => $history,
				'logs'              => $logs,
				'private_visible'   => $private,
			)
		);
	}

	/**
	 * @param object $r
	 * @return array<string,mixed>
	 */
	private function present_row( $r ): array {
		$preview = '';
		foreach ( (array) json_decode( (string) $r->fields_json, true ) as $fld ) {
			$class = (string) ( $fld['class'] ?? FieldClassifier::NORMAL );
			if ( FieldClassifier::NORMAL === $class && is_string( $fld['value'] ?? null ) && '' !== trim( $fld['value'] ) && empty( $fld['not_stored'] ) ) {
				$preview = mb_substr( trim( $fld['value'] ), 0, 120 );
				break;
			}
		}
		$mask = static fn( $v ) => null === $v || '' === $v ? null : Privacy::display_value( FieldClassifier::PRIVATE, (string) $v );
		return array(
			'id'            => (int) $r->id,
			'form_id'       => (int) $r->form_id,
			'form_name'     => (string) $r->form_name,
			'builder'       => (string) $r->builder,
			'builder_label' => Registry::get( (string) $r->builder ) ? Registry::get( (string) $r->builder )->label() : (string) $r->builder,
			'name'          => $mask( $r->x_name ),
			'email'         => $mask( $r->x_email ),
			'phone'         => $mask( $r->x_phone ),
			'preview'       => $preview,
			'status'        => (string) $r->status,
			'is_starred'    => (bool) $r->is_starred,
			'is_archived'   => (bool) $r->is_archived,
			'is_synthetic'  => (bool) $r->is_synthetic,
			'duplicate_of'  => $r->duplicate_of ? (int) $r->duplicate_of : null,
			'duplicate_class' => $r->duplicate_class ?: null,
			'source_url'    => $r->source_url,
			'submitted_at'  => $this->iso( $r->submitted_at ),
		);
	}

	private function iso( ?string $mysql_utc ): ?string {
		return $mysql_utc ? gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $mysql_utc . ' UTC' ) ) : null;
	}
}
