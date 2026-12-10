<?php
namespace InquiryWarden\Alerts\Channels;

use InquiryWarden\Cloud\Crypto;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 43: administrator-defined alert channels (webhook, Slack-style, Discord). Addresses are secrets:
 * stored encrypted, shown masked.
 */
final class Registry {

	public const OPTION = 'inqw_alert_channels';
	public const MAX    = 5;
	public const TYPES  = array( 'webhook', 'slack', 'discord' );

	/** @return array<int,array<string,mixed>> stored rows (addresses still encrypted) */
	private static function rows(): array {
		return array_values( array_filter( (array) get_option( self::OPTION, array() ), 'is_array' ) );
	}

	private static function save( array $rows ): void {
		update_option( self::OPTION, array_values( $rows ), false );
	}

	public static function mask( string $url ): string {
		$p = wp_parse_url( $url );
		return ( $p['scheme'] ?? 'https' ) . '://' . ( $p['host'] ?? '?' ) . '/…' . substr( preg_replace( '/[^A-Za-z0-9]/', '', $url ), -4 );
	}

	/** @return array<int,array<string,mixed>> safe view for the API */
	public static function all_public(): array {
		$out = array();
		foreach ( self::rows() as $r ) {
			$url   = (string) Crypto::decrypt( (string) ( $r['url_enc'] ?? '' ) );
			$out[] = array(
				'id' => (string) $r['id'],
				'type' => (string) $r['type'],
				'name' => (string) $r['name'],
				'address' => '' === $url ? '' : self::mask( $url ),
				'enabled' => ! empty( $r['enabled'] ),
				'created_at' => (string) ( $r['created_at'] ?? '' ),
			);
		}
		return $out;
	}

	/** @return array<int,array<string,mixed>> enabled channels with decrypted address and secret */
	public static function enabled(): array {
		$out = array();
		foreach ( self::rows() as $r ) {
			if ( empty( $r['enabled'] ) ) {
				continue;
			}
			$url = Crypto::decrypt( (string) ( $r['url_enc'] ?? '' ) );
			if ( null === $url || '' === $url ) {
				continue;
			}
			$out[] = array(
				'id' => (string) $r['id'],
				'type' => (string) $r['type'],
				'name' => (string) $r['name'],
				'url' => $url,
				'secret' => (string) Crypto::decrypt( (string) ( $r['secret_enc'] ?? '' ) ),
			);
		}
		return $out;
	}

	/** @return array<string,mixed>|null */
	public static function find( string $id ): ?array {
		foreach ( self::rows() as $r ) {
			if ( (string) $r['id'] === $id ) {
				$url = Crypto::decrypt( (string) ( $r['url_enc'] ?? '' ) );
				return array(
					'id' => $id,
					'type' => (string) $r['type'],
					'name' => (string) $r['name'],
					'url' => (string) $url,
					'secret' => (string) Crypto::decrypt( (string) ( $r['secret_enc'] ?? '' ) ),
					'enabled' => ! empty( $r['enabled'] ),
				);
			}
		}
		return null;
	}

	/** @return string|\WP_Error normalised address */
	public static function validate_url( string $url ) {
		$url    = trim( $url );
		$secure = 0 === stripos( $url, 'https://' ) || ( 0 === stripos( $url, 'http://' ) && apply_filters( 'inqw_allow_insecure_webhooks', false ) );
		if ( '' === $url || strlen( $url ) > 500 || ! $secure || ! filter_var( $url, FILTER_VALIDATE_URL ) || preg_match( '/[\s<>"\']/', $url ) ) {
			return new \WP_Error( 'inqw_bad_url', __( 'Enter a valid https:// address.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		$p = wp_parse_url( $url );
		if ( empty( $p['host'] ) || isset( $p['user'] ) || isset( $p['pass'] ) ) {
			return new \WP_Error( 'inqw_bad_url', __( 'Enter a valid https:// address without a user name or password.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		// Say so now when the address can only ever be a local one, instead of failing at the first delivery.
		// (Names that merely resolve to a private address are still refused when sending.)
		if ( ! apply_filters( 'inqw_allow_private_webhooks', false ) ) {
			$host = strtolower( trim( (string) $p['host'], '[]' ) );
			$is_ip = false !== filter_var( $host, FILTER_VALIDATE_IP );
			if ( 'localhost' === $host || ( $is_ip && false === filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) ) {
				return new \WP_Error( 'inqw_private_url', __( 'This address points to a private or local network and is not allowed. Use the public address of the service.', 'inquiry-warden' ), array( 'status' => 400 ) );
			}
		}
		return esc_url_raw( $url );
	}

	/** @return array<string,mixed>|\WP_Error the new channel (with the signing secret, shown once) */
	public static function add( string $type, string $name, string $url, bool $enabled = true ) {
		if ( ! Crypto::available() ) {
			return new \WP_Error( 'inqw_no_encryption', __( 'Secure storage is unavailable on this server (libsodium missing), so channels cannot be saved.', 'inquiry-warden' ), array( 'status' => 422 ) );
		}
		if ( ! in_array( $type, self::TYPES, true ) ) {
			return new \WP_Error( 'inqw_bad_type', __( 'Unknown channel type.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		$name = trim( sanitize_text_field( $name ) );
		if ( '' === $name || mb_strlen( $name ) > 60 ) {
			return new \WP_Error( 'inqw_bad_name', __( 'Give the channel a name of up to 60 characters.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		$u = self::validate_url( $url );
		if ( is_wp_error( $u ) ) {
			return $u;
		}
		$rows = self::rows();
		if ( count( $rows ) >= self::MAX ) {
			return new \WP_Error( 'inqw_channel_limit', __( 'At most 5 channels are allowed.', 'inquiry-warden' ), array( 'status' => 409 ) );
		}
		$id     = strtolower( wp_generate_password( 10, false ) );
		$secret = bin2hex( random_bytes( 16 ) );
		$rows[] = array(
			'id' => $id,
			'type' => $type,
			'name' => $name,
			'url_enc' => Crypto::encrypt( $u ),
			'secret_enc' => Crypto::encrypt( $secret ),
			'enabled' => $enabled,
			'created_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
		);
		self::save( $rows );
		return array(
			'id' => $id,
			'type' => $type,
			'name' => $name,
			'address' => self::mask( $u ),
			'enabled' => $enabled,
			'secret' => 'webhook' === $type ? $secret : null,
		);
	}

	/** @param array<string,mixed> $changes */
	public static function update( string $id, array $changes ): bool {
		$rows = self::rows();
		foreach ( $rows as $i => $r ) {
			if ( (string) $r['id'] === $id ) {
				if ( isset( $changes['enabled'] ) ) {
					$rows[ $i ]['enabled'] = (bool) $changes['enabled'];
				}
				if ( isset( $changes['name'] ) && '' !== trim( (string) $changes['name'] ) ) {
					$rows[ $i ]['name'] = mb_substr( trim( sanitize_text_field( (string) $changes['name'] ) ), 0, 60 );
				}
				self::save( $rows );
				return true;
			}
		}
		return false;
	}

	public static function remove( string $id ): bool {
		$rows = self::rows();
		$new  = array_values( array_filter( $rows, static fn( $r ) => (string) $r['id'] !== $id ) );
		if ( count( $new ) === count( $rows ) ) {
			return false;
		}
		self::save( $new );
		return true;
	}

	/**
	 * Send one alert to every enabled channel.
	 *
	 * @param array<string,mixed> $alert
	 * @return array<string,array<string,mixed>> results keyed by "ch_<id>"
	 */
	public static function dispatch( array $alert, string $event, ?array $only = null ): array {
		$out = array();
		foreach ( self::enabled() as $ch ) {
			if ( null !== $only && ! in_array( 'ch_' . $ch['id'], $only, true ) ) {
				continue;
			}
			$out[ 'ch_' . $ch['id'] ] = array_merge( array(
				'name' => $ch['name'],
				'type' => $ch['type'],
			), Webhook::send( $ch, $event, $alert ) );
		}
		return $out;
	}
}
