<?php
namespace InquiryWarden\Privacy;

defined( 'ABSPATH' ) || exit;

/**
 * Privacy settings (option inqw_privacy). Defaults are the most protective.
 *
 *  ip_mode           off | anonymized | full        (default off)
 *  store_user_agent  bool                           (default false)
 *  mask_private      bool  mask private fields unless viewer has inqw_view_private_fields (default true)
 *  retention_days    int   0 = keep forever         (default 0)
 *  retention_keep_starred bool  starred submissions are never auto-deleted (default true)
 *  cloud_sync_data   bool  send submission content to the cloud service (default false, explicit opt-in)
 *  delete_on_uninstall bool                         (default false)
 */
final class Settings {

	public const OPTION = 'inqw_privacy';

	/** @return array<string,mixed> */
	public static function defaults(): array {
		return array(
			'ip_mode'             => 'off',
			'store_user_agent'    => false,
			'mask_private'        => true,
			'retention_days'      => 0,
			'retention_keep_starred' => true,
			'duplicate_window_minutes' => 10,
			'cloud_sync_data'     => false,
			'delete_on_uninstall' => false,
		);
	}

	/** @return array<string,mixed> */
	public static function get(): array {
		$stored = get_option( self::OPTION, array() );
		return self::sanitize( array_merge( self::defaults(), is_array( $stored ) ? $stored : array() ) );
	}

	/**
	 * @param array<string,mixed> $in
	 * @return array<string,mixed>
	 */
	public static function sanitize( array $in ): array {
		$d = self::defaults();
		return array(
			'ip_mode'             => in_array( $in['ip_mode'] ?? '', array( 'off', 'anonymized', 'full' ), true ) ? $in['ip_mode'] : $d['ip_mode'],
			'store_user_agent'    => ! empty( $in['store_user_agent'] ),
			'mask_private'        => array_key_exists( 'mask_private', $in ) ? (bool) $in['mask_private'] : $d['mask_private'],
			'retention_days'      => max( 0, min( 36500, (int) ( $in['retention_days'] ?? 0 ) ) ),
			'retention_keep_starred' => array_key_exists( 'retention_keep_starred', $in ) ? (bool) $in['retention_keep_starred'] : $d['retention_keep_starred'],
			'duplicate_window_minutes' => max( 1, min( 1440, (int) ( $in['duplicate_window_minutes'] ?? $d['duplicate_window_minutes'] ) ) ),
			'cloud_sync_data'     => ! empty( $in['cloud_sync_data'] ),
			'delete_on_uninstall' => ! empty( $in['delete_on_uninstall'] ),
		);
	}

	/**
	 * @param array<string,mixed> $in
	 */
	public static function save( array $in ): void {
		update_option( self::OPTION, self::sanitize( $in ), false );
	}
}
