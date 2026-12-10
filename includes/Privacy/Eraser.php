<?php
namespace InquiryWarden\Privacy;

use InquiryWarden\Database\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Permanent deletion of one submission and every dependent row.
 * Used by the WP privacy eraser, retention cleanup (Feature 14) and manual delete.
 */
final class Eraser {

	/** @return bool true if a submission row was removed. */
	public static function delete_submission( int $id ): bool {
		// Attachment files first (path is stored relative to the controlled storage dir, Feature 15).
		$paths = Db::col( 'SELECT stored_path FROM {submission_attachments} WHERE submission_id = %d AND stored_path IS NOT NULL', array( $id ) );
		foreach ( $paths as $p ) {
			$file = \InquiryWarden\Support\Storage::resolve( (string) $p );
			if ( $file && is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}

		foreach ( array( 'submission_attachments', 'submission_notes', 'submission_status_history', 'submission_search' ) as $dep ) {
			Db::delete( $dep, array( 'submission_id' => $id ), array( '%d' ) );
		}
		$removed = (bool) Db::delete( 'submissions', array( 'id' => $id ), array( '%d' ) );

		if ( $removed ) {
			\InquiryWarden\Events\EventBus::emit( 'submission.deleted', array( 'submission_id' => $id ) );
		}
		return $removed;
	}
}
