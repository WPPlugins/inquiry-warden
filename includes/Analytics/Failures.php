<?php
namespace InquiryWarden\Analytics;

use InquiryWarden\Database\Db;
use InquiryWarden\Diagnostics\Categorizer;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 57: when and why forms fail their tests. Derived only from finished test runs and their checks.
 */
final class Failures {

	private const MAX_RUNS   = 5000;
	private const MAX_CHECKS = 8000;

	/** @return array<string,mixed> */
	public static function build( int $days, ?int $form_id = null ): array {
		$days  = min( 365, max( 1, $days ) );
		$tz    = wp_timezone();
		$today = ( new \DateTimeImmutable( 'now', $tz ) )->setTime( 0, 0 );
		$start = $today->modify( '-' . ( $days - 1 ) . ' days' );
		$prev  = $start->modify( '-' . $days . ' days' );
		$from  = gmdate( 'Y-m-d H:i:s', $start->getTimestamp() );
		$pfrom = gmdate( 'Y-m-d H:i:s', $prev->getTimestamp() );
		// Test runs, narrowed to one form when asked.
		$runs_of = static function () use ( $form_id ): \InquiryWarden\Database\QueryBuilder {
			$query = Db::from( 'test_runs', 'r' );
			return $form_id ? $query->where_eq( 'r.form_id', $form_id ) : $query;
		};

		$rows = $runs_of()->select( 'r.id', 'r.form_id', 'r.status', 'r.started_at', 'f.name' )->join( 'LEFT', 'forms', 'f', 'f.id = r.form_id' )->where_in( 'r.status', array( 'passed', 'warning', 'failed' ), 's' )->where( 'r.started_at >= %s', $from )->order_by( 'r.form_id', 'ASC' )->order_by( 'r.started_at', 'ASC' )->order_by( 'r.id', 'ASC' )->limit( self::MAX_RUNS )->results();
		$prev_failed = $runs_of()->where( "r.status = 'failed'" )->where( 'r.started_at >= %s', $pfrom )->where( 'r.started_at < %s', $from )->count();

		$count = array(
			'passed' => 0,
			'warning' => 0,
			'failed' => 0,
		);
		$daily = array();
		for ( $i = 0; $i < $days; $i++ ) {
			$daily[ $start->modify( "+{$i} days" )->format( 'Y-m-d' ) ] = array(
				'date' => $start->modify( "+{$i} days" )->format( 'Y-m-d' ),
				'runs' => 0,
				'failed' => 0,
			);
		}
		$per_form = array();
		$failed_run_ids = array();
		$outages = array();
		$open    = array();
		$cur_form = null;
		foreach ( $rows as $r ) {
			$fid = (int) $r->form_id;
			if ( $cur_form !== $fid ) {
				$cur_form = $fid;
				$open[ $fid ] = null;
			}
			++$count[ $r->status ];
			$ts = (int) strtotime( $r->started_at . ' UTC' );
			$d  = ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( $tz )->format( 'Y-m-d' );
			if ( isset( $daily[ $d ] ) ) {
				++$daily[ $d ]['runs'];
				if ( 'failed' === $r->status ) {
					++$daily[ $d ]['failed'];
				}
			}
			$per_form[ $fid ] = $per_form[ $fid ] ?? array(
				'form_id' => $fid,
				'name' => null === $r->name ? __( 'Deleted form', 'inquiry-warden' ) : (string) $r->name,
				'runs' => 0,
				'failed' => 0,
			);
			++$per_form[ $fid ]['runs'];
			if ( 'failed' === $r->status ) {
				++$per_form[ $fid ]['failed'];
				$failed_run_ids[] = (int) $r->id;
				if ( null === $open[ $fid ] ) {
					$open[ $fid ] = array(
						'form_id' => $fid,
						'name' => $per_form[ $fid ]['name'],
						'start' => $ts,
						'runs' => 1,
					);
				} else {
					++$open[ $fid ]['runs'];
				}
			} elseif ( null !== $open[ $fid ] ) {
				$o         = $open[ $fid ];
				$outages[] = array(
					'form_id' => $fid,
					'name' => $o['name'],
					'started_at' => gmdate( 'Y-m-d\TH:i:s\Z', $o['start'] ),
					'ended_at' => gmdate( 'Y-m-d\TH:i:s\Z', $ts ),
					'duration_seconds' => $ts - $o['start'],
					'runs' => $o['runs'],
				);
				$open[ $fid ] = null;
			}
		}
		$still_open = 0;
		foreach ( $open as $fid => $o ) {
			if ( null !== $o ) {
				++$still_open;
				$outages[] = array(
					'form_id' => $fid,
					'name' => $o['name'],
					'started_at' => gmdate( 'Y-m-d\TH:i:s\Z', $o['start'] ),
					'ended_at' => null,
					'duration_seconds' => max( 0, time() - $o['start'] ),
					'runs' => $o['runs'],
				);
			}
		}
		usort( $outages, static fn( $a, $b ) => strcmp( $b['started_at'], $a['started_at'] ) );
		$closed = array_values( array_filter( $outages, static fn( $o ) => null !== $o['ended_at'] ) );

		$by_cat = array();
		$by_chk = array();
		if ( $failed_run_ids ) {
			$checks = Db::from( 'test_checks' )->select( 'check_key', 'title', 'status', 'message' )->where_in( 'run_id', array_map( 'intval', array_slice( $failed_run_ids, 0, 2000 ) ) )->where_in( 'status', array( 'fail', 'warn' ), 's' )->limit( self::MAX_CHECKS )->results();
			foreach ( $checks as $c ) {
				$cat = Categorizer::for_check( (string) $c->check_key, (string) $c->status, (string) $c->message ) ?? 'integration';
				$by_cat[ $cat ] = ( $by_cat[ $cat ] ?? 0 ) + 1;
				if ( 'fail' === $c->status ) {
					$k = $c->check_key;
					$by_chk[ $k ] = $by_chk[ $k ] ?? array(
						'key' => $k,
						'title' => (string) $c->title,
						'count' => 0,
					);
					++$by_chk[ $k ]['count'];
				}
			}
		}
		arsort( $by_cat );
		$cats = array();
		foreach ( $by_cat as $k => $n ) {
			$cats[] = array(
				'category' => $k,
				'label' => Categorizer::label( (string) $k ),
				'count' => $n,
			);
		}
		usort( $by_chk, static fn( $a, $b ) => $b['count'] <=> $a['count'] ?: strcmp( $a['key'], $b['key'] ) );
		$forms = array_values( $per_form );
		usort( $forms, static fn( $a, $b ) => $b['failed'] <=> $a['failed'] ?: $a['form_id'] <=> $b['form_id'] );
		$forms = array_map( static fn( $f ) => $f + array( 'rate_pct' => $f['runs'] ? (int) round( 100 * $f['failed'] / $f['runs'] ) : null ), array_slice( $forms, 0, 10 ) );

		$total = array_sum( $count );
		return array(
			'days'             => $days,
			'from'             => $start->format( 'Y-m-d' ),
			'to'               => $today->format( 'Y-m-d' ),
			'runs'             => $total,
			'failed'           => $count['failed'],
			'warning'          => $count['warning'],
			'passed'           => $count['passed'],
			'failure_rate_pct' => $total ? (int) round( 100 * $count['failed'] / $total ) : null,
			'previous_failed'  => $prev_failed,
			'daily'            => array_values( $daily ),
			'by_form'          => $forms,
			'by_category'      => $cats,
			'by_check'         => array_slice( array_values( $by_chk ), 0, 10 ),
			'outages'          => array(
				'count'            => count( $outages ),
				'open'             => $still_open,
				'mean_seconds'     => $closed ? (int) round( array_sum( array_column( $closed, 'duration_seconds' ) ) / count( $closed ) ) : null,
				'longest_seconds'  => $closed ? max( array_column( $closed, 'duration_seconds' ) ) : null,
				'list'             => array_slice( $outages, 0, 20 ),
			),
		);
	}
}
