<?php
namespace InquiryWarden\Queue;

use InquiryWarden\Database\Db;
defined( 'ABSPATH' ) || exit;

/**
 * Local job queue (F8) backed by {prefix}inqw_jobs.
 *
 * - Idempotent: a job with an existing idempotency key is not duplicated.
 * - Atomic claim: concurrent runners cannot process the same job.
 * - Retry with exponential backoff; jobs that exhaust attempts become `failed`.
 * - Handlers are registered per job type and receive the decoded payload.
 *
 * The local queue is driven by WP-Cron for local housekeeping only. Mission-critical
 * monitoring schedules run in the optional cloud service (ADR-003).
 */
final class Queue implements \InquiryWarden\Core\Bootable {

	public const CRON_HOOK     = 'inqw_queue_tick';
	public const CRON_SCHEDULE = 'inqw_every_minute';
	private const LOCK_SECONDS = 300;

	/** @var array<string,callable> */
	private static array $handlers = array();

	public static function init(): void {
		add_filter( 'cron_schedules', array( self::class, 'add_schedule' ) );
		add_action( self::CRON_HOOK, array( self::class, 'run_due' ) );
		// Scheduling reads the schedule label (a translated string), so wait until `init`.
		add_action( 'init', array( self::class, 'ensure_scheduled' ) );
	}

	public static function ensure_scheduled(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 60, self::CRON_SCHEDULE, self::CRON_HOOK );
		}
	}

	/**
	 * @param array<string,array<string,mixed>> $schedules
	 * @return array<string,array<string,mixed>>
	 */
	public static function add_schedule( array $schedules ): array {
		$schedules[ self::CRON_SCHEDULE ] = array(
			'interval' => 60,
			'display'  => __( 'Every minute (Inquiry Warden)', 'inquiry-warden' ),
		);
		return $schedules;
	}

	public static function register_handler( string $job_type, callable $handler ): void {
		self::$handlers[ $job_type ] = $handler;
	}

	/**
	 * Enqueue a job. Returns the job id (existing id if the key already exists), or 0 on failure.
	 *
	 * @param array<string,mixed> $payload
	 */
	public static function enqueue( string $job_type, array $payload, string $idempotency_key, int $delay_seconds = 0, int $max_attempts = 5 ): int {
		$key   = substr( $idempotency_key, 0, 100 );

		$existing = Db::var( 'SELECT id FROM {jobs} WHERE idempotency_key = %s', array( $key ) );
		if ( $existing ) {
			return (int) $existing;
		}

		$now = time();
		$ok  = Db::insert( 'jobs', array(
			'job_type'        => substr( sanitize_key( $job_type ), 0, 60 ),
			'idempotency_key' => $key,
			'payload_json'    => wp_json_encode( $payload ),
			'status'          => 'pending',
			'max_attempts'    => max( 1, $max_attempts ),
			'run_at'          => gmdate( 'Y-m-d H:i:s', $now + max( 0, $delay_seconds ) ),
			'created_at'      => gmdate( 'Y-m-d H:i:s', $now ),
		) );
		if ( ! $ok ) {
			// Lost a race on the unique key: return the winner.
			$existing = Db::var( 'SELECT id FROM {jobs} WHERE idempotency_key = %s', array( $key ) );
			return (int) $existing;
		}
		return (int) Db::insert_id();
	}

	/**
	 * Process due jobs. Returns number processed.
	 */
	public static function run_due( int $limit = 10 ): int {
		$now   = gmdate( 'Y-m-d H:i:s' );

		$ids = Db::col( "SELECT id FROM {jobs} WHERE ( status = 'pending' AND run_at <= %s ) OR ( status = 'running' AND locked_until < %s ) ORDER BY run_at ASC, id ASC LIMIT %d", array( $now, $now, $limit ) );

		$processed = 0;
		foreach ( $ids as $id ) {
			if ( self::process( (int) $id ) ) {
				++$processed;
			}
		}
		return $processed;
	}

	private static function process( int $id ): bool {
		$now   = gmdate( 'Y-m-d H:i:s' );
		$lock  = gmdate( 'Y-m-d H:i:s', time() + self::LOCK_SECONDS );

		// Atomic claim.
		$claimed = Db::run( "UPDATE {jobs} SET status = 'running', locked_until = %s, attempts = attempts + 1 WHERE id = %d AND ( ( status = 'pending' AND run_at <= %s ) OR ( status = 'running' AND locked_until < %s ) )", array( $lock, $id, $now, $now ) );
		if ( 1 !== (int) $claimed ) {
			return false;
		}

		$job = Db::row( 'SELECT * FROM {jobs} WHERE id = %d', array( $id ) );
		if ( ! $job ) {
			return false;
		}

		$handler = self::$handlers[ $job->job_type ] ?? null;
		if ( ! $handler ) {
			self::fail_or_retry( $job, 'No handler registered for job type', true );
			return true;
		}

		try {
			$handler( (array) json_decode( (string) $job->payload_json, true ), $job );
			Db::update( 'jobs', array(
				'status'       => 'done',
				'locked_until' => null,
				'last_error'   => null,
				'finished_at'  => gmdate( 'Y-m-d H:i:s' ),
			), array( 'id' => $id ) );
		} catch ( \Throwable $e ) {
			self::fail_or_retry( $job, $e->getMessage(), false );
		}
		return true;
	}

	/**
	 * Backoff: 30s, 60s, 120s ... capped at 1 hour. Missing handler is retried too
	 * (handler may be registered later by an updated adapter) until attempts run out.
	 */
	private static function fail_or_retry( object $job, string $error, bool $missing_handler ): void {
		$attempts = (int) $job->attempts;
		$dead     = $attempts >= (int) $job->max_attempts;
		$delay    = (int) min( 3600, 30 * ( 2 ** max( 0, $attempts - 1 ) ) );

		Db::update( 'jobs', array(
			'status'       => $dead ? 'failed' : 'pending',
			'run_at'       => gmdate( 'Y-m-d H:i:s', time() + $delay ),
			'locked_until' => null,
			'last_error'   => substr( $error, 0, 1000 ),
			'finished_at'  => $dead ? gmdate( 'Y-m-d H:i:s' ) : null,
		), array( 'id' => (int) $job->id ) );

		\InquiryWarden\Logging\Logger::log(
			$dead ? 'error' : 'warning',
			( $dead ? 'Job failed permanently: ' : 'Job failed, will retry: ' ) . $error,
			array(
				'job_id' => (int) $job->id,
				'job_type' => $job->job_type,
				'attempt' => $attempts,
				'missing_handler' => $missing_handler,
			),
			'integration',
			'queue'
		);
	}

	/** Test helper. */
	public static function reset_handlers(): void {
		self::$handlers = array();
	}
}
