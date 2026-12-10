<?php
namespace InquiryWarden\Submissions;

use InquiryWarden\Database\Db;
use InquiryWarden\Events\EventBus;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 10: read/unread, star/unstar, archive/restore. Every real change is
 * written to the status history; setting a flag that is already set is a no-op.
 */
final class Flags {

	public const ACTIONS = array( 'read', 'unread', 'star', 'unstar', 'archive', 'restore' );

	/**
	 * @return array<string,mixed>|\WP_Error new state: status, is_starred, is_archived, changed.
	 */
	public static function apply( int $id, string $action, int $user_id ) {
		if ( ! in_array( $action, self::ACTIONS, true ) ) {
			return new \WP_Error( 'inqw_bad_action', __( 'Unknown action.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		$row = Db::row( 'SELECT id, status, is_starred, is_archived FROM {submissions} WHERE id = %d', array( $id ) );
		if ( ! $row ) {
			return new \WP_Error( 'inqw_not_found', __( 'Submission not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}

		$map = array(
			'read'    => array( 'status', 'read', 'unread', 'read' ),
			'unread'  => array( 'status', 'unread', 'read', 'unread' ),
			'star'    => array( 'is_starred', 1, 0, 'starred' ),
			'unstar'  => array( 'is_starred', 0, 1, 'unstarred' ),
			'archive' => array( 'is_archived', 1, 0, 'archived' ),
			'restore' => array( 'is_archived', 0, 1, 'restored' ),
		);
		list( $col, $target, , $label ) = $map[ $action ];

		$current = 'status' === $col ? (string) $row->status : (int) $row->$col;
		$changed = $current !== $target;
		if ( $changed ) {
			$ok = Db::update( 'submissions', array( $col => $target ), array( 'id' => $id ) );
			if ( false === $ok ) {
				return new \WP_Error( 'inqw_db_error', __( 'The change could not be saved.', 'inquiry-warden' ), array( 'status' => 500 ) );
			}
			Db::insert( 'submission_status_history', array(
				'submission_id' => $id,
				'user_id'       => $user_id ? $user_id : null,
				'from_status'   => 'status' === $col ? (string) $row->status : null,
				'to_status'     => $label,
				'created_at'    => gmdate( 'Y-m-d H:i:s' ),
			) );
			EventBus::emit( 'submission.flag_changed', array(
				'submission_id' => $id,
				'action' => $action,
				'user_id' => $user_id,
			) );
		}
		$fresh = Db::row( 'SELECT status, is_starred, is_archived FROM {submissions} WHERE id = %d', array( $id ) );
		return array(
			'id'          => $id,
			'status'      => (string) $fresh->status,
			'is_starred'  => (bool) $fresh->is_starred,
			'is_archived' => (bool) $fresh->is_archived,
			'changed'     => $changed,
		);
	}
}
