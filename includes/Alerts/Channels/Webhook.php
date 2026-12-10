<?php
namespace InquiryWarden\Alerts\Channels;

use InquiryWarden\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 43: posts an alert to a webhook-style address (generic JSON, Slack-style, Discord).
 * One attempt, short timeout, no redirects, WordPress safe HTTP API. Payloads carry no visitor data.
 */
final class Webhook {

	public const TIMEOUT = 8;

	/**
	 * @param array<string,mixed> $channel id, type, name, url, secret.
	 * @param array<string,mixed> $alert   presented alert.
	 * @return array<string,mixed> {status ok|failed, reason?, http?}
	 */
	public static function send( array $channel, string $event, array $alert ): array {
		$text = self::text( $event, $alert );
		switch ( $channel['type'] ) {
			case 'slack':
				$payload = array( 'text' => $text );
				break;
			case 'discord':
				$payload = array( 'content' => mb_substr( $text, 0, 1900 ) );
				break;
			default:
				$payload = array(
					'event' => $event,
					'site'  => array(
						'name' => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
						'url' => home_url(),
					),
					'alert' => array(
						'id'          => (int) $alert['id'],
						'kind'        => (string) $alert['kind'],
						'severity'    => (string) $alert['severity'],
						'title'       => (string) $alert['title'],
						'message'     => (string) $alert['message'],
						'status'      => (string) ( $alert['status'] ?? 'open' ),
						'occurrences' => (int) ( $alert['occurrences'] ?? 1 ),
						'first_at'    => $alert['first_at'] ?? null,
						'resolved_at' => $alert['resolved_at'] ?? null,
						'duration_seconds' => $alert['duration_seconds'] ?? null,
						'form'        => array(
							'id' => (int) $alert['form_id'],
							'name' => (string) ( $alert['form_name'] ?? '' ),
						),
						'link'        => admin_url( 'admin.php?page=inquiry-warden&form=' . (int) $alert['form_id'] ),
					),
				);
		}
		$body    = (string) wp_json_encode( $payload );
		$headers = array(
			'Content-Type' => 'application/json; charset=utf-8',
			'User-Agent' => 'InquiryWarden/' . INQW_VERSION,
			'X-Inqw-Event' => $event,
		);
		if ( 'webhook' === $channel['type'] && '' !== (string) ( $channel['secret'] ?? '' ) ) {
			$headers['X-Inqw-Signature'] = 'sha256=' . hash_hmac( 'sha256', $body, (string) $channel['secret'] );
		}
		$args = array(
			'timeout' => self::TIMEOUT,
			'redirection' => 0,
			'headers' => $headers,
			'body' => $body,
			'blocking' => true,
		);
		$resp = apply_filters( 'inqw_allow_private_webhooks', false ) ? wp_remote_post( (string) $channel['url'], $args ) : wp_safe_remote_post( (string) $channel['url'], $args );
		if ( is_wp_error( $resp ) ) {
			$reason = self::classify( $resp->get_error_message() );
			Logger::warning( 'Alert channel failed: ' . $reason, array( 'channel' => (string) $channel['id'] ), 'integration', 'alert_channel' );
			return array(
				'status' => 'failed',
				'reason' => $reason,
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $resp );
		if ( $code >= 200 && $code < 300 ) {
			return array(
				'status' => 'ok',
				'http' => $code,
			);
		}
		Logger::warning( 'Alert channel answered HTTP ' . $code, array( 'channel' => (string) $channel['id'] ), 'integration', 'alert_channel' );
		return array(
			'status' => 'failed',
			'reason' => $code >= 300 && $code < 400 ? 'redirect' : 'http_' . $code,
			'http' => $code,
		);
	}

	/** Plain-language text used by chat channels. @param array<string,mixed> $alert */
	public static function text( string $event, array $alert ): string {
		$link = admin_url( 'admin.php?page=inquiry-warden&form=' . (int) $alert['form_id'] );
		if ( 'alert.resolved' === $event ) {
			/* translators: 1: form name, 2: earlier problem */
			return sprintf( __( '✅ Form "%1$s" is working again. (%2$s) %3$s', 'inquiry-warden' ), (string) ( $alert['form_name'] ?? '' ), (string) $alert['title'], $link );
		}
		$icon = 'critical' === $alert['severity'] ? '🚨' : ( 'info' === $alert['severity'] ? 'ℹ️' : '⚠️' );
		return $icon . ' ' . $alert['title'] . ' - ' . $alert['message'] . ' ' . $link;
	}

	private static function classify( string $msg ): string {
		$m = strtolower( $msg );
		if ( false !== strpos( $m, 'timed out' ) || false !== strpos( $m, 'timeout' ) ) {
			return 'timeout';
		}
		if ( false !== strpos( $m, 'resolve' ) || false !== strpos( $m, 'getaddrinfo' ) ) {
			return 'dns';
		}
		if ( false !== strpos( $m, 'ssl' ) || false !== strpos( $m, 'certificate' ) ) {
			return 'tls';
		}
		if ( false !== strpos( $m, 'not allowed' ) || false !== strpos( $m, 'invalid url' ) || false !== strpos( $m, 'a valid url' ) ) {
			return 'blocked_address';
		}
		return 'network';
	}
}
