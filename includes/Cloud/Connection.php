<?php
namespace InquiryWarden\Cloud;

defined( 'ABSPATH' ) || exit;

/**
 * Optional connection to the Inquiry Warden cloud service (opt-in, guideline 7).
 *
 * Nothing in this plugin contacts an external server unless an administrator
 * (1) enters a service endpoint, (2) pairs with a pairing code, and (3) ticks the
 * explicit consent box. Disconnect wipes the token locally.
 *
 * Data sent when pairing: site URL, random site id, plugin version, pairing code.
 * No submissions, no WordPress user data, no passwords are ever sent here.
 */
final class Connection {

	public const OPTION = 'inqw_cloud';

	/** @return array<string,mixed> */
	public static function state(): array {
		$s = get_option( self::OPTION, array() );
		return array_merge(
			array(
				'site_id'      => '',
				'endpoint'     => '',
				'token_enc'    => '',
				'connected'    => false,
				'consent_at'   => 0,
				'connected_at' => 0,
				'rotated_at'   => 0,
			),
			is_array( $s ) ? $s : array()
		);
	}

	private static function save( array $state ): void {
		update_option( self::OPTION, $state, false );
	}

	public static function site_id(): string {
		$s = self::state();
		if ( '' === $s['site_id'] ) {
			$s['site_id'] = wp_generate_uuid4();
			self::save( $s );
		}
		return $s['site_id'];
	}

	public static function is_connected(): bool {
		$s = self::state();
		return (bool) $s['connected'] && null !== self::token();
	}

	/** Decrypted token for signing. Never returned through REST. */
	public static function token(): ?string {
		return Crypto::decrypt( (string) self::state()['token_enc'] );
	}

	/** Safe-to-display state (no secrets). */
	public static function public_state(): array {
		$s = self::state();
		return array(
			'connected'    => self::is_connected(),
			'site_id'      => $s['site_id'],
			'endpoint'     => $s['endpoint'],
			'connected_at' => (int) $s['connected_at'],
			'rotated_at'   => (int) $s['rotated_at'],
			'encryption'   => Crypto::available(),
		);
	}

	/**
	 * Store a token received from the service after successful pairing.
	 * Separated from the network call so it is testable without a live service.
	 *
	 * @return true|\WP_Error
	 */
	public static function store_token( string $endpoint, string $token, bool $consent ) {
		if ( ! $consent ) {
			return new \WP_Error( 'inqw_consent_required', __( 'You must explicitly agree before connecting to the cloud service.', 'inquiry-warden' ) );
		}
		if ( ! Crypto::available() ) {
			return new \WP_Error( 'inqw_no_encryption', __( 'Secure storage is unavailable on this server (libsodium missing).', 'inquiry-warden' ) );
		}
		$endpoint = self::normalize_endpoint( $endpoint );
		if ( '' === $endpoint ) {
			return new \WP_Error( 'inqw_bad_endpoint', __( 'The service address must be a valid https URL.', 'inquiry-warden' ) );
		}
		if ( strlen( $token ) < 32 || strlen( $token ) > 256 ) {
			return new \WP_Error( 'inqw_bad_token', __( 'Invalid token received.', 'inquiry-warden' ) );
		}
		$s              = self::state();
		$s['endpoint']  = $endpoint;
		$s['token_enc'] = Crypto::encrypt( $token );
		$s['connected'] = true;
		$s['consent_at'] = $s['consent_at'] ?: time();
		$s['connected_at'] = time();
		if ( '' === $s['site_id'] ) {
			$s['site_id'] = wp_generate_uuid4();
		}
		self::save( $s );
		\InquiryWarden\Events\EventBus::emit( 'cloud.connected', array( 'site_id' => $s['site_id'] ) );
		return true;
	}

	/**
	 * Pair with the service using a one-time pairing code (explicit admin action).
	 * Uses wp_safe_remote_post (blocks private/loopback hosts).
	 *
	 * @return true|\WP_Error
	 */
	public static function pair( string $endpoint, string $pairing_code, bool $consent ) {
		if ( ! $consent ) {
			return new \WP_Error( 'inqw_consent_required', __( 'You must explicitly agree before connecting to the cloud service.', 'inquiry-warden' ) );
		}
		$endpoint = self::normalize_endpoint( $endpoint );
		if ( '' === $endpoint ) {
			return new \WP_Error( 'inqw_bad_endpoint', __( 'The service address must be a valid https URL.', 'inquiry-warden' ) );
		}
		$resp = wp_safe_remote_post(
			$endpoint . '/v1/sites/pair',
			array(
				'timeout'     => 15,
				'redirection' => 0,
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'body'        => wp_json_encode(
					array(
						'site_url'       => home_url(),
						'site_id'        => self::site_id(),
						'plugin_version' => INQW_VERSION,
						'pairing_code'   => $pairing_code,
					)
				),
			)
		);
		if ( is_wp_error( $resp ) ) {
			\InquiryWarden\Logging\Logger::warning( 'Cloud pairing request failed: ' . $resp->get_error_message(), array(), 'cloud', 'cloud_pair' );
			return new \WP_Error( 'inqw_pair_failed', __( 'Could not reach the service.', 'inquiry-warden' ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $resp );
		$body = json_decode( wp_remote_retrieve_body( $resp ), true );
		if ( 200 !== $code || ! is_array( $body ) || empty( $body['token'] ) ) {
			\InquiryWarden\Logging\Logger::warning( 'Cloud pairing rejected', array( 'status' => $code ), 'cloud', 'cloud_pair' );
			return new \WP_Error( 'inqw_pair_rejected', __( 'The service rejected the pairing code.', 'inquiry-warden' ) );
		}
		return self::store_token( $endpoint, (string) $body['token'], true );
	}

	/** Replace the stored token (rotation). Caller supplies the new token from the service. */
	public static function rotate_token( string $new_token ) {
		$s = self::state();
		if ( ! $s['connected'] ) {
			return new \WP_Error( 'inqw_not_connected', __( 'Not connected.', 'inquiry-warden' ) );
		}
		if ( strlen( $new_token ) < 32 || strlen( $new_token ) > 256 ) {
			return new \WP_Error( 'inqw_bad_token', __( 'Invalid token.', 'inquiry-warden' ) );
		}
		$s['token_enc'] = Crypto::encrypt( $new_token );
		$s['rotated_at'] = time();
		self::save( $s );
		\InquiryWarden\Events\EventBus::emit( 'cloud.token_rotated', array( 'site_id' => $s['site_id'] ) );
		return true;
	}

	/** Wipe credentials locally. Keeps site_id so re-pairing is stable. */
	public static function disconnect(): void {
		$s              = self::state();
		$s['token_enc'] = '';
		$s['connected'] = false;
		$s['endpoint']  = '';
		self::save( $s );
		\InquiryWarden\Events\EventBus::emit( 'cloud.disconnected', array( 'site_id' => $s['site_id'] ) );
	}

	/** https only, no credentials/query/fragment, no trailing slash. */
	public static function normalize_endpoint( string $url ): string {
		$url = trim( $url );
		$p   = wp_parse_url( $url );
		if ( ! $p || empty( $p['scheme'] ) || empty( $p['host'] ) || 'https' !== strtolower( $p['scheme'] ) ) {
			return '';
		}
		if ( isset( $p['user'] ) || isset( $p['pass'] ) || isset( $p['query'] ) || isset( $p['fragment'] ) ) {
			return '';
		}
		if ( ! wp_http_validate_url( $url ) ) {
			return '';
		}
		return untrailingslashit( 'https://' . strtolower( $p['host'] ) . ( isset( $p['port'] ) ? ':' . (int) $p['port'] : '' ) . ( $p['path'] ?? '' ) );
	}
}
