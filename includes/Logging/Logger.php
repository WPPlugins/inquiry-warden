<?php
namespace InquiryWarden\Logging;

use InquiryWarden\Database\Db;
defined( 'ABSPATH' ) || exit;

/**
 * Structured logger writing to {prefix}inqw_logs.
 * Categories follow Feature 50: availability, rendering, javascript, ajax,
 * validation, captcha, wp_mail, smtp, dns, cloud, integration.
 * Context is redacted so sensitive values are never stored (Feature 49).
 */
final class Logger {

	public const LEVELS = array( 'debug', 'info', 'warning', 'error', 'critical' );

	private const SENSITIVE_KEYS = '/pass(word)?|secret|token|api[_-]?key|authorization|cookie|nonce|card|cvv|ssn/i';

	/**
	 * @param array<string,mixed> $context
	 */
	public static function log( string $level, string $message, array $context = array(), string $category = 'integration', string $source = '', ?int $form_id = null ): void {

		if ( 'auto' === $category ) {
			$category = \InquiryWarden\Diagnostics\Categorizer::classify( $message );
		}
		if ( ! in_array( $level, self::LEVELS, true ) ) {
			$level = 'info';
		}
		if ( 'debug' === $level && ! ( defined( 'WP_DEBUG' ) && WP_DEBUG ) ) {
			return;
		}

		Db::insert( 'logs', array(
			'level'        => $level,
			'category'     => substr( sanitize_key( $category ), 0, 30 ),
			'source'       => substr( sanitize_text_field( $source ), 0, 60 ),
			'message'      => wp_strip_all_tags( $message ),
			'context_json' => $context ? wp_json_encode( self::redact( $context ) ) : null,
			'form_id'      => $form_id,
			'created_at'   => current_time( 'mysql', true ),
		) );
	}

	public static function info( string $m, array $c = array(), string $cat = 'integration', string $src = '' ): void {
		self::log( 'info', $m, $c, $cat, $src );
	}

	public static function warning( string $m, array $c = array(), string $cat = 'integration', string $src = '' ): void {
		self::log( 'warning', $m, $c, $cat, $src );
	}

	public static function error( string $m, array $c = array(), string $cat = 'integration', string $src = '' ): void {
		self::log( 'error', $m, $c, $cat, $src );
	}

	/**
	 * Recursively replace values of sensitive keys.
	 *
	 * @param array<mixed> $data
	 * @return array<mixed>
	 */
	public static function redact( array $data ): array {
		foreach ( $data as $key => $value ) {
			if ( is_string( $key ) && preg_match( self::SENSITIVE_KEYS, $key ) ) {
				$data[ $key ] = '[redacted]';
			} elseif ( is_array( $value ) ) {
				$data[ $key ] = self::redact( $value );
			}
		}
		return $data;
	}
}
