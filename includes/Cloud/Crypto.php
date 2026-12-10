<?php
namespace InquiryWarden\Cloud;

defined( 'ABSPATH' ) || exit;

/**
 * Authenticated encryption for secrets at rest (cloud token).
 * Uses libsodium secretbox (bundled with PHP 7.2+). Key is derived from the
 * site's WordPress salts; if salts change the token must be re-paired.
 * Never used to hide code; only to avoid storing the token in plaintext.
 */
final class Crypto {

	public static function available(): bool {
		return function_exists( 'sodium_crypto_secretbox' );
	}

	private static function key(): string {
		return hash( 'sha256', wp_salt( 'auth' ) . '|inquiry-warden|secretbox', true );
	}

	/** @return string base64 payload, or '' if encryption is unavailable. */
	public static function encrypt( string $plain ): string {
		if ( ! self::available() ) {
			return '';
		}
		$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = sodium_crypto_secretbox( $plain, $nonce, self::key() );
		return base64_encode( $nonce . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary-safe transport of ciphertext, not obfuscation.
	}

	/** @return string|null plaintext, null if invalid/tampered. */
	public static function decrypt( string $payload ): ?string {
		if ( ! self::available() || '' === $payload ) {
			return null;
		}
		$raw = base64_decode( $payload, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decoding our own ciphertext.
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return null;
		}
		$nonce  = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$plain  = sodium_crypto_secretbox_open( $cipher, $nonce, self::key() );
		return false === $plain ? null : $plain;
	}
}
