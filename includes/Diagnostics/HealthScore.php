<?php
namespace InquiryWarden\Diagnostics;

use InquiryWarden\Database\Db;
use InquiryWarden\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 52: a 0-100 health score per form and for the site, built only from data the plugin already holds.
 * Components without data are left out and the score is scaled to what could be judged; it is never invented.
 */
final class HealthScore {

	public const CAP_WHEN_FAILED = 59;

	/**
	 * Pure scoring from already collected signals (also used by tests with controlled signals).
	 *
	 * @param array<string,mixed> $s latest_status (passed|warning|failed|null), latest_age_seconds (int|null), runs14 (int), good14 (int),
	 *                               email (ok|missing|failing|mail_off|unknown), alert_severities (string[])
	 * @return array<string,mixed>
	 */
	public static function score_from( array $s ): array {
		$parts = array();
		$add   = static function ( string $key, string $label, int $max, int $earned, string $status, string $detail ) use ( &$parts ): void {
			$parts[] = array( 'key' => $key, 'label' => $label, 'max' => $max, 'earned' => $earned, 'status' => $status, 'detail' => $detail );
		};

		$latest = $s['latest_status'] ?? null;
		if ( in_array( $latest, array( 'passed', 'warning', 'failed' ), true ) ) {
			$e = array( 'passed' => 35, 'warning' => 22, 'failed' => 0 )[ $latest ];
			$add( 'latest_test', __( 'Latest test', 'inquiry-warden' ), 35, $e, 'passed' === $latest ? 'good' : ( 'warning' === $latest ? 'warn' : 'bad' ),
				array( 'passed' => __( 'The latest test passed.', 'inquiry-warden' ), 'warning' => __( 'The latest test passed with warnings.', 'inquiry-warden' ), 'failed' => __( 'The latest test failed.', 'inquiry-warden' ) )[ $latest ] );
		}

		$runs = (int) ( $s['runs14'] ?? 0 );
		if ( $runs >= 3 ) {
			$good = min( $runs, (int) ( $s['good14'] ?? 0 ) );
			$e    = (int) round( 20 * $good / $runs );
			/* translators: 1: passed tests, 2: all tests */
			$add( 'reliability', __( 'Reliability (14 days)', 'inquiry-warden' ), 20, $e, $e >= 18 ? 'good' : ( $e >= 12 ? 'warn' : 'bad' ), sprintf( __( '%1$d of %2$d tests in the last 14 days passed.', 'inquiry-warden' ), $good, $runs ) );
		}

		$mail = (string) ( $s['email'] ?? 'unknown' );
		if ( in_array( $mail, array( 'ok', 'missing', 'failing', 'mail_off' ), true ) ) {
			$map = array(
				'ok'       => array( 25, 'good', __( 'Notification emails are being sent.', 'inquiry-warden' ) ),
				'missing'  => array( 5, 'warn', __( 'Some submissions have no notification email.', 'inquiry-warden' ) ),
				'failing'  => array( 0, 'bad', __( 'Notification emails are failing.', 'inquiry-warden' ) ),
				'mail_off' => array( 0, 'bad', __( 'Notification email is switched off in the form.', 'inquiry-warden' ) ),
			);
			$add( 'email', __( 'Email delivery', 'inquiry-warden' ), 25, $map[ $mail ][0], $map[ $mail ][1], $map[ $mail ][2] );
		}

		$sev = array_map( 'strval', (array) ( $s['alert_severities'] ?? array() ) );
		if ( ! $sev ) {
			$add( 'alerts', __( 'Open alerts', 'inquiry-warden' ), 10, 10, 'good', __( 'No open alerts.', 'inquiry-warden' ) );
		} elseif ( in_array( 'critical', $sev, true ) ) {
			/* translators: %d: number of open alerts */
			$add( 'alerts', __( 'Open alerts', 'inquiry-warden' ), 10, 0, 'bad', sprintf( _n( '%d open alert, including a critical one.', '%d open alerts, including a critical one.', count( $sev ), 'inquiry-warden' ), count( $sev ) ) );
		} else {
			/* translators: %d: number of open alerts */
			$add( 'alerts', __( 'Open alerts', 'inquiry-warden' ), 10, 5, 'warn', sprintf( _n( '%d open alert.', '%d open alerts.', count( $sev ), 'inquiry-warden' ), count( $sev ) ) );
		}

		$age = $s['latest_age_seconds'] ?? null;
		if ( null !== $age ) {
			$e = $age <= 2 * DAY_IN_SECONDS ? 10 : ( $age <= 7 * DAY_IN_SECONDS ? 5 : 0 );
			$add( 'freshness', __( 'Test freshness', 'inquiry-warden' ), 10, $e, 10 === $e ? 'good' : ( 5 === $e ? 'warn' : 'bad' ),
				10 === $e ? __( 'Tested within the last 2 days.', 'inquiry-warden' ) : ( 5 === $e ? __( 'Last tested more than 2 days ago.', 'inquiry-warden' ) : __( 'Last tested more than 7 days ago.', 'inquiry-warden' ) ) );
		}

		$out = array( 'score' => null, 'grade' => null, 'capped' => false, 'components' => $parts, 'reasons' => array() );
		if ( 'latest_test' !== ( $parts[0]['key'] ?? '' ) ) {
			return $out; // Not enough data: no judged latest test.
		}
		$max    = array_sum( array_column( $parts, 'max' ) );
		$earned = array_sum( array_column( $parts, 'earned' ) );
		$score  = (int) round( 100 * $earned / $max );
		if ( 'failed' === $latest && $score > self::CAP_WHEN_FAILED ) {
			$score         = self::CAP_WHEN_FAILED;
			$out['capped'] = true;
		}
		$out['score'] = $score;
		$out['grade'] = self::grade( $score );
		$lost         = array_filter( $parts, static fn( $p ) => $p['earned'] < $p['max'] );
		usort( $lost, static fn( $a, $b ) => ( $b['max'] - $b['earned'] ) <=> ( $a['max'] - $a['earned'] ) );
		$out['reasons'] = array_values( array_map( static fn( $p ) => $p['detail'], $lost ) );
		return $out;
	}

	public static function grade( int $score ): string {
		return $score >= 90 ? 'excellent' : ( $score >= 75 ? 'good' : ( $score >= 50 ? 'attention' : 'critical' ) );
	}

	/** @return array<string,mixed>|null null when the form does not exist */
	public static function for_form( int $form_id ): ?array {
		if ( ! Db::var( 'SELECT id FROM {forms} WHERE id = %d', array( $form_id ) ) ) {
			return null;
		}
		$runs = Schema::table( 'test_runs' );
		$last = Db::row( "SELECT status, finished_at FROM {test_runs} WHERE form_id = %d AND status IN ('passed','warning','failed') ORDER BY id DESC LIMIT 1", array( $form_id ) );
		$since = gmdate( 'Y-m-d H:i:s', time() - 14 * DAY_IN_SECONDS );
		$r14   = Db::row( "SELECT COUNT(*) AS n, SUM(status IN ('passed','warning')) AS good FROM {test_runs} WHERE form_id = %d AND status IN ('passed','warning','failed') AND started_at >= %s", array( $form_id, $since ) );
		$mail  = 'unknown';
		try {
			$mail = (string) \InquiryWarden\Email\FailureDetector::analyse( $form_id )['status'];
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		$sev = (array) Db::col( "SELECT severity FROM {alerts} WHERE form_id = %d AND status = 'open'", array( $form_id ) );
		$res   = self::score_from(
			array(
				'latest_status'      => $last ? $last->status : null,
				'latest_age_seconds' => $last && $last->finished_at ? max( 0, time() - (int) strtotime( $last->finished_at . ' UTC' ) ) : null,
				'runs14'             => (int) ( $r14->n ?? 0 ),
				'good14'             => (int) ( $r14->good ?? 0 ),
				'email'              => $mail,
				'alert_severities'   => $sev,
			)
		);
		return array( 'form_id' => $form_id ) + $res;
	}

	/** @return array<string,mixed> */
	public static function for_site(): array {
		$rows   = (array) Db::results( "SELECT id, name FROM {forms} WHERE status = 'active' ORDER BY id ASC LIMIT 200" );
		$scored = array();
		foreach ( $rows as $r ) {
			$h = self::for_form( (int) $r->id );
			if ( $h && null !== $h['score'] ) {
				$scored[] = array( 'form_id' => (int) $r->id, 'name' => (string) $r->name, 'score' => $h['score'], 'grade' => $h['grade'], 'reason' => $h['reasons'][0] ?? '' );
			}
		}
		usort( $scored, static fn( $a, $b ) => $a['score'] <=> $b['score'] ?: $a['form_id'] <=> $b['form_id'] );
		$avg = $scored ? (int) round( array_sum( array_column( $scored, 'score' ) ) / count( $scored ) ) : null;
		return array(
			'score'        => $avg,
			'grade'        => null === $avg ? null : self::grade( $avg ),
			'forms_scored' => count( $scored ),
			'forms_total'  => count( $rows ),
			'weakest'      => array_slice( $scored, 0, 5 ),
		);
	}
}
