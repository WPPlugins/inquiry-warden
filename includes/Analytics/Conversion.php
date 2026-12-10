<?php
namespace InquiryWarden\Analytics;

use InquiryWarden\Database\Db;
use InquiryWarden\Tracking\Views;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 59: views (opt-in counter) against real submissions.
 */
final class Conversion {

	/** @return array<string,mixed> */
	public static function build( int $days, ?int $form_id = null ): array {
		$days  = min( 365, max( 1, $days ) );
		$tz    = wp_timezone();
		$today = ( new \DateTimeImmutable( 'now', $tz ) )->setTime( 0, 0 );
		$start = $today->modify( '-' . ( $days - 1 ) . ' days' );
		$prev  = $start->modify( '-' . $days . ' days' );
		$off   = $tz->getOffset( new \DateTimeImmutable( 'now', $tz ) );
		$d0    = $start->format( 'Y-m-d' );
		$d1    = $today->format( 'Y-m-d' );
		$p0    = $prev->format( 'Y-m-d' );
		$u0    = gmdate( 'Y-m-d H:i:s', $start->getTimestamp() );
		$up    = gmdate( 'Y-m-d H:i:s', $prev->getTimestamp() );
		$now   = gmdate( 'Y-m-d H:i:s' );
		$rate  = static fn( int $v, int $s ): ?float => $v > 0 ? round( 100 * $s / $v, 1 ) : null;
		// Views and real submissions, narrowed to one form when asked.
		$views_of = static function () use ( $form_id ): \InquiryWarden\Database\QueryBuilder {
			$query = Db::from( 'form_views' );
			return $form_id ? $query->where_eq( 'form_id', $form_id ) : $query;
		};
		$subs_of  = static function () use ( $form_id ): \InquiryWarden\Database\QueryBuilder {
			$query = Db::from( 'submissions' )->where( 'is_synthetic = 0' );
			return $form_id ? $query->where_eq( 'form_id', $form_id ) : $query;
		};

		$views  = (int) $views_of()->select( 'COALESCE(SUM(views),0)' )->where( 'day >= %s', $d0 )->where( 'day <= %s', $d1 )->var();
		$pviews = (int) $views_of()->select( 'COALESCE(SUM(views),0)' )->where( 'day >= %s', $p0 )->where( 'day < %s', $d0 )->var();
		$subs   = $subs_of()->where( 'submitted_at >= %s', $u0 )->where( 'submitted_at <= %s', $now )->count();
		$psubs  = $subs_of()->where( 'submitted_at >= %s', $up )->where( 'submitted_at < %s', $u0 )->count();
		$since = Db::var( 'SELECT MIN(day) FROM {form_views}' );

		$dv = array();
		foreach ( $views_of()->select( 'day', 'SUM(views) AS n' )->where( 'day >= %s', $d0 )->where( 'day <= %s', $d1 )->group_by( 'day' )->results() as $r ) {
			$dv[ $r->day ] = (int) $r->n;
		}
		$ds = array();
		foreach ( $subs_of()->select_raw( 'DATE(DATE_ADD(submitted_at, INTERVAL %d SECOND)) AS d', $off )->select( 'COUNT(*) AS n' )->where( 'submitted_at >= %s', $u0 )->where( 'submitted_at <= %s', $now )->group_by( 'd' )->results() as $r ) {
			$ds[ $r->d ] = (int) $r->n;
		}
		$vf_rows = $views_of()->select( 'form_id', 'SUM(views) AS n' )->where( 'day >= %s', $d0 )->where( 'day <= %s', $d1 )->group_by( 'form_id' )->results();
		$sf_rows = $subs_of()->select( 'form_id', 'COUNT(*) AS n' )->where( 'submitted_at >= %s', $u0 )->where( 'submitted_at <= %s', $now )->group_by( 'form_id' )->results();
		$names = array();
		foreach ( (array) Db::results( 'SELECT id, name FROM {forms}' ) as $r ) {
			$names[ (int) $r->id ] = (string) $r->name;
		}

		$daily = array();
		for ( $i = 0; $i < $days; $i++ ) {
			$d       = $start->modify( "+{$i} days" )->format( 'Y-m-d' );
			$daily[] = array(
				'date' => $d,
				'views' => $dv[ $d ] ?? 0,
				'submissions' => $ds[ $d ] ?? 0,
				'rate_pct' => $rate( $dv[ $d ] ?? 0, $ds[ $d ] ?? 0 ),
			);
		}
		$per = array();
		foreach ( $vf_rows as $r ) {
			$per[ (int) $r->form_id ]['views'] = (int) $r->n;
		}
		foreach ( $sf_rows as $r ) {
			$per[ (int) $r->form_id ]['subs'] = (int) $r->n;
		}
		$by_form = array();
		foreach ( $per as $fid => $x ) {
			$v         = $x['views'] ?? 0;
			$s         = $x['subs'] ?? 0;
			$by_form[] = array(
				'form_id' => $fid,
				'name' => $names[ $fid ] ?? __( 'Deleted form', 'inquiry-warden' ),
				'views' => $v,
				'submissions' => $s,
				'rate_pct' => $rate( $v, $s ),
			);
		}
		usort( $by_form, static fn( $a, $b ) => $b['views'] <=> $a['views'] ?: $a['form_id'] <=> $b['form_id'] );
		$r_now = $rate( $views, $subs );
		$r_old = $rate( $pviews, $psubs );
		return array(
			'enabled'            => Views::enabled(),
			'days'               => $days,
			'from'               => $d0,
			'to'                 => $d1,
			'views'              => $views,
			'submissions'        => $subs,
			'conversion_rate_pct' => $r_now,
			'previous'           => array(
				'views' => $pviews,
				'submissions' => $psubs,
				'conversion_rate_pct' => $r_old,
			),
			'rate_change_points' => ( null !== $r_now && null !== $r_old ) ? round( $r_now - $r_old, 1 ) : null,
			'incomplete'         => $subs > $views,
			'tracking_since'     => $since ? (string) $since : null,
			'daily'              => $daily,
			'by_form'            => array_slice( $by_form, 0, 10 ),
		);
	}
}
