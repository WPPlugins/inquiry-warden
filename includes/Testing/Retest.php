<?php
namespace InquiryWarden\Testing;

use InquiryWarden\Database\Db;
use InquiryWarden\Events\EventBus;
use InquiryWarden\Logging\Logger;
use InquiryWarden\Queue\Queue;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 28: retest a failed scheduled / post-update run after a short delay and
 * mark the failure temporary or confirmed.
 */
final class Retest implements \InquiryWarden\Core\Bootable {

	public const JOB          = 'retest_form';
	public const OPT_ENABLED  = 'inqw_retest_enabled';
	public const OPT_DELAY    = 'inqw_retest_delay';
	public const OPT_MAX      = 'inqw_retest_max';
	public const TRIGGER_RUNS = array( 'scheduled', 'post_update' );

	public static function init(): void {
		Queue::register_handler( self::JOB, array( self::class, 'handle' ) );
	}

	public static function enabled(): bool {
		return (bool) apply_filters( 'inqw_retest_enabled', (bool) get_option( self::OPT_ENABLED, 1 ) );
	}

	public static function delay_minutes(): int {
		return max( 1, min( 60, (int) get_option( self::OPT_DELAY, 5 ) ) );
	}

	public static function max_retests(): int {
		return max( 1, min( 3, (int) get_option( self::OPT_MAX, 2 ) ) );
	}

	/** Called by the runner after every finished basic run. */
	public static function after_run( int $run_id, int $form_id, string $run_type, string $status ): void {
		try {
			if ( 'failed' !== $status || ! in_array( $run_type, self::TRIGGER_RUNS, true ) || ! self::enabled() ) {
				return;
			}
			self::mark( $run_id, 'pending' );
			self::queue( $run_id, $form_id, 1 );
		} catch ( \Throwable $e ) {
			Logger::error( 'Retest scheduling failed: ' . $e->getMessage(), array( 'run_id' => $run_id ), 'integration', 'retest', $form_id );
		}
	}

	private static function queue( int $parent, int $form_id, int $attempt ): int {
		return Queue::enqueue( self::JOB, array(
			'form_id' => $form_id,
			'parent' => $parent,
			'attempt' => $attempt,
		), 'retest_' . $parent . '_' . $attempt, self::delay_minutes() * 60, 3 );
	}

	/** Store the parent's confirmation state inside its trigger data. */
	public static function mark( int $run_id, string $state ): void {
		$raw = (string) Db::var( 'SELECT trigger_json FROM {test_runs} WHERE id = %d', array( $run_id ) );
		$trg = $raw ? (array) json_decode( $raw, true ) : array();
		$trg['confirmation'] = $state;
		Db::update( 'test_runs', array( 'trigger_json' => wp_json_encode( $trg ) ), array( 'id' => $run_id ) );
	}

	/** @param array<string,mixed> $p */
	public static function handle( array $p ): void {
		$form_id = (int) ( $p['form_id'] ?? 0 );
		$parent  = (int) ( $p['parent'] ?? 0 );
		$attempt = max( 1, (int) ( $p['attempt'] ?? 1 ) );
		$max     = self::max_retests();
		$f       = Db::row( 'SELECT status FROM {forms} WHERE id = %d', array( $form_id ) );
		if ( ! $f || 'active' !== $f->status ) {
			self::mark( $parent, 'cancelled' );
			return;
		}
		$run = Runner::run_basic( $form_id, 'retest', null, $parent, array(
			'kind' => 'retest',
			'attempt' => $attempt,
			'max' => $max,
			'label' => sprintf( /* translators: 1: attempt, 2: maximum */ __( 'Retest %1$d of %2$d', 'inquiry-warden' ), $attempt, $max ),
		) );
		if ( is_wp_error( $run ) ) {
			self::mark( $parent, 'cancelled' );
			Logger::warning( 'Retest could not run: ' . $run->get_error_message(), array( 'form_id' => $form_id ), 'integration', 'retest', $form_id );
			return;
		}
		$payload = array(
			'run_id' => $run['id'],
			'parent_run_id' => $parent,
			'form_id' => $form_id,
			'attempts' => $attempt,
		);
		if ( 'failed' !== $run['status'] ) {
			self::mark( $parent, 'transient' );
			EventBus::emit( 'form.failure_transient', $payload );
		} elseif ( $attempt < $max ) {
			self::queue( $parent, $form_id, $attempt + 1 );
		} else {
			self::mark( $parent, 'confirmed' );
			EventBus::emit( 'form.failure_confirmed', $payload );
		}
	}
}
