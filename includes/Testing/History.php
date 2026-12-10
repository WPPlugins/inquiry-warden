<?php
namespace InquiryWarden\Testing;

use InquiryWarden\Database\Db;
use InquiryWarden\Logging\Logger;
use InquiryWarden\Queue\Queue;
use InquiryWarden\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 27: test history statistics, comparison of two runs, and cleanup.
 */
final class History implements \InquiryWarden\Core\Bootable {

	public const OPTION       = 'inqw_history_days';
	public const JOB          = 'history_prune';
	public const MAX_PER_FORM = 500;
	public const DEFAULT_DAYS = 90;

	public static function init(): void {
		Queue::register_handler( self::JOB, array( self::class, 'prune' ) );
		add_action( 'init', array( self::class, 'maybe_schedule' ), 41 );
	}

	public static function days(): int {
		return max( 0, min( 3650, (int) get_option( self::OPTION, self::DEFAULT_DAYS ) ) );
	}

	/** One cleanup per day (idempotent key). */
	public static function maybe_schedule(): void {
		Queue::enqueue( self::JOB, array(), 'history_' . gmdate( 'Ymd' ), 0, 3 );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function stats( int $form_id ): array {
		$out = array(
			'form_id' => $form_id,
			'total' => 0,
			'by_status' => array(
				'passed' => 0,
				'warning' => 0,
				'failed' => 0,
				'error' => 0,
			),
			'pass_rate' => null,
			'avg_duration_ms' => null,
			'last_failure' => null,
			'streak' => array(
				'kind' => null,
				'length' => 0,
			),
			'daily' => array(),
		);
		foreach ( (array) Db::results( "SELECT status, COUNT(*) AS n, AVG(duration_ms) AS d FROM {test_runs} WHERE form_id = %d AND status IN ('passed','warning','failed','error') GROUP BY status", array( $form_id ) ) as $r ) {
			$out['by_status'][ $r->status ] = (int) $r->n;
			$out['total']                  += (int) $r->n;
		}
		if ( $out['total'] > 0 ) {
			$out['pass_rate']       = (int) round( 100 * ( $out['by_status']['passed'] + $out['by_status']['warning'] ) / $out['total'] );
			$out['avg_duration_ms'] = (int) round( (float) Db::var( "SELECT AVG(duration_ms) FROM {test_runs} WHERE form_id = %d AND status IN ('passed','warning','failed','error')", array( $form_id ) ) );
		}
		$f = Db::row( "SELECT id, finished_at FROM {test_runs} WHERE form_id = %d AND status = 'failed' ORDER BY id DESC LIMIT 1", array( $form_id ) );
		if ( $f ) {
			$out['last_failure'] = array(
				'run_id' => (int) $f->id,
				'at' => $f->finished_at ? gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $f->finished_at . ' UTC' ) ) : null,
			);
		}
		$last = Db::col( "SELECT status FROM {test_runs} WHERE form_id = %d AND status IN ('passed','warning','failed') ORDER BY id DESC LIMIT 500", array( $form_id ) );
		if ( $last ) {
			$kind = 'failed' === $last[0] ? 'fail' : 'pass';
			$n    = 0;
			foreach ( $last as $s ) {
				if ( ( 'failed' === $s ? 'fail' : 'pass' ) !== $kind ) {
					break;
				}
				++$n;
			}
			$out['streak'] = array(
				'kind' => $kind,
				'length' => $n,
			);
		}
		$since = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
		foreach ( (array) Db::results( "SELECT DATE(started_at) AS d, COUNT(*) AS n, SUM(status='failed') AS f FROM {test_runs} WHERE form_id = %d AND started_at >= %s AND status IN ('passed','warning','failed','error') GROUP BY DATE(started_at) ORDER BY d DESC", array( $form_id, $since ) ) as $r ) {
			$out['daily'][] = array(
				'day' => (string) $r->d,
				'runs' => (int) $r->n,
				'failed' => (int) $r->f,
			);
		}
		return $out;
	}

	/**
	 * Compare two runs of the same form.
	 *
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function compare( int $a, int $b ) {
		$ra = Runner::get( $a );
		$rb = Runner::get( $b );
		if ( ! $ra || ! $rb ) {
			return new \WP_Error( 'inqw_not_found', __( 'Test run not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		if ( $ra['form_id'] !== $rb['form_id'] ) {
			return new \WP_Error( 'inqw_different_forms', __( 'These runs belong to different forms.', 'inquiry-warden' ), array( 'status' => 422 ) );
		}
		$index = static function ( array $run ): array {
			$m = array();
			foreach ( $run['checks'] as $c ) {
				$m[ $c['key'] . '|' . (string) $c['location_url'] ] = $c;
			}
			return $m;
		};
		$ia = $index( $ra );
		$ib = $index( $rb );
		$changes = array();
		$counts  = array(
			'newly_failing' => 0,
			'fixed' => 0,
			'changed' => 0,
			'unchanged' => 0,
		);
		foreach ( array_unique( array_merge( array_keys( $ia ), array_keys( $ib ) ) ) as $k ) {
			$from = $ia[ $k ]['status'] ?? null;
			$to   = $ib[ $k ]['status'] ?? null;
			if ( $from === $to ) {
				++$counts['unchanged'];
				continue;
			}
			$src = $ib[ $k ] ?? $ia[ $k ];
			if ( 'fail' === $to && 'fail' !== $from ) {
				++$counts['newly_failing'];
			} elseif ( 'fail' === $from && 'fail' !== $to ) {
				++$counts['fixed'];
			} else {
				++$counts['changed'];
			}
			$changes[] = array(
				'key'          => $src['key'],
				'title'        => $src['title'],
				'location_url' => $src['location_url'],
				'from'         => $from,
				'to'           => $to,
				'message_from' => $ia[ $k ]['message'] ?? null,
				'message_to'   => $ib[ $k ]['message'] ?? null,
				'category'     => $ib[ $k ]['error_category'] ?? ( $ia[ $k ]['error_category'] ?? null ),
				'category_label' => ( $ib[ $k ]['error_category'] ?? ( $ia[ $k ]['error_category'] ?? null ) ) ? \InquiryWarden\Diagnostics\Categorizer::label( (string) ( $ib[ $k ]['error_category'] ?? $ia[ $k ]['error_category'] ) ) : null,
				'screenshots'  => array(
					'from' => ( (array) ( $ia[ $k ]['evidence'] ?? array() ) )['screenshot_url'] ?? null,
					'to' => ( (array) ( $ib[ $k ]['evidence'] ?? array() ) )['screenshot_url'] ?? null,
				),
			);
		}
		$timing = array();
		foreach ( array_intersect( array_keys( $ia ), array_keys( $ib ) ) as $k ) {
			$ma = ( (array) $ia[ $k ]['evidence'] )['response_ms'] ?? null;
			$mb = ( (array) $ib[ $k ]['evidence'] )['response_ms'] ?? null;
			if ( is_numeric( $ma ) && is_numeric( $mb ) && abs( $mb - $ma ) >= 500 && abs( $mb - $ma ) >= 0.5 * max( 1, min( $ma, $mb ) ) ) {
				$timing[] = array(
					'key' => $ib[ $k ]['key'],
					'title' => $ib[ $k ]['title'],
					'location_url' => $ib[ $k ]['location_url'],
					'from_ms' => (int) $ma,
					'to_ms' => (int) $mb,
					'delta_ms' => (int) ( $mb - $ma ),
				);
			}
		}
		$rank = array(
			'passed' => 3,
			'warning' => 2,
			'failed' => 1,
			'error' => 0,
		);
		if ( $counts['newly_failing'] && $counts['fixed'] ) {
			$verdict = 'mixed';
		} elseif ( $counts['newly_failing'] ) {
			$verdict = 'regression';
		} elseif ( $counts['fixed'] ) {
			$verdict = 'improvement';
		} elseif ( $changes ) {
			$verdict = ( ( $rank[ $rb['status'] ] ?? 0 ) < ( $rank[ $ra['status'] ] ?? 0 ) ) ? 'regression' : ( ( ( $rank[ $rb['status'] ] ?? 0 ) > ( $rank[ $ra['status'] ] ?? 0 ) ) ? 'improvement' : 'changed' );
		} else {
			$verdict = 'same';
		}
		$brief = static fn( array $r ): array => array(
			'id' => $r['id'],
			'status' => $r['status'],
			'engine' => $r['engine'],
			'started_at' => $r['started_at'],
			'duration_ms' => $r['duration_ms'] ?? null,
		);
		$da    = $ra['duration_ms'] ?? null;
		$db    = $rb['duration_ms'] ?? null;
		return array(
			'a' => $brief( $ra ),
			'b' => $brief( $rb ),
			'verdict' => $verdict,
			'counts' => $counts,
			'changes' => $changes,
			'timing' => $timing,
			'duration' => array(
				'a_ms' => $da,
				'b_ms' => $db,
				'delta_ms' => ( null !== $da && null !== $db ) ? (int) ( $db - $da ) : null,
			),
		);
	}

	/**
	 * Compare a form's latest finished run with a baseline: the finished run before it, or the latest passed run before it.
	 *
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function compare_baseline( int $form_id, string $baseline ) {
		if ( ! in_array( $baseline, array( 'previous', 'last_passing' ), true ) ) {
			return new \WP_Error( 'inqw_bad_baseline', __( 'Unknown baseline.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		$latest = Db::var( "SELECT id FROM {test_runs} WHERE form_id = %d AND status IN ('passed','warning','failed') ORDER BY id DESC LIMIT 1", array( $form_id ) );
		if ( ! $latest ) {
			return new \WP_Error( 'inqw_no_tests', __( 'This form has no finished tests yet.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		$query = Db::from( 'test_runs' )->select( 'id' )->where_eq( 'form_id', $form_id )->where( 'id < %d', (int) $latest );
		if ( 'last_passing' === $baseline ) {
			$query->where( "status = 'passed'" );
		} else {
			$query->where_in( 'status', array( 'passed', 'warning', 'failed' ), 's' );
		}
		$base = $query->order_by( 'id', 'DESC' )->limit( 1 )->var();
		if ( ! $base ) {
			return new \WP_Error( 'inqw_no_baseline', 'last_passing' === $baseline ? __( 'There is no earlier passing test to compare with.', 'inquiry-warden' ) : __( 'There is no earlier test to compare with.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		$res = self::compare( (int) $base, (int) $latest );
		return is_wp_error( $res ) ? $res : $res + array( 'baseline' => $baseline );
	}

	/**
	 * Delete runs older than the retention period or beyond the per-form maximum, with their checks and screenshots.
	 *
	 * @param array<string,mixed> $payload unused.
	 * @return int number of runs deleted.
	 */
	public static function prune( array $payload = array() ): int {
		$ids  = array();
		$days = self::days();
		if ( $days > 0 ) {
			$ids = array_merge( $ids, Db::col( "SELECT id FROM {test_runs} WHERE started_at < %s AND status <> 'running' LIMIT 5000", array( gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) ) );
		}
		foreach ( Db::from( 'test_runs' )->select( 'form_id', 'COUNT(*) AS n' )->group_by( 'form_id' )->having( 'n > %d', (int) self::MAX_PER_FORM )->results() as $f ) {
			$extra = Db::col( 'SELECT id FROM {test_runs} WHERE form_id = %d ORDER BY id DESC LIMIT 5000 OFFSET %d', array( (int) $f->form_id, self::MAX_PER_FORM ) );
			$ids   = array_merge( $ids, $extra );
		}
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		foreach ( array_chunk( $ids, 200 ) as $chunk ) {
			$evidence = Db::from( 'test_checks' )->select( 'evidence_json' )->where_in( 'run_id', $chunk )->where_like( 'evidence_json', '"screenshot"' )->col();
			foreach ( $evidence as $ev ) {
				$path = ( (array) json_decode( (string) $ev, true ) )['screenshot'] ?? '';
				$file = $path ? Storage::resolve( (string) $path ) : null;
				if ( $file ) {
					wp_delete_file( $file );
				}
			}
			Db::from( 'test_checks' )->where_in( 'run_id', $chunk )->delete();
			Db::from( 'test_runs' )->where_in( 'id', $chunk )->delete();
		}
		if ( $days > 0 ) {
			$old = Db::col( "SELECT id FROM {alerts} WHERE status = 'resolved' AND resolved_at < %s LIMIT 1000", array( gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );
			if ( $old ) {
				$old = array_map( 'intval', $old );
				Db::from( 'alert_events' )->where_in( 'alert_id', $old )->delete();
				Db::from( 'alerts' )->where_in( 'id', $old )->delete();
			}
			Db::run( 'DELETE FROM {mail_events} WHERE created_at < %s', array( gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );
		}
		\InquiryWarden\Tracking\Views::prune();
		if ( $ids ) {
			Logger::info( 'Test history cleaned up', array( 'runs_deleted' => count( $ids ) ), 'integration', 'history' );
		}
		return count( $ids );
	}
}
