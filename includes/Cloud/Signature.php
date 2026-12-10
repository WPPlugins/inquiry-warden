<?php
namespace InquiryWarden\Cloud;

defined( 'ABSPATH' ) || exit;

/**
 * Request signing used in both directions between site and cloud service.
 *
 * signature = hex( HMAC_SHA256( token, "{timestamp}.{nonce}.{METHOD}.{path}.{sha256(body)}" ) )
 * Headers: X-Inqw-Site, X-Inqw-Timestamp, X-Inqw-Nonce, X-Inqw-Signature.
 * Verification: constant-time compare, +/-300s window, nonce single-use (replay protection).
 */
final class Signature {

	public const WINDOW = 300;

	public static function sign( string $token, string $method, string $path, string $body, int $timestamp, string $nonce ): string {
		$base = $timestamp . '.' . $nonce . '.' . strtoupper( $method ) . '.' . $path . '.' . hash( 'sha256', $body );
		return hash_hmac( 'sha256', $base, $token );
	}

	/**
	 * @return array<string,string> headers for an outgoing request.
	 */
	public static function headers( string $site_id, string $token, string $method, string $path, string $body ): array {
		$ts    = time();
		$nonce = bin2hex( random_bytes( 12 ) );
		return array(
			'X-Inqw-Site'      => $site_id,
			'X-Inqw-Timestamp' => (string) $ts,
			'X-Inqw-Nonce'     => $nonce,
			'X-Inqw-Signature' => self::sign( $token, $method, $path, $body, $ts, $nonce ),
		);
	}

	/**
	 * @return true|string true if valid, otherwise a short machine reason.
	 */
	public static function verify( string $token, string $method, string $path, string $body, int $timestamp, string $nonce, string $signature ) {
		if ( abs( time() - $timestamp ) > self::WINDOW ) {
			return 'expired';
		}
		if ( ! preg_match( '/^[a-f0-9]{16,64}$/', $nonce ) ) {
			return 'bad_nonce';
		}
		$expected = self::sign( $token, $method, $path, $body, $timestamp, $nonce );
		if ( ! hash_equals( $expected, strtolower( $signature ) ) ) {
			return 'bad_signature';
		}
		$key = 'inqw_nonce_' . $nonce;
		if ( false !== get_transient( $key ) ) {
			return 'replayed';
		}
		set_transient( $key, 1, self::WINDOW * 2 );
		return true;
	}
}
