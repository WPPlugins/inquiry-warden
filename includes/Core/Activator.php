<?php
namespace InquiryWarden\Core;

defined( 'ABSPATH' ) || exit;

final class Activator {

	public static function activate(): void {
		\InquiryWarden\Database\Migrator::maybe_upgrade( true );
		\InquiryWarden\Permissions\Caps::install();
		update_option( 'inqw_activated_at', time(), false );
	}
}
