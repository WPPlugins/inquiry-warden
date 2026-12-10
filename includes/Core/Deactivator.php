<?php
namespace InquiryWarden\Core;

defined( 'ABSPATH' ) || exit;

final class Deactivator {

	/**
	 * Deactivation keeps all data (never silently lose submissions).
	 * Only scheduled hooks are cleared.
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( 'inqw_queue_tick' );
	}
}
