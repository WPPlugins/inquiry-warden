<?php
namespace InquiryWarden\Alerts;

use InquiryWarden\Queue\Queue;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 48: quiet hours. One daily window in the site's time zone, on chosen days (a window that crosses
 * midnight belongs to the day it starts on). Non-critical alerts and recovery messages are held until it ends.
 */
final class Quiet implements \InquiryWarden\Core\Bootable {

	public const OPT = 'inqw_quiet_hours';
	public const JOB = 'alert_deferred';

	public static function init(): void {
		Queue::register_handler( self::JOB, array( self::class, 'run_deferred' ) );
	}

	/** @return array{enabled:bool,start:string,end:string,days:array<int,int>,critical_bypass:bool} */
	public static function settings(): array {
		$o = (array) get_option( self::OPT, array() );
		$d = array_values( array_unique( array_filter( array_map( 'intval', (array) ( $o['days'] ?? range( 0, 6 ) ) ), static fn( $x ) => $x >= 0 && $x <= 6 ) ) );
		return array(
			'enabled'         => ! empty( $o['enabled'] ),
			'start'           => preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', (string) ( $o['start'] ?? '' ) ) ? (string) $o['start'] : '22:00',
			'end'             => preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', (string) ( $o['end'] ?? '' ) ) ? (string) $o['end'] : '07:00',
			'days'            => $d ? $d : range( 0, 6 ),
			'critical_bypass' => ! isset( $o['critical_bypass'] ) || (bool) $o['critical_bypass'],
		);
	}

	/**
	 * @param array<string,mixed> $in
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function save( array $in ) {
		$cur = self::settings();
		$new = array(
			'enabled'         => array_key_exists( 'enabled', $in ) && null !== $in['enabled'] ? (bool) $in['enabled'] : $cur['enabled'],
			'start'           => (string) ( $in['start'] ?? $cur['start'] ),
			'end'             => (string) ( $in['end'] ?? $cur['end'] ),
			'days'            => isset( $in['days'] ) ? array_map( 'intval', (array) $in['days'] ) : $cur['days'],
			'critical_bypass' => array_key_exists( 'critical_bypass', $in ) && null !== $in['critical_bypass'] ? (bool) $in['critical_bypass'] : $cur['critical_bypass'],
		);
		$re = '/^([01]\d|2[0-3]):[0-5]\d$/';
		if ( ! preg_match( $re, $new['start'] ) || ! preg_match( $re, $new['end'] ) ) {
			return new \WP_Error( 'inqw_bad_time', __( 'Use times like 22:00 and 07:00.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		if ( $new['start'] === $new['end'] ) {
			return new \WP_Error( 'inqw_bad_window', __( 'Start and end must be different.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		$days = array_values( array_unique( $new['days'] ) );
		if ( ! $days || array_diff( $days, range( 0, 6 ) ) ) {
			return new \WP_Error( 'inqw_bad_days', __( 'Choose at least one day (0 = Sunday ... 6 = Saturday).', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		$new['days'] = $days;
		update_option( self::OPT, $new, false );
		return self::settings();
	}

	public static function now(): int {
		return (int) apply_filters( 'inqw_quiet_hours_now', time() );
	}

	/**
	 * @return int|null timestamp when the quiet window that contains $ts ends, null when $ts is not in quiet hours
	 */
	public static function window_end( ?int $ts = null ): ?int {
		$s = self::settings();
		if ( ! $s['enabled'] ) {
			return null;
		}
		$ts   = $ts ?? self::now();
		$tz   = wp_timezone();
		$day0 = ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( $tz )->setTime( 0, 0 );
		foreach ( array( 0, -1 ) as $off ) {
			$base = 0 === $off ? $day0 : $day0->modify( '-1 day' );
			if ( ! in_array( (int) $base->format( 'w' ), $s['days'], true ) ) {
				continue;
			}
			list( $sh, $sm ) = array_map( 'intval', explode( ':', $s['start'] ) );
			list( $eh, $em ) = array_map( 'intval', explode( ':', $s['end'] ) );
			$start = $base->setTime( $sh, $sm );
			$end   = $base->setTime( $eh, $em );
			if ( $end <= $start ) {
				$end = $end->modify( '+1 day' );
			}
			if ( $ts >= $start->getTimestamp() && $ts < $end->getTimestamp() ) {
				return $end->getTimestamp();
			}
		}
		return null;
	}

	public static function is_quiet( ?int $ts = null ): bool {
		return null !== self::window_end( $ts );
	}

	/** Should this alert be held now? @param array<string,mixed> $alert */
	public static function holds( array $alert ): ?int {
		$end = self::window_end();
		if ( null === $end ) {
			return null;
		}
		return ( 'critical' === $alert['severity'] && self::settings()['critical_bypass'] ) ? null : $end;
	}

	/** Critical work (escalation) pauses only when critical bypass is off. */
	public static function pauses_critical(): bool {
		return self::is_quiet() && ! self::settings()['critical_bypass'];
	}

	/** Schedule a one-time job for when the window ends. */
	public static function defer( int $alert_id, string $what, int $until ): void {
		Queue::enqueue( self::JOB, array(
			'alert_id' => $alert_id,
			'what' => $what,
		), 'quiet_' . $what . '_' . $alert_id . '_' . $until, max( 0, $until - time() ) + 5, 3 );
	}

	/** @param array<string,mixed> $payload */
	public static function run_deferred( array $payload ): void {
		$id   = (int) ( $payload['alert_id'] ?? 0 );
		$what = (string) ( $payload['what'] ?? '' );
		$a    = Alerts::get( $id );
		if ( ! $a ) {
			return;
		}
		if ( 'alert' === $what ) {
			if ( 'open' === $a['status'] ) {
				Alerts::deliver( $id );
			}
		} elseif ( 'recovery' === $what && 'resolved' === $a['status'] ) {
			$end = self::window_end();
			if ( null !== $end ) {
				self::defer( $id, 'recovery', $end );
				return;
			}
			Alerts::send_recovery( $id );
		}
	}
}
