<?php
namespace InquiryWarden\Rest;

use InquiryWarden\Database\Db;
use InquiryWarden\Permissions\Caps;
use InquiryWarden\Submissions\Flags;
use InquiryWarden\Submissions\Notes;

defined( 'ABSPATH' ) || exit;

/**
 * Write routes for submissions:
 *  POST   /submissions/{id}/flag     (Feature 10)
 *  POST   /submissions/flag          bulk (Feature 10)
 *  POST   /submissions/{id}/notes    (Feature 11)
 *  PUT    /notes/{id}
 *  DELETE /notes/{id}
 */
final class ManageController extends BaseController {

	public function register_routes(): void {
		$action_arg = array(
			'type' => 'string',
			'enum' => Flags::ACTIONS,
			'required' => true,
		);

		register_rest_route( self::NAMESPACE, '/submissions/(?P<id>\d+)/flag', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'flag_one' ),
			'permission_callback' => array( $this, 'can_manage_submissions' ),
			'args'                => array( 'action' => $action_arg ),
		) );
		register_rest_route( self::NAMESPACE, '/submissions/flag', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'flag_bulk' ),
			'permission_callback' => array( $this, 'can_manage_submissions' ),
			'args'                => array(
				'action' => $action_arg,
				'ids'    => array(
					'type' => 'array',
					'required' => true,
					'minItems' => 1,
					'maxItems' => 100,
					'items' => array(
						'type' => 'integer',
						'minimum' => 1,
					),
				),
			),
		) );
		register_rest_route( self::NAMESPACE, '/submissions/(?P<id>\d+)/duplicate', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'classify_duplicate' ),
			'permission_callback' => array( $this, 'can_manage_submissions' ),
			'args'                => array(
				'class' => array(
					'type' => 'string',
					'enum' => array( 'confirmed', 'not_duplicate' ),
					'required' => true,
				),
			),
		) );
		register_rest_route( self::NAMESPACE, '/submissions/(?P<id>\d+)/notes', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'add_note' ),
			'permission_callback' => array( $this, 'can_add_notes' ),
			'args'                => array(
				'content' => array(
					'type' => 'string',
					'required' => true,
				),
			),
		) );
		register_rest_route( self::NAMESPACE, '/notes/(?P<id>\d+)', array(
			array(
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'edit_note' ),
				'permission_callback' => array( $this, 'can_add_notes' ),
				'args'                => array(
					'content' => array(
						'type' => 'string',
						'required' => true,
					),
				),
			),
			array(
				'methods'             => \WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'delete_note' ),
				'permission_callback' => array( $this, 'can_add_notes' ),
			),
		) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function flag_one( \WP_REST_Request $request ) {
		$limited = $this->rate_limit( 'flag', 120, 60 );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}
		$result = Flags::apply( (int) $request['id'], (string) $request['action'], get_current_user_id() );
		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function flag_bulk( \WP_REST_Request $request ) {
		$limited = $this->rate_limit( 'flag_bulk', 20, 60 );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}
		$done    = array();
		$missing = array();
		foreach ( array_unique( array_map( 'intval', (array) $request['ids'] ) ) as $id ) {
			$r = Flags::apply( $id, (string) $request['action'], get_current_user_id() );
			if ( is_wp_error( $r ) ) {
				$missing[] = $id;
			} else {
				$done[] = $r;
			}
		}
		return rest_ensure_response( array(
			'updated' => $done,
			'missing' => $missing,
		) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function classify_duplicate( \WP_REST_Request $request ) {
		$limited = $this->rate_limit( 'duplicate_class', 120, 60 );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}
		$r = \InquiryWarden\Submissions\Duplicates::classify( (int) $request['id'], (string) $request['class'] );
		return is_wp_error( $r ) ? $r : rest_ensure_response( $r );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function add_note( \WP_REST_Request $request ) {
		$limited = $this->rate_limit( 'note', 60, 60 );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}
		$sid = (int) $request['id'];
		if ( ! Db::var( 'SELECT id FROM {submissions} WHERE id = %d', array( $sid ) ) ) {
			return new \WP_Error( 'inqw_not_found', __( 'Submission not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		$content = Notes::clean( $request['content'] );
		if ( is_wp_error( $content ) ) {
			return $content;
		}
		Db::insert( 'submission_notes', array(
			'submission_id' => $sid,
			'user_id' => get_current_user_id(),
			'content' => $content,
			'created_at' => gmdate( 'Y-m-d H:i:s' ),
		) );
		$row = Db::row( 'SELECT * FROM {submission_notes} WHERE id = %d', array( (int) Db::insert_id() ) );
		$response = rest_ensure_response( Notes::present( $row ) );
		$response->set_status( 201 );
		return $response;
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function edit_note( \WP_REST_Request $request ) {
		$row = Db::row( 'SELECT * FROM {submission_notes} WHERE id = %d', array( (int) $request['id'] ) );
		if ( ! $row ) {
			return new \WP_Error( 'inqw_not_found', __( 'Note not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		if ( ! Notes::can_modify( (int) $row->user_id ) ) {
			return new \WP_Error( 'inqw_forbidden', __( 'You can only edit your own notes.', 'inquiry-warden' ), array( 'status' => 403 ) );
		}
		$content = Notes::clean( $request['content'] );
		if ( is_wp_error( $content ) ) {
			return $content;
		}
		if ( $content !== (string) $row->content ) {
			$history   = (array) json_decode( (string) $row->edit_history_json, true );
			$history[] = array(
				'content' => (string) $row->content,
				'edited_at' => gmdate( 'Y-m-d H:i:s' ),
				'user_id' => get_current_user_id(),
			);
			Db::update( 'submission_notes', array(
				'content' => $content,
				'edit_history_json' => wp_json_encode( $history ),
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			), array( 'id' => (int) $row->id ) );
		}
		$row = Db::row( 'SELECT * FROM {submission_notes} WHERE id = %d', array( (int) $row->id ) );
		return rest_ensure_response( Notes::present( $row ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function delete_note( \WP_REST_Request $request ) {
		$row = Db::row( 'SELECT * FROM {submission_notes} WHERE id = %d', array( (int) $request['id'] ) );
		if ( ! $row ) {
			return new \WP_Error( 'inqw_not_found', __( 'Note not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		if ( ! Notes::can_modify( (int) $row->user_id ) ) {
			return new \WP_Error( 'inqw_forbidden', __( 'You can only delete your own notes.', 'inquiry-warden' ), array( 'status' => 403 ) );
		}
		Db::delete( 'submission_notes', array( 'id' => (int) $row->id ), array( '%d' ) );
		return rest_ensure_response( array(
			'deleted' => true,
			'id' => (int) $row->id,
		) );
	}
}
