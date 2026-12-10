<?php
namespace InquiryWarden\Capture;

use InquiryWarden\Database\Db;
use InquiryWarden\Events\EventBus;
use InquiryWarden\Logging\Logger;
use InquiryWarden\Privacy\FieldClassifier;
use InquiryWarden\Privacy\Privacy;
use InquiryWarden\Queue\Queue;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 6: persists captured submissions locally (never touches the network).
 * Idempotent: the same event (same event_hash) is stored once.
 */
final class Recorder implements \InquiryWarden\Core\Bootable {

	public const JOB            = 'record_submission';

	/** True when the last record() call found an existing event instead of inserting. */
	public static bool $last_was_duplicate = false;
	private const MAX_VALUE_LEN = 65535;
	private const MAX_JSON_LEN  = 1048576;

	public static function init(): void {
		EventBus::listen( 'submission.received', array( self::class, 'on_received' ) );
		Queue::register_handler(
			self::JOB,
			static function ( array $payload ): void {
				// Re-throws on failure so the queue retries with backoff.
				self::record( (array) ( $payload['submission'] ?? array() ), true );
			}
		);
	}

	/**
	 * @param array<string,mixed> $payload
	 */
	public static function on_received( array $payload ): void {
		$submission = (array) ( $payload['submission'] ?? array() );
		try {
			self::record( $submission, true );
		} catch ( \Throwable $e ) {
			Logger::error( 'Submission could not be stored, queued for retry: ' . $e->getMessage(), array( 'builder' => $submission['builder'] ?? '' ), 'integration', 'recorder' );
			Queue::enqueue( self::JOB, array( 'submission' => $submission ), 'rec_' . self::event_hash( $submission ), 30, 8 );
		}
	}

	/**
	 * @param array<string,mixed> $s normalized submission.
	 * @return int submission id (existing id if duplicate), 0 never.
	 * @throws \RuntimeException When the database write fails.
	 */
	public static function record( array $s, bool $throw = false ): int {
		self::$last_was_duplicate = false;
		$valid = \InquiryWarden\Adapters\SubmissionValidator::validate( $s );
		if ( is_wp_error( $valid ) ) {
			Logger::warning( 'Recorder rejected malformed submission: ' . $valid->get_error_message(), array(), 'integration', 'recorder' );
			return 0;
		}

		$hash = self::event_hash( $s );
		$dup  = Db::var( 'SELECT id FROM {submissions} WHERE event_hash = %s', array( $hash ) );
		if ( $dup ) {
			self::$last_was_duplicate = true;
			Logger::log( 'debug', 'Duplicate submission event ignored', array( 'submission_id' => (int) $dup ), 'integration', 'recorder' );
			return (int) $dup;
		}

		$form_id = self::form_id_for( (string) $s['builder'], (string) $s['external_form_id'], (string) ( $s['_form_name'] ?? '' ), 'imported' === ( $s['processing_status'] ?? '' ) );

		$fields    = FieldClassifier::sanitize_fields( (array) $s['fields'] );
		$truncated = false;
		foreach ( $fields as $i => $f ) {
			if ( is_string( $f['value'] ) && strlen( $f['value'] ) > self::MAX_VALUE_LEN ) {
				$fields[ $i ]['value'] = substr( $f['value'], 0, self::MAX_VALUE_LEN );
				$truncated             = true;
			}
		}
		$fields_json = (string) wp_json_encode( $fields );
		if ( strlen( $fields_json ) > self::MAX_JSON_LEN ) {
			$truncated   = true;
			$fields_json = (string) wp_json_encode( array_map( static fn( $f ) => array_merge( $f, array( 'value' => is_string( $f['value'] ) ? substr( $f['value'], 0, 2000 ) : '[too large]' ) ), $fields ) );
		}

		$meta = Privacy::filter_meta( (array) ( $s['meta'] ?? array() ) );
		if ( $truncated ) {
			$meta['truncated'] = true;
		}

		$ok = Db::insert( 'submissions', array(
			'form_id'                => $form_id,
			'builder'                => substr( (string) $s['builder'], 0, 40 ),
			'external_submission_id' => isset( $s['external_submission_id'] ) && '' !== (string) $s['external_submission_id'] ? substr( (string) $s['external_submission_id'], 0, 100 ) : null,
			'event_hash'             => $hash,
			'fields_json'            => $fields_json,
			'meta_json'              => $meta ? wp_json_encode( $meta ) : null,
			'source_url'             => isset( $s['source_url'] ) ? substr( esc_url_raw( (string) $s['source_url'] ), 0, 2083 ) : null,
			'status'                 => 'unread',
			'is_synthetic'           => ! empty( $s['is_synthetic'] ) ? 1 : 0,
			'processing_status'      => in_array( (string) ( $s['processing_status'] ?? '' ), array( 'captured', 'imported' ), true ) ? (string) $s['processing_status'] : 'captured',
			'sync_status'            => 'local_only',
			'submitted_at'           => (string) ( $s['submitted_at'] ?? gmdate( 'Y-m-d H:i:s' ) ),
			'captured_at'            => gmdate( 'Y-m-d H:i:s' ),
		) );
		if ( ! $ok ) {
			// Lost a race on the unique hash? Then it already exists.
			$dup = Db::var( 'SELECT id FROM {submissions} WHERE event_hash = %s', array( $hash ) );
			if ( $dup ) {
				return (int) $dup;
			}
			throw new \RuntimeException( 'Database insert failed: ' . esc_html( Db::last_error() ) );
		}
		$id = (int) Db::insert_id();

		SearchIndex::index( $id, $fields );

		foreach ( (array) ( $s['attachments'] ?? array() ) as $a ) {
			\InquiryWarden\Support\Attachments::record( $id, (array) $a );
		}

		Logger::log( 'info', 'Submission stored', array( 'submission_id' => $id ), 'integration', 'recorder', $form_id );
		if ( 'imported' !== ( $s['processing_status'] ?? '' ) ) {
			EventBus::emit( 'submission.captured', array(
				'submission_id' => $id,
				'form_id' => $form_id,
				'builder' => $s['builder'],
			) );
		}
		unset( $throw );
		return $id;
	}

	/**
	 * Canonical hash used for idempotency (retries and duplicate hook firing).
	 *
	 * @param array<string,mixed> $s
	 */
	public static function event_hash( array $s ): string {
		$values = array();
		foreach ( (array) ( $s['fields'] ?? array() ) as $f ) {
			$values[ (string) ( $f['key'] ?? '' ) ] = $f['value'] ?? '';
		}
		ksort( $values );
		return hash(
			'sha256',
			implode(
				'|',
				array(
					(string) ( $s['builder'] ?? '' ),
					(string) ( $s['external_form_id'] ?? '' ),
					(string) ( $s['external_submission_id'] ?? '' ),
					(string) ( $s['submitted_at'] ?? '' ),
					(string) wp_json_encode( $values ),
				)
			)
		);
	}

	/** Find the form row; discover once if unknown; fall back to a placeholder row. */
	private static function form_id_for( string $builder, string $external_id, string $name = '', bool $imported = false ): int {
		$id = Db::var( 'SELECT id FROM {forms} WHERE builder = %s AND external_id = %s', array( $builder, $external_id ) );
		if ( ! $id ) {
			\InquiryWarden\Discovery\Discovery::run();
			$id = Db::var( 'SELECT id FROM {forms} WHERE builder = %s AND external_id = %s', array( $builder, $external_id ) );
		}
		if ( $id ) {
			return (int) $id;
		}
		$now = gmdate( 'Y-m-d H:i:s' );
		Db::insert( 'forms', array(
			'builder'       => substr( $builder, 0, 40 ),
			'external_id'   => substr( $external_id, 0, 100 ),
			'name'          => '' !== $name ? substr( $name, 0, 255 ) : '(unknown form ' . $external_id . ')',
			// A form that only exists in an import is history, not a form on this site: keep it out of the active
			// forms list (and out of monitoring) but keep its name for the imported submissions.
			'status'        => $imported ? 'deleted' : 'active',
			'first_seen_at' => $now,
			'last_seen_at'  => $now,
		) );
		Logger::warning( 'Submission for a form not found by discovery; placeholder form created', array(
			'builder' => $builder,
			'form' => $external_id,
		), 'integration', 'recorder' );
		return (int) Db::insert_id();
	}
}
