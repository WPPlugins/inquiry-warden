<?php
namespace InquiryWarden\Alerts;

use InquiryWarden\Alerts\Channels\Registry;
use InquiryWarden\Database\Db;
use InquiryWarden\Events\EventBus;
use InquiryWarden\Logging\Logger;
use InquiryWarden\Queue\Queue;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 46: escalate critical alerts that nobody acknowledges.
 */
final class Escalation implements \InquiryWarden\Core\Bootable {

	public const JOB        = 'alert_escalate';
	public const OPT        = 'inqw_escalation';
	public const MAX_LEVEL  = 2;

	public static function init(): void {
		Queue::register_handler( self::JOB, array( self::class, 'run' ) );
		add_action( 'init', array( self::class, 'maybe_schedule' ), 43 );
	}

	/** One job per five-minute bucket (idempotent key). */
	public static function maybe_schedule(): void {
		if ( self::settings()['enabled'] ) {
			Queue::enqueue( self::JOB, array(), 'escalate_' . gmdate( 'YmdHi', (int) ( floor( time() / 300 ) * 300 ) ), 0, 1 );
		}
	}

	/** @return array{enabled:bool,level1_minutes:int,level2_minutes:int,recipients:array<int,string>} */
	public static function settings(): array {
		$o  = (array) get_option( self::OPT, array() );
		$l1 = max( 5, min( 1440, (int) ( $o['level1_minutes'] ?? 30 ) ) );
		$l2 = max( $l1 + 5, min( 2880, (int) ( $o['level2_minutes'] ?? 120 ) ) );
		$rc = array_values( array_filter( array_map( 'sanitize_email', (array) ( $o['recipients'] ?? array() ) ), 'is_email' ) );
		return array(
			'enabled' => ! empty( $o['enabled'] ),
			'level1_minutes' => $l1,
			'level2_minutes' => $l2,
			'recipients' => $rc,
		);
	}

	/** @return array<int,string> */
	public static function recipients(): array {
		$r = self::settings()['recipients'];
		return $r ? $r : array_filter( array( (string) get_option( 'admin_email' ) ), 'is_email' );
	}

	/**
	 * @param array<string,mixed> $in
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function save( array $in ) {
		$cur = self::settings();
		$new = array(
			'enabled'        => array_key_exists( 'enabled', $in ) && null !== $in['enabled'] ? (bool) $in['enabled'] : $cur['enabled'],
			'level1_minutes' => isset( $in['level1_minutes'] ) ? (int) $in['level1_minutes'] : $cur['level1_minutes'],
			'level2_minutes' => isset( $in['level2_minutes'] ) ? (int) $in['level2_minutes'] : $cur['level2_minutes'],
			'recipients'     => $cur['recipients'],
		);
		if ( $new['level1_minutes'] < 5 || $new['level1_minutes'] > 1440 || $new['level2_minutes'] < 10 || $new['level2_minutes'] > 2880 ) {
			return new \WP_Error( 'inqw_bad_delay', __( 'Level 1 must be 5-1440 minutes and level 2 must be 10-2880 minutes.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		if ( $new['level2_minutes'] <= $new['level1_minutes'] ) {
			return new \WP_Error( 'inqw_bad_delay', __( 'Level 2 must be later than level 1.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		if ( isset( $in['recipients'] ) ) {
			$list = Alerts::sanitize_recipients( $in['recipients'] );
			if ( is_wp_error( $list ) ) {
				return $list;
			}
			$new['recipients'] = $list;
		}
		update_option( self::OPT, $new, false );
		return self::settings();
	}

	/** Escalate every due alert; returns the number of escalations sent. */
	public static function run( array $payload = array() ): int {
		$s = self::settings();
		if ( ! $s['enabled'] || Quiet::pauses_critical() ) {
			return 0;
		}
		$now  = time();
		$n    = 0;
		$rows = Db::results( "SELECT id, first_at, escalation_level FROM {alerts} WHERE status = 'open' AND severity = 'critical' AND acknowledged_at IS NULL AND escalation_level < %d ORDER BY id ASC LIMIT 200", array( (int) self::MAX_LEVEL ) );
		foreach ( $rows as $r ) {
			$age   = (int) floor( ( $now - (int) strtotime( $r->first_at . ' UTC' ) ) / 60 );
			$level = (int) $r->escalation_level;
			$due   = 0 === $level ? $age >= $s['level1_minutes'] : $age >= $s['level2_minutes'];
			if ( ! $due ) {
				continue;
			}
			$new = $level + 1;
			// Advance first so a failing delivery cannot cause the same level to be sent again.
			$ok = Db::run( "UPDATE {alerts} SET escalation_level = %d, escalated_at = %s WHERE id = %d AND escalation_level = %d AND status = 'open' AND acknowledged_at IS NULL", array( $new, gmdate( 'Y-m-d H:i:s' ), (int) $r->id, $level ) );
			if ( ! $ok ) {
				continue;
			}
			$alert = Alerts::get( (int) $r->id );
			if ( $alert ) {
				Alerts::log_event( (int) $r->id, 'escalated', sprintf( /* translators: 1: level, 2: minutes */ __( 'Level %1$d after %2$d minutes without acknowledgement', 'inquiry-warden' ), $new, $age ) );
				self::notify( $alert, $new, $age );
				EventBus::emit( 'alert.escalated', array(
					'alert_id' => (int) $r->id,
					'form_id' => $alert['form_id'],
					'level' => $new,
					'minutes_open' => $age,
				) );
				++$n;
			}
		}
		return $n;
	}

	/** @param array<string,mixed> $alert */
	private static function notify( array $alert, int $level, int $minutes ): void {
		$title = sprintf( /* translators: 1: level, 2: alert title */ __( 'ESCALATION %1$d: %2$s', 'inquiry-warden' ), $level, (string) $alert['title'] );
		$body  = $title . "\n\n" . sprintf( /* translators: %d: minutes */ __( 'This alert has been open for %d minutes and nobody has acknowledged it.', 'inquiry-warden' ), $minutes ) . "\n\n" . (string) $alert['message'] . "\n\n"
			. ( $alert['assigned_name'] ? sprintf( /* translators: %s: user */ __( 'Assigned to: %s', 'inquiry-warden' ), (string) $alert['assigned_name'] ) . "\n" : '' )
			. sprintf( /* translators: %s: link */ __( 'Open Inquiry Warden: %s', 'inquiry-warden' ), admin_url( 'admin.php?page=inquiry-warden-alerts' ) ) . "\n";
		$err = '';
		$cb  = static function ( $e ) use ( &$err ): void {
			$err = $e instanceof \WP_Error ? mb_substr( sanitize_text_field( $e->get_error_message() ), 0, 200 ) : '';
		};
		add_action( 'wp_mail_failed', $cb );
		try {
			$ok = (bool) wp_mail( self::recipients(), '[' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . '] ' . $title, $body );
		} catch ( \Throwable $e ) {
			$ok  = false;
			$err = mb_substr( $e->getMessage(), 0, 200 );
		} finally {
			remove_action( 'wp_mail_failed', $cb );
		}
		if ( ! $ok ) {
			Logger::warning( 'Escalation email failed: ' . $err, array( 'alert' => (int) $alert['id'] ), 'integration', 'escalation' );
		}
		$alert['title']   = $title;
		$alert['message'] = sprintf( /* translators: %d: minutes */ __( 'Open for %d minutes without acknowledgement. ', 'inquiry-warden' ), $minutes ) . $alert['message'];
		Registry::dispatch( $alert, 'alert.escalated' );
	}
}
