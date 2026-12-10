<?php
namespace InquiryWarden\Alerts\Channels;

use InquiryWarden\Alerts\Alerts;
use InquiryWarden\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Alert email channel (uses wp_mail). Content: form name, problem, admin link. Never visitor data.
 */
final class Email {

	/**
	 * @param array<string,mixed> $alert presented alert.
	 * @return array<string,mixed> delivery result.
	 */
	public static function send_recovery( array $alert ): array {
		$secs = (int) ( $alert['duration_seconds'] ?? 0 );
		$dur  = $secs >= 3600 ? sprintf( /* translators: 1: hours, 2: minutes */ __( '%1$d hours %2$d minutes', 'inquiry-warden' ), intdiv( $secs, 3600 ), intdiv( $secs % 3600, 60 ) ) : sprintf( /* translators: %d: minutes */ __( '%d minutes', 'inquiry-warden' ), max( 1, intdiv( $secs, 60 ) ) );
		$title = sprintf( /* translators: %s: form name */ __( 'Form "%s" is working again', 'inquiry-warden' ), (string) $alert['form_name'] );
		$body  = $title . "\n\n" . sprintf( /* translators: 1: earlier problem, 2: duration */ __( 'The problem "%1$s" is over. It lasted about %2$s.', 'inquiry-warden' ), (string) $alert['title'], $dur ) . "\n"
			. sprintf( /* translators: %s: link */ __( 'Open Inquiry Warden: %s', 'inquiry-warden' ), admin_url( 'admin.php?page=inquiry-warden&form=' . (int) $alert['form_id'] ) ) . "\n";
		return self::deliver( '[' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . '] ' . $title, $body, (int) $alert['id'] );
	}

	/**
	 * @param array<string,mixed> $alert presented alert.
	 * @return array<string,mixed> delivery result.
	 */
	public static function send( array $alert ): array {
		$key   = 'inqw_alert_mail_' . gmdate( 'YmdH' );
		$count = (int) get_transient( $key );
		if ( $count >= Alerts::EMAIL_LIMIT ) {
			return array(
				'status' => 'skipped',
				'reason' => 'rate_limit',
			);
		}
		set_transient( $key, $count + 1, HOUR_IN_SECONDS );
		$subject = '[' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . '] ' . $alert['title'];
		$body    = $alert['title'] . "\n\n" . $alert['message'] . "\n\n"
			. sprintf( /* translators: %s: UTC time */ __( 'First seen: %s UTC', 'inquiry-warden' ), gmdate( 'Y-m-d H:i', (int) strtotime( (string) $alert['first_at'] ) ) ) . "\n"
			. sprintf( /* translators: %s: link */ __( 'Open Inquiry Warden: %s', 'inquiry-warden' ), admin_url( 'admin.php?page=inquiry-warden&form=' . (int) $alert['form_id'] ) ) . "\n";
		return self::deliver( $subject, $body, (int) $alert['id'], true );
	}

	/** @return array<string,mixed> */
	private static function deliver( string $subject, string $body, int $alert_id, bool $counted = false ): array {
		if ( ! $counted ) {
			$key   = 'inqw_alert_mail_' . gmdate( 'YmdH' );
			$count = (int) get_transient( $key );
			if ( $count >= Alerts::EMAIL_LIMIT ) {
				return array(
					'status' => 'skipped',
					'reason' => 'rate_limit',
				);
			}
			set_transient( $key, $count + 1, HOUR_IN_SECONDS );
		}
		$to  = Alerts::recipients();
		$err = '';
		$cb  = static function ( $e ) use ( &$err ): void {
			$err = $e instanceof \WP_Error ? mb_substr( sanitize_text_field( $e->get_error_message() ), 0, 300 ) : '';
		};
		add_action( 'wp_mail_failed', $cb );
		try {
			$ok = (bool) wp_mail( $to, $subject, $body );
		} catch ( \Throwable $e ) {
			$ok  = false;
			$err = mb_substr( $e->getMessage(), 0, 300 );
		} finally {
			remove_action( 'wp_mail_failed', $cb );
		}
		if ( ! $ok ) {
			Logger::warning( 'Alert email failed: ' . $err, array( 'alert' => $alert_id ), 'integration', 'alerts' );
			return array(
				'status' => 'failed',
				'error' => $err,
				'recipients' => count( $to ),
			);
		}
		return array(
			'status' => 'ok',
			'recipients' => count( $to ),
		);
	}
}
