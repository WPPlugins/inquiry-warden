<?php
namespace InquiryWarden\Analytics;

use InquiryWarden\Database\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 56: aggregate numbers about real submissions (never field values). Plugin test submissions are excluded.
 * Days, hours and weekdays use the website's time zone with its current UTC offset.
 */
final class Submissions {

	/** @return array<string,mixed> */
	public static function build( int $days, ?int $form_id = null ): array {
		$days  = min( 365, max( 1, $days ) );
		$tz    = wp_timezone();
		$off   = $tz->getOffset( new \DateTimeImmutable( 'now', $tz ) );
		$today = ( new \DateTimeImmutable( 'now', $tz ) )->setTime( 0, 0 );
		$start = $today->modify( '-' . ( $days - 1 ) . ' days' );
		$prev  = $start->modify( '-' . $days . ' days' );
		$utc   = static fn( \DateTimeImmutable $d ): string => gmdate( 'Y-m-d H:i:s', $d->getTimestamp() );
		$from  = $utc( $start );
		$to    = gmdate( 'Y-m-d H:i:s' );
		// Real submissions (not tests), narrowed to one form when asked.
		$subs_of = static function () use ( $form_id ): \InquiryWarden\Database\QueryBuilder {
			$query = Db::from( 'submissions', 's' )->where( 's.is_synthetic = 0' );
			return $form_id ? $query->where_eq( 's.form_id', $form_id ) : $query;
		};

		$total = $subs_of()->where( 's.submitted_at >= %s', $from )->where( 's.submitted_at <= %s', $to )->count();
		$prevn = $subs_of()->where( 's.submitted_at >= %s', $utc( $prev ) )->where( 's.submitted_at < %s', $from )->count();

		$by_day = array();
		foreach ( $subs_of()->select_raw( 'DATE(DATE_ADD(s.submitted_at, INTERVAL %d SECOND)) AS d', $off )->select( 'COUNT(*) AS n' )->where( 's.submitted_at >= %s', $from )->where( 's.submitted_at <= %s', $to )->group_by( 'd' )->results() as $r ) {
			$by_day[ $r->d ] = (int) $r->n;
		}
		$daily = array();
		for ( $i = 0; $i < $days; $i++ ) {
			$d       = $start->modify( "+{$i} days" )->format( 'Y-m-d' );
			$daily[] = array(
				'date' => $d,
				'count' => $by_day[ $d ] ?? 0,
			);
		}

		$hours = array_fill( 0, 24, 0 );
		foreach ( $subs_of()->select_raw( 'HOUR(DATE_ADD(s.submitted_at, INTERVAL %d SECOND)) AS h', $off )->select( 'COUNT(*) AS n' )->where( 's.submitted_at >= %s', $from )->where( 's.submitted_at <= %s', $to )->group_by( 'h' )->results() as $r ) {
			$hours[ (int) $r->h ] = (int) $r->n;
		}
		$wdays = array_fill( 0, 7, 0 );
		foreach ( $subs_of()->select_raw( 'DAYOFWEEK(DATE_ADD(s.submitted_at, INTERVAL %d SECOND)) - 1 AS w', $off )->select( 'COUNT(*) AS n' )->where( 's.submitted_at >= %s', $from )->where( 's.submitted_at <= %s', $to )->group_by( 'w' )->results() as $r ) {
			$wdays[ (int) $r->w ] = (int) $r->n;
		}

		$by_form = array();
		foreach ( $subs_of()->select( 's.form_id', 'f.name', 'COUNT(*) AS n' )->join( 'LEFT', 'forms', 'f', 'f.id = s.form_id' )->where( 's.submitted_at >= %s', $from )->where( 's.submitted_at <= %s', $to )->group_by( 's.form_id', 'f.name' )->order_by( 'n', 'DESC' )->order_by( 's.form_id', 'ASC' )->limit( 10 )->results() as $r ) {
			$by_form[] = array(
				'form_id' => (int) $r->form_id,
				'name' => null === $r->name ? __( 'Deleted form', 'inquiry-warden' ) : (string) $r->name,
				'count' => (int) $r->n,
				'share' => $total ? (int) round( 100 * $r->n / $total ) : 0,
			);
		}

		$status = array();
		foreach ( $subs_of()->select( 's.status', 'COUNT(*) AS n' )->where( 's.submitted_at >= %s', $from )->where( 's.submitted_at <= %s', $to )->group_by( 's.status' )->results() as $r ) {
			$status[ (string) $r->status ] = (int) $r->n;
		}
		$proc = array();
		foreach ( $subs_of()->select( 's.processing_status', 'COUNT(*) AS n' )->where( 's.submitted_at >= %s', $from )->where( 's.submitted_at <= %s', $to )->group_by( 's.processing_status' )->results() as $r ) {
			$proc[ (string) $r->processing_status ] = (int) $r->n;
		}

		$peak = $total ? array_search( max( $hours ), $hours, true ) : null;
		$best = null;
		foreach ( $daily as $d ) {
			if ( $d['count'] > 0 && ( null === $best || $d['count'] > $best['count'] ) ) {
				$best = $d;
			}
		}
		return array(
			'days'           => $days,
			'from'           => $start->format( 'Y-m-d' ),
			'to'             => $today->format( 'Y-m-d' ),
			'timezone'       => wp_timezone_string(),
			'total'          => $total,
			'previous_total' => $prevn,
			'change_pct'     => $prevn > 0 ? (int) round( 100 * ( $total - $prevn ) / $prevn ) : null,
			'avg_per_day'    => round( $total / $days, 1 ),
			'daily'          => $daily,
			'by_form'        => $by_form,
			'by_hour'        => array_values( $hours ),
			'by_weekday'     => array_values( $wdays ),
			'by_status'      => $status,
			'by_processing'  => $proc,
			'peak_hour'      => $peak,
			'busiest_day'    => $best,
		);
	}
}
