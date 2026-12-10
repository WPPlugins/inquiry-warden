<?php
namespace InquiryWarden\Capture;

use InquiryWarden\Adapters\SubmissionValidator;
use InquiryWarden\Events\EventBus;
use InquiryWarden\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Entry point for every adapter's normalized submission.
 * Validates, logs a non-sensitive trace and emits `submission.received`.
 * The local recorder (Feature 6) subscribes to that event to persist it.
 *
 * Must never throw: capture failures must not break the visitor's form.
 */
final class Pipeline {

	/**
	 * @param array<string,mixed> $submission
	 */
	public static function handle( array $submission ): void {
		try {
			$valid = SubmissionValidator::validate( $submission );
			if ( is_wp_error( $valid ) ) {
				Logger::warning( 'Rejected malformed submission: ' . $valid->get_error_message(), array( 'builder' => $submission['builder'] ?? '' ), 'integration', 'capture' );
				return;
			}
			Logger::info(
				'Submission received',
				array(
					'builder'    => $submission['builder'],
					'form'       => (string) $submission['external_form_id'],
					'field_keys' => array_map( static fn( $f ) => (string) $f['key'], $submission['fields'] ),
					'source_url' => $submission['source_url'] ?? null,
				),
				'integration',
				'capture'
			);
			EventBus::emit( 'submission.received', array( 'submission' => $submission ) );
		} catch ( \Throwable $e ) {
			Logger::error( 'Capture pipeline error: ' . $e->getMessage(), array(), 'integration', 'capture' );
		}
	}
}
