<?php
namespace InquiryWarden\Monitoring;

use InquiryWarden\Database\Db;
use InquiryWarden\Database\Schema;
use InquiryWarden\Logging\Logger;
use InquiryWarden\Queue\Queue;
use InquiryWarden\Testing\Runner;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 19: LOCAL schedule for the basic form test.
 *
 * Driven by the plugin's minute tick (WP-Cron), so it only runs when the site
 * receives visits or a real server cron calls wp-cron.php. The reliable cloud
 * scheduler required by the product vision does not exist yet (BLOCKED).
 */
final class Scheduler implements \InquiryWarden\Core\Bootable {

	public const JOB       = 'run_form_test';
	public const INTERVALS = array(
		'hourly'    => 3600,
		'six_hours' => 21600,
		'daily'     => 86400,
	);

	public static function init(): void {
		Queue::register_handler( self::JOB, array( self::class, 'handle_job' ) );
		add_action( Queue::CRON_HOOK, array( self::class, 'tick' ), 5 ); // Before the queue worker runs on the same tick.
	}

	/**
	 * Queue at most one due form per tick.
	 *
	 * @return int number of jobs queued.
	 */
	public static function tick(): int {
		$f   = Schema::table( 'forms' );
		$now = gmdate( 'Y-m-d H:i:s' );
		$row = Db::row( "SELECT id, monitor_interval, monitor_next_at FROM {forms} WHERE monitoring_status = 'active' AND status = 'active' AND monitor_next_at IS NOT NULL AND monitor_next_at <= %s ORDER BY monitor_next_at ASC, id ASC LIMIT 1", array( $now ) );
		if ( ! $row ) {
			return 0;
		}
		// One job per form and scheduled slot; duplicate ticks cannot create a second job.
		$slot = (string) strtotime( $row->monitor_next_at . ' UTC' );
		Queue::enqueue( self::JOB, array(
			'form_id' => (int) $row->id,
			'slot' => $slot,
		), 'sched_' . (int) $row->id . '_' . $slot, 0, 1 );
		// Move the slot forward immediately so the same form is not queued again while the test runs.
		self::set_next( (int) $row->id, (string) $row->monitor_interval, time() );
		return 1;
	}

	/** @param array<string,mixed> $payload */
	public static function handle_job( array $payload ): void {
		$id = (int) ( $payload['form_id'] ?? 0 );
		$status = Db::row( 'SELECT monitoring_status, status FROM {forms} WHERE id = %d', array( $id ) );
		if ( ! $status || 'active' !== $status->monitoring_status || 'active' !== $status->status ) {
			return; // Paused, stopped or trashed since it was queued.
		}
		$run = Runner::run_basic( $id, 'scheduled' );
		if ( is_wp_error( $run ) ) {
			Logger::warning( 'Scheduled test could not run: ' . $run->get_error_message(), array( 'form_id' => $id ), 'integration', 'scheduler', $id );
		}
	}

	private static function set_next( int $form_id, string $interval, int $from ): void {
		$secs = self::INTERVALS[ $interval ] ?? self::INTERVALS['daily'];
		Db::update( 'forms', array( 'monitor_next_at' => gmdate( 'Y-m-d H:i:s', $from + $secs ) ), array( 'id' => $form_id ) );
	}

	/**
	 * @param string $action start|pause|resume|stop
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function control( int $form_id, string $action, ?string $interval = null ) {
		$form = Db::row( 'SELECT * FROM {forms} WHERE id = %d', array( $form_id ) );
		if ( ! $form ) {
			return new \WP_Error( 'inqw_not_found', __( 'Form not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		if ( null !== $interval && ! isset( self::INTERVALS[ $interval ] ) ) {
			return new \WP_Error( 'inqw_bad_interval', __( 'Unsupported interval.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		$interval = $interval ?? ( $form->monitor_interval ?: 'daily' );

		switch ( $action ) {
			case 'start':
				if ( 'active' !== $form->status ) {
					return new \WP_Error( 'inqw_not_testable', __( 'Only active forms can be monitored.', 'inquiry-warden' ), array( 'status' => 422 ) );
				}
				$adapter = \InquiryWarden\Adapters\Registry::get( (string) $form->builder );
				if ( ! $adapter || ! $adapter->is_available() || ! method_exists( $adapter, 'frontend_markers' ) ) {
					return new \WP_Error( 'inqw_not_testable', __( 'This form builder cannot be monitored yet.', 'inquiry-warden' ), array( 'status' => 422 ) );
				}
				Db::update( 'forms', array(
					'monitoring_status' => 'active',
					'monitor_interval' => $interval,
					'monitor_next_at' => gmdate( 'Y-m-d H:i:s' ),
				), array( 'id' => $form_id ) );
				break;
			case 'resume':
				if ( 'paused' !== $form->monitoring_status ) {
					return new \WP_Error( 'inqw_bad_state', __( 'Monitoring is not paused.', 'inquiry-warden' ), array( 'status' => 409 ) );
				}
				Db::update( 'forms', array(
					'monitoring_status' => 'active',
					'monitor_interval' => $interval,
					'monitor_next_at' => gmdate( 'Y-m-d H:i:s' ),
				), array( 'id' => $form_id ) );
				break;
			case 'pause':
				if ( 'active' !== $form->monitoring_status ) {
					return new \WP_Error( 'inqw_bad_state', __( 'Monitoring is not running.', 'inquiry-warden' ), array( 'status' => 409 ) );
				}
				Db::update( 'forms', array(
					'monitoring_status' => 'paused',
					'monitor_next_at' => null,
				), array( 'id' => $form_id ) );
				break;
			case 'stop':
				Db::update( 'forms', array(
					'monitoring_status' => 'off',
					'monitor_next_at' => null,
				), array( 'id' => $form_id ) );
				break;
			case 'interval':
				if ( 'active' === $form->monitoring_status ) {
					Db::update( 'forms', array( 'monitor_interval' => $interval ), array( 'id' => $form_id ) );
					self::set_next( $form_id, $interval, time() );
				} else {
					Db::update( 'forms', array( 'monitor_interval' => $interval ), array( 'id' => $form_id ) );
				}
				break;
			default:
				return new \WP_Error( 'inqw_bad_action', __( 'Unknown action.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		return self::state( $form_id );
	}

	/** @return array<string,mixed> */
	public static function state( int $form_id ): array {
		$f = Db::row( 'SELECT monitoring_status, monitor_interval, monitor_next_at FROM {forms} WHERE id = %d', array( $form_id ) );
		return array(
			'form_id'        => $form_id,
			'status'         => (string) $f->monitoring_status,
			'interval'       => (string) $f->monitor_interval,
			'interval_secs'  => self::INTERVALS[ $f->monitor_interval ] ?? 86400,
			'next_test_at'   => $f->monitor_next_at ? gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $f->monitor_next_at . ' UTC' ) ) : null,
			'scheduler'      => 'local_wp_cron',
		);
	}
}
