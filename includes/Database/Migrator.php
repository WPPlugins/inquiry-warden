<?php
namespace InquiryWarden\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Versioned, idempotent schema upgrades via dbDelta.
 */
final class Migrator {

	public const SCHEMA_VERSION = 13;
	public const OPTION         = 'inqw_db_version';

	public static function maybe_upgrade( bool $force = false ): void {
		$current = (int) get_option( self::OPTION, 0 );
		if ( ! $force && $current >= self::SCHEMA_VERSION ) {
			return;
		}

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		foreach ( Schema::statements() as $sql ) {
			dbDelta( $sql );
		}

		update_option( self::OPTION, self::SCHEMA_VERSION, false );
	}

	/**
	 * Tables that exist in the database for this plugin (used by tests / diagnostics).
	 *
	 * @return string[]
	 */
	public static function existing_tables(): array {
		return Db::existing_tables();
	}
}
