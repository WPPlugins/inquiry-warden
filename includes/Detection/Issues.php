<?php
namespace InquiryWarden\Detection;

use InquiryWarden\Alerts\Alerts;
use InquiryWarden\Database\Db;
use InquiryWarden\Database\Schema;
use InquiryWarden\Logging\Logger;
use InquiryWarden\Queue\Queue;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 78: quiet-problem detectors over data the plugin already holds. Conservative fixed thresholds.
 */
final class Issues implements \InquiryWarden\Core\Bootable {

	public const OPT   = 'inqw_issue_detection';
	public const JOB   = 'issue_detect';
	public const KINDS = array( 'volume_drop', 'slow_down', 'flapping', 'tests_stale', 'webhook_failing' );

	public static function init(): void {
		Queue::register_handler( self::JOB, array( self::class, 'job' ) );
		add_action( 'init', array( self::class, 'maybe_schedule' ), 44 );
	}

	public static function enabled(): bool {
		return (bool) get_option( self::OPT, 1 );
	}

	public static function set_enabled( bool $on ): void {
		update_option( self::OPT, $on ? 1 : 0, false );
	}

	public static function maybe_schedule(): void {
		if ( self::enabled() ) {
			Queue::enqueue( self::JOB, array(), 'issues_' . gmdate( 'YmdH' ), 0, 2 );
		}
	}

	/** @param array<string,mixed> $payload */
	public static function job( array $payload = array() ): void {
		if ( self::enabled() ) {
			self::run();
		}
	}

	/**
	 * Evaluate every detector, raise alerts for findings and resolve alerts whose finding is gone.
	 *
	 * @return array{issues:array<int,array<string,mixed>>,raised:int,resolved:int}
	 */
	public static function run( ?int $now = null ): array {
		$now    = $now ?? time();
		$forms  = (array) Db::results( "SELECT id, name FROM {forms} WHERE status = 'active' ORDER BY id ASC LIMIT 200" );
		$found  = array();
		$issues = array();
		foreach ( $forms as $f ) {
			$fid = (int) $f->id;
			foreach ( array( 'volume_drop', 'slow_down', 'flapping', 'tests_stale' ) as $kind ) {
				try {
					$i = self::{'detect_' . $kind}( $fid, $now );
				} catch ( \Throwable $e ) {
					Logger::warning( 'Issue detector failed: ' . $kind, array(), 'integration', 'issue_detection' );
					$i = null;
				}
				if ( $i ) {
					$found[ $fid . '|' . $kind ] = true;
					$issues[]                    = array(
						'form_id' => $fid,
						'form' => (string) $f->name,
						'kind' => $kind,
					) + $i;
				}
			}
		}
		/** Add-ons may report further site-level findings: arrays with form_id, form, kind, severity, title and message. */
		foreach ( (array) apply_filters( 'inqw_issue_findings', array(), $now ) as $extra ) {
			if ( is_array( $extra ) && isset( $extra['kind'], $extra['severity'], $extra['title'], $extra['message'] ) ) {
				$extra += array(
					'form_id' => 0,
					'form' => '',
				);
				$found[ (int) $extra['form_id'] . '|' . $extra['kind'] ] = true;
				$issues[]                                             = $extra;
			}
		}
		$raised   = 0;
		$resolved = 0;
		foreach ( $issues as $i ) {
			if ( Alerts::raise( $i['form_id'], $i['kind'], $i['severity'], $i['title'], $i['message'] ) ) {
				++$raised;
			}
		}
		$open = (array) Db::results( "SELECT id, form_id, kind FROM {alerts} WHERE status = 'open' AND kind IN ('volume_drop','slow_down','flapping','tests_stale','webhook_failing')" );
		foreach ( $open as $a ) {
			if ( empty( $found[ $a->form_id . '|' . $a->kind ] ) && Alerts::resolve( (int) $a->id ) ) {
				++$resolved;
			}
		}
		return array(
			'issues' => $issues,
			'raised' => $raised,
			'resolved' => $resolved,
		);
	}

	private static function ts( int $t ): string {
		return gmdate( 'Y-m-d H:i:s', $t );
	}

	/** @return array<string,string>|null */
	public static function detect_volume_drop( int $fid, int $now ): ?array {
		$s      = Schema::table( 'submissions' );
		$recent = (int) Db::var( 'SELECT COUNT(*) FROM {submissions} WHERE form_id = %d AND is_synthetic = 0 AND submitted_at > %s AND submitted_at <= %s', array( $fid, self::ts( $now - DAY_IN_SECONDS ), self::ts( $now ) ) );
		$base   = (int) Db::var( 'SELECT COUNT(*) FROM {submissions} WHERE form_id = %d AND is_synthetic = 0 AND submitted_at > %s AND submitted_at <= %s', array( $fid, self::ts( $now - 15 * DAY_IN_SECONDS ), self::ts( $now - DAY_IN_SECONDS ) ) );
		$avg    = $base / 14;
		if ( $avg < 3 || $recent >= 0.3 * $avg ) {
			return null;
		}
		return array(
			'severity' => ( 0 === $recent && $avg >= 5 ) ? 'critical' : 'warning',
			'title'    => __( 'Far fewer submissions than usual', 'inquiry-warden' ),
			'message'  => sprintf( /* translators: 1: submissions in the last 24 hours, 2: usual per day */ __( '%1$d submissions in the last 24 hours, usually about %2$s per day. The form may be broken even though its tests pass.', 'inquiry-warden' ), $recent, number_format_i18n( $avg, 1 ) ),
		);
	}

	/** @return array<string,string>|null */
	public static function detect_slow_down( int $fid, int $now ): ?array {
		$q = static function ( int $a, int $b ) use ( $fid ): array {
			$row = Db::row( "SELECT COUNT(*) AS n, AVG(c.duration_ms) AS a FROM {test_checks} c INNER JOIN {test_runs} r ON r.id = c.run_id WHERE r.form_id = %d AND c.check_key = 'page_availability' AND c.duration_ms > 0 AND c.status IN ('pass','warn','fail') AND r.status IN ('passed','warning','failed') AND r.started_at > %s AND r.started_at <= %s", array( $fid, self::ts( $a ), self::ts( $b ) ) );
			return array( (int) ( $row->n ?? 0 ), (float) ( $row->a ?? 0 ) );
		};
		list( $n1, $a1 ) = $q( $now - DAY_IN_SECONDS, $now );
		list( $n0, $a0 ) = $q( $now - 8 * DAY_IN_SECONDS, $now - DAY_IN_SECONDS );
		if ( $n1 < 2 || $n0 < 5 || $a1 < 1500 || $a1 < 2 * $a0 ) {
			return null;
		}
		return array(
			'severity' => 'warning',
			'title'    => __( 'The page has become much slower', 'inquiry-warden' ),
			'message'  => sprintf( /* translators: 1: recent average ms, 2: usual average ms */ __( 'The page answered in %1$d ms on average in the last 24 hours, usually about %2$d ms.', 'inquiry-warden' ), (int) round( $a1 ), (int) round( $a0 ) ),
		);
	}

	/** @return array<string,string>|null */
	public static function detect_flapping( int $fid, int $now ): ?array {
		$st = (array) Db::col( "SELECT status FROM {test_runs} WHERE form_id = %d AND status IN ('passed','warning','failed') AND started_at > %s AND started_at <= %s ORDER BY started_at ASC, id ASC", array( $fid, self::ts( $now - DAY_IN_SECONDS ), self::ts( $now ) ) );
		if ( count( $st ) < 5 ) {
			return null;
		}
		$changes = 0;
		for ( $i = 1, $n = count( $st ); $i < $n; $i++ ) {
			if ( ( 'failed' === $st[ $i ] ) !== ( 'failed' === $st[ $i - 1 ] ) ) {
				++$changes;
			}
		}
		if ( $changes < 4 ) {
			return null;
		}
		return array(
			'severity' => 'warning',
			'title' => __( 'The form keeps switching between working and failing', 'inquiry-warden' ),
			'message' => sprintf( /* translators: 1: changes, 2: tests */ __( 'It changed between passing and failing %1$d times in %2$d tests in the last 24 hours. An unstable server, a cache or a plugin conflict is likely.', 'inquiry-warden' ), $changes, count( $st ) ),
		);
	}

	/** @return array<string,string>|null */
	public static function detect_tests_stale( int $fid, int $now ): ?array {
		// A monitored form whose page was removed (trashed, unpublished, form taken out) cannot be tested at all:
		// the scheduler only logs "could not run", so say it here instead of waiting two days for the silence.
		$monitored = (string) Db::var( 'SELECT monitoring_status FROM {forms} WHERE id = %d', array( $fid ) );
		if ( 'active' === $monitored && ! \InquiryWarden\Discovery\Discovery::stored_locations( $fid ) ) {
			return array(
				'severity' => 'warning',
				'title' => __( 'Monitored form has no page to test', 'inquiry-warden' ),
				'message' => __( 'Scheduled tests cannot run because no page with this form was found. The page may have been deleted, unpublished or the form removed from it. Add the form to a page and rescan, or stop monitoring.', 'inquiry-warden' ),
			);
		}
		$t     = Schema::table( 'test_runs' );
		$before = (int) Db::var( "SELECT COUNT(*) FROM {test_runs} WHERE form_id = %d AND run_type = 'scheduled' AND status IN ('passed','warning','failed') AND started_at > %s AND started_at <= %s", array( $fid, self::ts( $now - 14 * DAY_IN_SECONDS ), self::ts( $now - 2 * DAY_IN_SECONDS ) ) );
		$recent = (int) Db::var( "SELECT COUNT(*) FROM {test_runs} WHERE form_id = %d AND run_type = 'scheduled' AND status IN ('passed','warning','failed','running') AND started_at > %s AND started_at <= %s", array( $fid, self::ts( $now - 2 * DAY_IN_SECONDS ), self::ts( $now ) ) );
		if ( $before < 3 || $recent > 0 ) {
			return null;
		}
		return array(
			'severity' => 'warning',
			'title' => __( 'Scheduled tests have stopped', 'inquiry-warden' ),
			'message' => __( 'No scheduled test ran in the last 2 days, although tests ran regularly before. WordPress scheduled tasks (WP-Cron) may be blocked or the site gets too few visits.', 'inquiry-warden' ),
		);
	}
}
