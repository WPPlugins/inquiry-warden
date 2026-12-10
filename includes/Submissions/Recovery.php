<?php
namespace InquiryWarden\Submissions;

use InquiryWarden\Capture\Recorder;
use InquiryWarden\Database\Db;
use InquiryWarden\Logging\Logger;
use InquiryWarden\Privacy\FieldClassifier;
use InquiryWarden\Privacy\Privacy;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 17: recover submissions whose local save failed.
 *
 * Source: queue jobs of type `record_submission` (created when the database
 * write failed during capture). Only data that was actually captured into such a
 * job can be recovered; nothing is invented. Payloads are shown masked.
 */
final class Recovery {

	/** @return array<int,array<string,mixed>> */
	public static function items(): array {
		$rows = Db::results( "SELECT * FROM {jobs} WHERE job_type = %s AND ( status = 'failed' OR ( status = 'pending' AND attempts > 0 ) OR status = 'running' ) ORDER BY id DESC LIMIT 200", array( Recorder::JOB ) );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$payload = (array) json_decode( (string) $r->payload_json, true );
			$sub     = (array) ( $payload['submission'] ?? array() );
			$fields  = array();
			foreach ( (array) ( $sub['fields'] ?? array() ) as $f ) {
				$class    = FieldClassifier::classify( (string) ( $f['key'] ?? '' ), (string) ( $f['label'] ?? '' ), (string) ( $f['type'] ?? '' ) );
				$value    = FieldClassifier::NEVER === $class ? '[not stored]' : Privacy::display_value( $class, $f['value'] ?? '' );
				$fields[] = array(
					'label' => (string) ( $f['label'] ?? $f['key'] ?? '' ),
					'value' => is_array( $value ) ? implode( '; ', array_map( 'strval', $value ) ) : (string) $value,
				);
			}
			$out[] = array(
				'id'           => (int) $r->id,
				'source'       => 'capture_queue',
				'status'       => 'failed' === $r->status ? 'failed' : 'retrying',
				'attempts'     => (int) $r->attempts,
				'last_error'   => mb_substr( (string) $r->last_error, 0, 300 ),
				'created_at'   => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $r->created_at . ' UTC' ) ),
				'builder'      => (string) ( $sub['builder'] ?? '' ),
				'form'         => (string) ( $sub['external_form_id'] ?? '' ),
				'submitted_at' => isset( $sub['submitted_at'] ) ? gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $sub['submitted_at'] . ' UTC' ) ) : null,
				'fields'       => $fields,
			);
		}
		return $out;
	}

	/**
	 * Try to store the captured data now.
	 *
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function retry( int $job_id ) {
		$job = Db::row( 'SELECT * FROM {jobs} WHERE id = %d AND job_type = %s', array( $job_id, Recorder::JOB ) );
		if ( ! $job || 'done' === $job->status ) {
			return new \WP_Error( 'inqw_not_found', __( 'Nothing to recover here.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		$sub = (array) ( ( (array) json_decode( (string) $job->payload_json, true ) )['submission'] ?? array() );
		if ( ! $sub ) {
			return new \WP_Error( 'inqw_no_data', __( 'No submission data was captured for this entry, so it cannot be recovered.', 'inquiry-warden' ), array( 'status' => 422 ) );
		}
		try {
			$id = Recorder::record( $sub );
		} catch ( \Throwable $e ) {
			Db::update( 'jobs', array(
				'status' => 'failed',
				'last_error' => mb_substr( $e->getMessage(), 0, 1000 ),
			), array( 'id' => $job_id ) );
			return new \WP_Error( 'inqw_recovery_failed', __( 'The submission still could not be stored.', 'inquiry-warden' ), array( 'status' => 500 ) );
		}
		if ( ! $id ) {
			return new \WP_Error( 'inqw_recovery_invalid', __( 'The captured data is not valid and cannot be stored.', 'inquiry-warden' ), array( 'status' => 422 ) );
		}
		Db::update( 'jobs', array(
			'status' => 'done',
			'locked_until' => null,
			'last_error' => null,
			'finished_at' => gmdate( 'Y-m-d H:i:s' ),
		), array( 'id' => $job_id ) );
		Logger::info( 'Submission recovered from the capture queue', array(
			'job_id' => $job_id,
			'submission_id' => $id,
			'already_stored' => Recorder::$last_was_duplicate,
			'user_id' => get_current_user_id(),
		), 'integration', 'recovery' );
		return array(
			'recovered' => true,
			'submission_id' => (int) $id,
			'already_stored' => Recorder::$last_was_duplicate,
		);
	}

	/** Permanently discard a failed entry (the captured payload is deleted). */
	public static function dismiss( int $job_id ): bool {
		$deleted = Db::delete( 'jobs', array(
			'id' => $job_id,
			'job_type' => Recorder::JOB,
		), array( '%d', '%s' ) );
		if ( $deleted ) {
			Logger::info( 'Recovery entry discarded', array(
				'job_id' => $job_id,
				'user_id' => get_current_user_id(),
			), 'integration', 'recovery' );
		}
		return (bool) $deleted;
	}
}
