<?php
namespace InquiryWarden\Analytics;

use InquiryWarden\Database\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 58: trends and recovery of notification emails. Counts, categories and form names only.
 */
final class Email {

	/** @return array<string,mixed> */
	public static function build( int $days, ?int $form_id = null ): array {
		$days  = min( 365, max( 1, $days ) );
		$tz    = wp_timezone();
		$today = ( new \DateTimeImmutable( 'now', $tz ) )->setTime( 0, 0 );
		$start = $today->modify( '-' . ( $days - 1 ) . ' days' );
		$prev  = $start->modify( '-' . $days . ' days' );
		$from  = gmdate( 'Y-m-d H:i:s', $start->getTimestamp() );
		$pfrom = gmdate( 'Y-m-d H:i:s', $prev->getTimestamp() );
		// Mail events and alerts, narrowed to one form when asked.
		$events = static function () use ( $form_id ): \InquiryWarden\Database\QueryBuilder {
			$query = Db::from( 'mail_events', 'e' );
			return $form_id ? $query->where_eq( 'e.form_id', $form_id ) : $query;
		};
		$alerts = static function () use ( $form_id ): \InquiryWarden\Database\QueryBuilder {
			$query = Db::from( 'alerts', 'a' );
			return $form_id ? $query->where_eq( 'a.form_id', $form_id ) : $query;
		};

		$cnt = static function ( string $a, string $b ) use ( $events ): array {
			$o = array(
				'ok' => 0,
				'failed' => 0,
			);
			foreach ( $events()->select( 'e.status', 'COUNT(*) AS n' )->where( 'e.created_at >= %s', $a )->where( 'e.created_at < %s', $b )->group_by( 'e.status' )->results() as $r ) {
				$o[ 'failed' === $r->status ? 'failed' : 'ok' ] += (int) $r->n;
			}
			return $o;
		};
		$to    = gmdate( 'Y-m-d H:i:s', time() + 60 );
		$now   = $cnt( $from, $to );
		$old   = $cnt( $pfrom, $from );
		$rate  = static fn( array $c ): ?int => ( $c['ok'] + $c['failed'] ) ? (int) round( 100 * $c['failed'] / ( $c['ok'] + $c['failed'] ) ) : null;
		$r_now = $rate( $now );
		$r_old = $rate( $old );

		$daily = array();
		for ( $i = 0; $i < $days; $i++ ) {
			$d           = $start->modify( "+{$i} days" )->format( 'Y-m-d' );
			$daily[ $d ] = array(
				'date' => $d,
				'ok' => 0,
				'failed' => 0,
			);
		}
		foreach ( $events()->select( 'e.status', 'e.created_at' )->where( 'e.created_at >= %s', $from )->where( 'e.created_at < %s', $to )->limit( 20000 )->results() as $r ) {
			$d = ( new \DateTimeImmutable( '@' . (int) strtotime( $r->created_at . ' UTC' ) ) )->setTimezone( $tz )->format( 'Y-m-d' );
			if ( isset( $daily[ $d ] ) ) {
				++$daily[ $d ][ 'failed' === $r->status ? 'failed' : 'ok' ];
			}
		}

		$reason_now = array();
		foreach ( $events()->select( 'e.category', 'COUNT(*) AS n' )->where( "e.status = 'failed'" )->where( 'e.created_at >= %s', $from )->where( 'e.created_at < %s', $to )->group_by( 'e.category' )->results() as $r ) {
			$reason_now[ (string) $r->category ] = (int) $r->n;
		}
		$reason_old = array();
		foreach ( $events()->select( 'e.category', 'COUNT(*) AS n' )->where( "e.status = 'failed'" )->where( 'e.created_at >= %s', $pfrom )->where( 'e.created_at < %s', $from )->group_by( 'e.category' )->results() as $r ) {
			$reason_old[ (string) $r->category ] = (int) $r->n;
		}
		arsort( $reason_now );
		$reasons = array();
		foreach ( $reason_now as $cat => $n ) {
			$p         = $reason_old[ $cat ] ?? 0;
			$reasons[] = array(
				'category' => $cat,
				'label' => \InquiryWarden\Email\Report::label( $cat ),
				'count' => $n,
				'previous' => $p,
				'trend' => 0 === $p ? 'new' : ( $n > $p ? 'up' : ( $n < $p ? 'down' : 'same' ) ),
			);
		}

		$by_form = array();
		foreach ( $events()->select( 'e.form_id', 'f.name', "SUM(e.status = 'failed') AS bad", "SUM(e.status <> 'failed') AS good" )->join( 'LEFT', 'forms', 'f', 'f.id = e.form_id' )->where( 'e.created_at >= %s', $from )->where( 'e.created_at < %s', $to )->group_by( 'e.form_id', 'f.name' )->order_by( 'bad', 'DESC' )->order_by( 'e.form_id', 'ASC' )->limit( 10 )->results() as $r ) {
			$t         = (int) $r->bad + (int) $r->good;
			$by_form[] = array(
				'form_id' => (int) $r->form_id,
				'name' => null === $r->name ? __( 'Deleted form', 'inquiry-warden' ) : (string) $r->name,
				'ok' => (int) $r->good,
				'failed' => (int) $r->bad,
				'rate_pct' => $t ? (int) round( 100 * $r->bad / $t ) : null,
			);
		}

		$tests = array(
			'total' => 0,
			'accepted' => 0,
			'failed' => 0,
			'confirmed' => 0,
			'reasons' => array(),
		);
		$t     = Db::row( "SELECT COUNT(*) AS n, SUM(status = 'accepted') AS ok, SUM(confirmed_at IS NOT NULL) AS conf FROM {mail_tests} WHERE created_at >= %s AND created_at < %s", array( $from, $to ) );
		if ( $t ) {
			$tests['total']     = (int) $t->n;
			$tests['accepted']  = (int) $t->ok;
			$tests['failed']    = (int) $t->n - (int) $t->ok;
			$tests['confirmed'] = (int) $t->conf;
		}
		foreach ( (array) Db::results( "SELECT category, COUNT(*) AS n FROM {mail_tests} WHERE status <> 'accepted' AND created_at >= %s AND created_at < %s GROUP BY category ORDER BY n DESC", array( $from, $to ) ) as $r ) {
			$tests['reasons'][] = array(
				'category' => (string) $r->category,
				'label' => \InquiryWarden\Email\Report::label( (string) $r->category ),
				'count' => (int) $r->n,
			);
		}

		$list = array();
		foreach ( $alerts()->select( 'a.id', 'a.form_id', 'a.kind', 'a.severity', 'a.first_at', 'a.resolved_at', 'f.name' )->join( 'LEFT', 'forms', 'f', 'f.id = a.form_id' )->where_in( 'a.kind', array( 'email_missing', 'email_failing', 'email_handoff' ), 's' )->where( 'a.first_at >= %s', $from )->where( 'a.first_at < %s', $to )->order_by( 'a.first_at', 'DESC' )->order_by( 'a.id', 'DESC' )->limit( 200 )->results() as $r ) {
			$s      = (int) strtotime( $r->first_at . ' UTC' );
			$e      = $r->resolved_at ? (int) strtotime( $r->resolved_at . ' UTC' ) : null;
			$list[] = array(
				'alert_id' => (int) $r->id,
				'form_id' => (int) $r->form_id,
				'name' => null === $r->name ? __( 'Deleted form', 'inquiry-warden' ) : (string) $r->name,
				'kind' => (string) $r->kind,
				'severity' => (string) $r->severity,
				'started_at' => gmdate( 'Y-m-d\TH:i:s\Z', $s ),
				'resolved_at' => $e ? gmdate( 'Y-m-d\TH:i:s\Z', $e ) : null,
				'duration_seconds' => max( 0, ( $e ?? time() ) - $s ),
			);
		}
		$closed = array_values( array_filter( $list, static fn( $p ) => null !== $p['resolved_at'] ) );
		return array(
			'days'               => $days,
			'from'               => $start->format( 'Y-m-d' ),
			'to'                 => $today->format( 'Y-m-d' ),
			'handoffs'           => array(
				'total' => $now['ok'] + $now['failed'],
				'ok' => $now['ok'],
				'failed' => $now['failed'],
				'failure_rate_pct' => $r_now,
			),
			'previous'           => array(
				'total' => $old['ok'] + $old['failed'],
				'failed' => $old['failed'],
				'failure_rate_pct' => $r_old,
			),
			'rate_change_points' => ( null !== $r_now && null !== $r_old ) ? $r_now - $r_old : null,
			'daily'              => array_values( $daily ),
			'reasons'            => $reasons,
			'by_form'            => $by_form,
			'mail_tests'         => $tests,
			'problems'           => array(
				'count'           => count( $list ),
				'open'            => count( $list ) - count( $closed ),
				'mean_seconds'    => $closed ? (int) round( array_sum( array_column( $closed, 'duration_seconds' ) ) / count( $closed ) ) : null,
				'longest_seconds' => $closed ? max( array_column( $closed, 'duration_seconds' ) ) : null,
				'list'            => array_slice( $list, 0, 10 ),
			),
		);
	}
}
