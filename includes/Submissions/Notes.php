<?php
namespace InquiryWarden\Submissions;

use InquiryWarden\Database\Db;
use InquiryWarden\Permissions\Caps;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 11: internal notes. Plain text only; never output on the front end.
 */
final class Notes {

	public const MAX_LEN = 5000;

	/** @return array<int,array<string,mixed>> */
	public static function for_submission( int $submission_id ): array {
		$rows = Db::results( 'SELECT * FROM {submission_notes} WHERE submission_id = %d ORDER BY id ASC', array( $submission_id ) );
		return array_map( array( self::class, 'present' ), (array) $rows );
	}

	/**
	 * @param object $r
	 * @return array<string,mixed>
	 */
	public static function present( $r ): array {
		$user    = get_userdata( (int) $r->user_id );
		$history = array();
		$manager = Caps::can( Caps::MANAGE_SUBMISSIONS );
		if ( $manager && $r->edit_history_json ) {
			foreach ( (array) json_decode( (string) $r->edit_history_json, true ) as $h ) {
				$history[] = array(
					'content' => (string) ( $h['content'] ?? '' ),
					'edited_at' => (string) ( $h['edited_at'] ?? '' ),
				);
			}
		}
		return array(
			'id'         => (int) $r->id,
			'author'     => $user ? $user->display_name : __( 'Former user', 'inquiry-warden' ),
			'user_id'    => (int) $r->user_id,
			'content'    => (string) $r->content,
			'created_at' => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $r->created_at . ' UTC' ) ),
			'edited_at'  => $r->updated_at ? gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $r->updated_at . ' UTC' ) ) : null,
			'edits'      => $r->edit_history_json ? count( (array) json_decode( (string) $r->edit_history_json, true ) ) : 0,
			'history'    => $history,
			'can_edit'   => self::can_modify( (int) $r->user_id ),
		);
	}

	public static function can_modify( int $author_id ): bool {
		return get_current_user_id() === $author_id || Caps::can( Caps::MANAGE_SUBMISSIONS );
	}

	/** @return string|\WP_Error cleaned content */
	public static function clean( $content ) {
		$content = trim( sanitize_textarea_field( (string) $content ) );
		if ( '' === $content ) {
			return new \WP_Error( 'inqw_empty_note', __( 'A note cannot be empty.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		if ( mb_strlen( $content ) > self::MAX_LEN ) {
			return new \WP_Error( 'inqw_note_too_long', __( 'The note is too long.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		return $content;
	}
}
