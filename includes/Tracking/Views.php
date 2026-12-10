<?php
namespace InquiryWarden\Tracking;

use InquiryWarden\Database\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 59: anonymous form view counting (opt-in). Only a per-form per-day counter is stored.
 * A salted hash of the visitor is kept in a transient for 30 minutes to count a visitor once; it is never written to a table.
 */
final class Views {

	public const OPT      = 'inqw_conversion_tracking';
	public const WINDOW   = 1800;
	public const KEEP_DAYS = 400;
	private const BOT     = '/bot|crawl|spider|slurp|headless|phantom|lighthouse|monitor|preview|python|curl|wget|java\/|httpclient|facebookexternalhit|archiver|scanner/i';

	public static function enabled(): bool {
		return (bool) get_option( self::OPT, 0 );
	}

	public static function set_enabled( bool $on ): void {
		update_option( self::OPT, $on ? 1 : 0, false );
	}

	public static function is_bot( string $ua ): bool {
		return '' === trim( $ua ) || (bool) preg_match( self::BOT, $ua );
	}

	/**
	 * @param array<string,string> $server request headers/server values: ua, ip, dnt, gpc
	 */
	public static function record( int $form_id, array $server ): bool {
		if ( ! self::enabled() || $form_id < 1 ) {
			return false;
		}
		if ( '1' === ( $server['dnt'] ?? '' ) || '1' === ( $server['gpc'] ?? '' ) || self::is_bot( (string) ( $server['ua'] ?? '' ) ) ) {
			return false;
		}
		if ( ! Db::var( "SELECT id FROM {forms} WHERE id = %d AND status = 'active'", array( $form_id ) ) ) {
			return false;
		}
		// One visitor, one form, one count per window. The key is a salted hash of today's visitor; the day salt makes it useless tomorrow.
		$key = 'inqw_vw_' . substr( hash_hmac( 'sha256', $form_id . '|' . ( $server['ip'] ?? '' ) . '|' . ( $server['ua'] ?? '' ), wp_salt( 'auth' ) . gmdate( 'Y-m-d' ) ), 0, 32 );
		if ( false !== get_transient( $key ) ) {
			return false;
		}
		set_transient( $key, 1, self::WINDOW );
		Db::run( 'INSERT INTO {form_views} (form_id, day, views) VALUES (%d, %s, 1) ON DUPLICATE KEY UPDATE views = views + 1', array( $form_id, ( new \DateTimeImmutable( 'now', wp_timezone() ) )->format( 'Y-m-d' ) ) );
		return true;
	}

	public static function prune(): int {
		return (int) Db::run( 'DELETE FROM {form_views} WHERE day < %s', array( gmdate( 'Y-m-d', time() - self::KEEP_DAYS * DAY_IN_SECONDS ) ) );
	}
}
