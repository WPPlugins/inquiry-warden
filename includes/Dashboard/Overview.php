<?php
namespace InquiryWarden\Dashboard;

use InquiryWarden\Capture\Recorder;
use InquiryWarden\Database\Db;
use InquiryWarden\Monitoring\Scheduler;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 29: aggregated state for the Overview screen. Reads stored data only.
 */
final class Overview {

	public const LIMIT = 10;

	/** @return array<string,mixed> */
	public static function data(): array {

		$rows = Db::from( 'forms', 'f' )
			->select(
				'f.id',
				'f.name',
				'f.monitoring_status',
				'f.monitor_interval',
				"( SELECT r.status FROM {test_runs} r WHERE r.form_id = f.id AND r.status IN ('passed','warning','failed') ORDER BY r.id DESC LIMIT 1 ) AS run_status",
				"( SELECT r.id FROM {test_runs} r WHERE r.form_id = f.id AND r.status IN ('passed','warning','failed') ORDER BY r.id DESC LIMIT 1 ) AS run_id",
				"( SELECT r.finished_at FROM {test_runs} r WHERE r.form_id = f.id AND r.status IN ('passed','warning','failed') ORDER BY r.id DESC LIMIT 1 ) AS run_at",
				"( SELECT r.trigger_json FROM {test_runs} r WHERE r.form_id = f.id AND r.status IN ('passed','warning','failed') ORDER BY r.id DESC LIMIT 1 ) AS run_trigger",
				"( SELECT COUNT(*) FROM {test_runs} r WHERE r.form_id = f.id AND r.status = 'running' ) AS running"
			)
			->where( "f.status = 'active'" )
			->order_by( 'f.name', 'ASC' )
			->order_by( 'f.id', 'ASC' )
			->results();

		$forms      = array(
			'active' => 0,
			'healthy' => 0,
			'warning' => 0,
			'failing' => 0,
			'unknown' => 0,
		);
		$monitoring = array(
			'active' => 0,
			'paused' => 0,
			'off' => 0,
		);
		$attention  = array();
		$now        = time();
		$intervals  = array(
			'hourly' => 3600,
			'six_hours' => 21600,
			'daily' => 86400,
		);
		foreach ( $rows as $r ) {
			++$forms['active'];
			$health = \InquiryWarden\Rest\FormsController::health_of( $r->run_status );
			++$forms[ $health ];
			$m = in_array( $r->monitoring_status, array( 'active', 'paused' ), true ) ? $r->monitoring_status : 'off';
			++$monitoring[ $m ];
			$trg  = $r->run_trigger ? (array) json_decode( $r->run_trigger, true ) : array();
			$at   = $r->run_at ? gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $r->run_at . ' UTC' ) ) : null;
			$item = null;
			if ( 'failing' === $health ) {
				$state = $trg['confirmation'] ?? '';
				if ( ! empty( $trg['regressed'] ) ) {
					$item = array(
						'rank' => 1,
						'reason' => 'regressed',
					);
				} elseif ( 'pending' === $state ) {
					$item = array(
						'rank' => 3,
						'reason' => 'retest_pending',
					);
				} elseif ( 'transient' === $state ) {
					$item = array(
						'rank' => 5,
						'reason' => 'failing',
					);
				} else {
					$item = array(
						'rank' => 2,
						'reason' => 'failing',
					);
				}
			} elseif ( 'warning' === $health ) {
				$item = array(
					'rank' => 6,
					'reason' => 'warning',
				);
			} elseif ( 'active' === $m && 'unknown' === $health ) {
				$item = array(
					'rank' => 4,
					'reason' => 'never_tested',
				);
			} elseif ( 'active' === $m && $r->run_at && ( $now - (int) strtotime( $r->run_at . ' UTC' ) ) > 2 * ( $intervals[ $r->monitor_interval ] ?? 86400 ) ) {
				$item = array(
					'rank' => 7,
					'reason' => 'stale',
				);
			}
			if ( $item ) {
				$attention[] = array(
					'form_id' => (int) $r->id,
					'name' => (string) $r->name,
					'health' => $health,
					'reason' => $item['reason'],
					'at' => $at,
					'rank' => $item['rank'],
				);
			}
		}
		$mailfail = (array) Db::col( "SELECT e.form_id FROM {mail_events} e WHERE e.status = 'failed' AND e.id = ( SELECT MAX(x.id) FROM {mail_events} x WHERE x.form_id = e.form_id )" );
		foreach ( $mailfail as $mid ) {
			foreach ( $rows as $r ) {
				if ( (int) $r->id === (int) $mid ) {
					$attention[] = array(
						'form_id' => (int) $r->id,
						'name' => (string) $r->name,
						'health' => \InquiryWarden\Rest\FormsController::health_of( $r->run_status ),
						'reason' => 'mail_failed',
						'at' => null,
						'rank' => 2,
					);
				}
			}
		}
		$already = array_column( array_filter( $attention, static fn( $x ) => 'mail_failed' === $x['reason'] ), 'form_id' );
		foreach ( $rows as $r ) {
			if ( in_array( (int) $r->id, array_map( 'intval', $already ), true ) ) {
				continue;
			}
			$a = \InquiryWarden\Email\FailureDetector::analyse( (int) $r->id );
			if ( 'missing' === $a['status'] ) {
				$attention[] = array(
					'form_id' => (int) $r->id,
					'name' => (string) $r->name,
					'health' => \InquiryWarden\Rest\FormsController::health_of( $r->run_status ),
					'reason' => 'mail_missing',
					'at' => null,
					'rank' => 2,
				);
			}
		}
		usort( $attention, static fn( $a, $b ) => $a['rank'] <=> $b['rank'] ?: strcmp( $a['name'], $b['name'] ) );
		$attention = array_map( static function ( $a ) {
			unset( $a['rank'] );
			return $a;
		}, array_slice( $attention, 0, self::LIMIT ) );

		$count = static function ( string $since ): int {
			return (int) Db::var( 'SELECT COUNT(*) FROM {submissions} WHERE submitted_at >= %s AND is_synthetic = 0', array( $since ) );
		};
		$recent = array();
		$latest = Db::from( 'test_runs', 'r' )
			->select( 'r.id', 'r.form_id', 'r.status', 'r.engine', 'r.run_type', 'r.finished_at', 'f.name' )
			->join( 'INNER', 'forms', 'f', 'f.id = r.form_id' )
			->where_in( 'r.status', array( 'passed', 'warning', 'failed', 'error' ), 's' )
			->order_by( 'r.id', 'DESC' )
			->limit( (int) self::LIMIT )
			->results();
		foreach ( $latest as $r ) {
			$recent[] = array(
				'run_id' => (int) $r->id,
				'form_id' => (int) $r->form_id,
				'form_name' => (string) $r->name,
				'status' => (string) $r->status,
				'engine' => (string) $r->engine,
				'run_type' => (string) $r->run_type,
				'at' => $r->finished_at ? gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $r->finished_at . ' UTC' ) ) : null,
			);
		}
		$waiting = (int) Db::var( "SELECT COUNT(*) FROM {jobs} WHERE job_type = %s AND ( status = 'failed' OR ( status = 'pending' AND attempts > 0 ) OR status = 'running' )", array( Recorder::JOB ) );

		return array(
			'forms'        => $forms,
			'monitoring'   => $monitoring,
			'submissions'  => array(
				'today' => $count( gmdate( 'Y-m-d 00:00:00' ) ),
				'week'  => $count( gmdate( 'Y-m-d H:i:s', $now - 7 * DAY_IN_SECONDS ) ),
				'month' => $count( gmdate( 'Y-m-d H:i:s', $now - 30 * DAY_IN_SECONDS ) ),
			),
			'capture'      => array( 'waiting' => $waiting ),
			'unsupported'  => (int) Db::var( 'SELECT COUNT(*) FROM {unsupported_forms}' ),
			'attention'    => $attention,
			'recent'       => $recent,
			'generated_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
		);
	}
}
