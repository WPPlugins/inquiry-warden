<?php
namespace InquiryWarden\Analytics;

use InquiryWarden\Database\Db;
use InquiryWarden\Testing\Availability;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 60: speed measured by the plugin's own tests (not real visitors).
 */
final class Performance {

	private const MAX_ROWS = 20000;

	/** @return array<string,string> check key => measure key */
	private const MEASURES = array(
		'page_availability'  => 'page_response',
		'browser_page_load'  => 'page_load',
		'browser_ajax_submit' => 'form_request',
	);

	/** @param int[] $v ascending */
	private static function median( array $v ): ?int {
		$n = count( $v );
		if ( ! $n ) {
			return null;
		}
		return 1 === $n % 2 ? $v[ intdiv( $n, 2 ) ] : (int) round( ( $v[ $n / 2 - 1 ] + $v[ $n / 2 ] ) / 2 );
	}

	/** @param int[] $v ascending, nearest rank */
	private static function p95( array $v ): ?int {
		$n = count( $v );
		return $n ? $v[ (int) ceil( 0.95 * $n ) - 1 ] : null;
	}

	/** @return array<string,string> */
	public static function labels(): array {
		return array(
			'page_response' => __( 'Page response (server)', 'inquiry-warden' ),
			'page_load'     => __( 'Page load (real browser)', 'inquiry-warden' ),
			'form_request'  => __( 'Form request (background)', 'inquiry-warden' ),
		);
	}

	private static function page( ?string $u ): string {
		$p = wp_parse_url( (string) $u );
		return $p && ! empty( $p['host'] ) ? $p['host'] . ( $p['path'] ?? '' ) : '';
	}

	/** @return array<string,mixed> */
	public static function build( int $days, ?int $form_id = null ): array {
		$days  = min( 365, max( 1, $days ) );
		$tz    = wp_timezone();
		$today = ( new \DateTimeImmutable( 'now', $tz ) )->setTime( 0, 0 );
		$start = $today->modify( '-' . ( $days - 1 ) . ' days' );
		$prev  = $start->modify( '-' . $days . ' days' );
		$from  = gmdate( 'Y-m-d H:i:s', $start->getTimestamp() );
		$pfrom = gmdate( 'Y-m-d H:i:s', $prev->getTimestamp() );
		$query = Db::from( 'test_checks', 'c' )
			->select( 'c.check_key', 'c.location_url', 'c.duration_ms', 'r.form_id', 'r.started_at', 'f.name' )
			->join( 'INNER', 'test_runs', 'r', 'r.id = c.run_id' )
			->join( 'LEFT', 'forms', 'f', 'f.id = r.form_id' )
			->where_in( 'c.check_key', array_keys( self::MEASURES ), 's' )
			->where_in( 'c.status', array( 'pass', 'warn', 'fail' ), 's' )
			->where( 'c.duration_ms > 0' )
			->where_in( 'r.status', array( 'passed', 'warning', 'failed' ), 's' )
			->where( 'r.started_at >= %s', $pfrom );
		if ( $form_id ) {
			$query->where_eq( 'r.form_id', $form_id );
		}
		$rows = $query->order_by( 'r.started_at', 'ASC' )->limit( self::MAX_ROWS )->results();

		$cur   = array();
		$old   = array();
		$day   = array();
		$pages = array();
		$forms = array();
		$labels = self::labels();
		foreach ( array_keys( $labels ) as $m ) {
			$cur[ $m ] = array();
			$old[ $m ] = array();
			$day[ $m ] = array();
		}
		for ( $i = 0; $i < $days; $i++ ) {
			$d = $start->modify( "+{$i} days" )->format( 'Y-m-d' );
			foreach ( array_keys( $labels ) as $m ) {
				$day[ $m ][ $d ] = array();
			}
		}
		foreach ( $rows as $r ) {
			$m  = self::MEASURES[ $r->check_key ];
			$ms = (int) $r->duration_ms;
			if ( $r->started_at < $from ) {
				$old[ $m ][] = $ms;
				continue;
			}
			$cur[ $m ][] = $ms;
			$d = ( new \DateTimeImmutable( '@' . (int) strtotime( $r->started_at . ' UTC' ) ) )->setTimezone( $tz )->format( 'Y-m-d' );
			if ( isset( $day[ $m ][ $d ] ) ) {
				$day[ $m ][ $d ][] = $ms;
			}
			if ( 'form_request' !== $m ) {
				$pg = self::page( $r->location_url );
				if ( '' !== $pg ) {
					$pages[ $pg ][] = $ms;
				}
				$fid = (int) $r->form_id;
				$forms[ $fid ]['name'] = null === $r->name ? __( 'Deleted form', 'inquiry-warden' ) : (string) $r->name;
				$forms[ $fid ]['v'][]  = $ms;
			}
		}
		$avg = static fn( array $v ): ?int => $v ? (int) round( array_sum( $v ) / count( $v ) ) : null;
		$measures = array();
		foreach ( $labels as $m => $label ) {
			$v = $cur[ $m ];
			sort( $v );
			$pa = $avg( $old[ $m ] );
			$a  = $avg( $v );
			$slow = count( array_filter( $v, static fn( $x ) => $x >= Availability::SLOW_MS ) );
			$measures[] = array(
				'key'             => $m,
				'label'           => $label,
				'samples'         => count( $v ),
				'avg_ms'          => $a,
				'median_ms'       => self::median( $v ),
				'p95_ms'          => self::p95( $v ),
				'max_ms'          => $v ? max( $v ) : null,
				'slow_pct'        => $v ? (int) round( 100 * $slow / count( $v ) ) : null,
				'previous_avg_ms' => $pa,
				'change_pct'      => ( null !== $a && null !== $pa && $pa > 0 ) ? (int) round( 100 * ( $a - $pa ) / $pa ) : null,
			);
		}
		$daily = array();
		foreach ( $day as $m => $dates ) {
			foreach ( $dates as $d => $v ) {
				$daily[ $m ][] = array(
					'date' => $d,
					'avg_ms' => $avg( $v ),
					'samples' => count( $v ),
				);
			}
		}
		$pg = array();
		foreach ( $pages as $page => $v ) {
			sort( $v );
			$pg[] = array(
				'page' => $page,
				'samples' => count( $v ),
				'avg_ms' => $avg( $v ),
				'p95_ms' => self::p95( $v ),
				'max_ms' => max( $v ),
				'slow_pct' => (int) round( 100 * count( array_filter( $v, static fn( $x ) => $x >= Availability::SLOW_MS ) ) / count( $v ) ),
			);
		}
		usort( $pg, static fn( $a, $b ) => $b['avg_ms'] <=> $a['avg_ms'] ?: strcmp( $a['page'], $b['page'] ) );
		$fm = array();
		foreach ( $forms as $fid => $x ) {
			$v = $x['v'];
			sort( $v );
			$fm[] = array(
				'form_id' => $fid,
				'name' => $x['name'],
				'samples' => count( $v ),
				'avg_ms' => $avg( $v ),
				'p95_ms' => self::p95( $v ),
			);
		}
		usort( $fm, static fn( $a, $b ) => $b['avg_ms'] <=> $a['avg_ms'] ?: $a['form_id'] <=> $b['form_id'] );
		return array(
			'days'          => $days,
			'from'          => $start->format( 'Y-m-d' ),
			'to'            => $today->format( 'Y-m-d' ),
			'slow_ms'       => Availability::SLOW_MS,
			'measures'      => $measures,
			'daily'         => $daily,
			'slowest_pages' => array_slice( $pg, 0, 10 ),
			'by_form'       => array_slice( $fm, 0, 10 ),
		);
	}
}
