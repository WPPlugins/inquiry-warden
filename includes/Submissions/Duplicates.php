<?php
namespace InquiryWarden\Submissions;

use InquiryWarden\Database\Db;
use InquiryWarden\Events\EventBus;
use InquiryWarden\Privacy\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 16: flags likely duplicate submissions and lets people classify them.
 *
 * Detection (heuristic, runs right after capture): an earlier non-test
 * submission of the same form within the configured window (default 10 minutes)
 * with the same email address, or with identical field values, makes the new one
 * a *suspected* duplicate of the original. Nothing is ever deleted automatically.
 */
final class Duplicates implements \InquiryWarden\Core\Bootable {

	public const CLASSES = array( 'suspected', 'confirmed', 'not_duplicate' );

	public static function init(): void {
		EventBus::listen( 'submission.captured', array( self::class, 'on_captured' ) );
	}

	/** @param array<string,mixed> $payload */
	public static function on_captured( array $payload ): void {
		self::check( (int) $payload['submission_id'] );
	}

	/**
	 * @return int|null id of the original submission when flagged.
	 */
	public static function check( int $id ): ?int {
		$row = Db::row( 'SELECT id, form_id, fields_json, submitted_at, is_synthetic, duplicate_class FROM {submissions} WHERE id = %d', array( $id ) );
		if ( ! $row || $row->is_synthetic || null !== $row->duplicate_class ) {
			return null; // Never overwrite an existing flag or a person's classification.
		}
		$window = max( 1, min( 1440, (int) Settings::get()['duplicate_window_minutes'] ) );
		$from   = gmdate( 'Y-m-d H:i:s', (int) strtotime( $row->submitted_at . ' UTC' ) - $window * MINUTE_IN_SECONDS );
		$email  = (string) Db::var( 'SELECT email FROM {submission_search} WHERE submission_id = %d', array( $id ) );

		$candidates = Db::results( 'SELECT s.id, s.fields_json, s.duplicate_of, x.email FROM {submissions} s LEFT JOIN {submission_search} x ON x.submission_id = s.id WHERE s.form_id = %d AND s.id < %d AND s.is_synthetic = 0 AND s.submitted_at >= %s AND s.submitted_at <= %s ORDER BY s.id DESC LIMIT 25', array(
			(int) $row->form_id,
			$id,
			$from,
			$row->submitted_at,
		) );
		$mine        = self::values( (string) $row->fields_json );
		$has_content = (bool) array_filter( $mine, static fn( $v ) => '' !== $v ); // Empty submissions are never duplicates of each other.
		foreach ( (array) $candidates as $c ) {
			$same_email  = '' !== $email && '' !== (string) $c->email && strtolower( $email ) === strtolower( (string) $c->email );
			$same_values = $has_content && self::values( (string) $c->fields_json ) === $mine;
			if ( ! $same_email && ! $same_values ) {
				continue;
			}
			$original = $c->duplicate_of ? (int) $c->duplicate_of : (int) $c->id;
			Db::update( 'submissions', array(
				'duplicate_of' => $original,
				'duplicate_class' => 'suspected',
			), array( 'id' => $id ) );
			EventBus::emit( 'submission.duplicate_suspected', array(
				'submission_id' => $id,
				'original_id' => $original,
			) );
			return $original;
		}
		return null;
	}

	/**
	 * Canonical map of stored field values (never-stored fields ignored).
	 *
	 * @return array<string,string>
	 */
	private static function values( string $json ): array {
		$out = array();
		foreach ( (array) json_decode( $json, true ) as $f ) {
			if ( ! empty( $f['not_stored'] ) || ! isset( $f['key'] ) ) {
				continue;
			}
			$out[ (string) $f['key'] ] = is_array( $f['value'] ?? '' ) ? implode( '; ', array_map( 'strval', $f['value'] ) ) : trim( (string) ( $f['value'] ?? '' ) );
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Classify a submission. `suspected` can only be set by the detector; people choose confirmed / not_duplicate.
	 *
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function classify( int $id, string $class ) {
		if ( ! in_array( $class, array( 'confirmed', 'not_duplicate' ), true ) ) {
			return new \WP_Error( 'inqw_bad_class', __( 'Unknown classification.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		$row = Db::row( 'SELECT id, duplicate_of, duplicate_class FROM {submissions} WHERE id = %d', array( $id ) );
		if ( ! $row ) {
			return new \WP_Error( 'inqw_not_found', __( 'Submission not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		if ( ! $row->duplicate_of ) {
			return new \WP_Error( 'inqw_not_flagged', __( 'This submission is not flagged as a possible duplicate.', 'inquiry-warden' ), array( 'status' => 409 ) );
		}
		Db::update( 'submissions', array( 'duplicate_class' => $class ), array( 'id' => $id ) );
		Db::insert( 'submission_status_history', array(
			'submission_id' => $id,
			'user_id' => get_current_user_id() ?: null,
			'from_status' => null,
			'to_status' => 'duplicate:' . $class,
			'created_at' => gmdate( 'Y-m-d H:i:s' ),
		) );
		return array(
			'id' => $id,
			'duplicate_of' => (int) $row->duplicate_of,
			'duplicate_class' => $class,
		);
	}
}
