<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 *
 * Data is removed only when the administrator ticked "Delete all plugin data when the plugin is deleted"
 * (Settings -> Privacy). Otherwise submissions, logs and settings stay, so a reinstall keeps everything.
 *
 * @package InquiryWarden
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Remove every plugin table, option, transient, user meta, capability, scheduled hook and stored file of one site.
 */
function inqw_uninstall_site(): void {
	global $wpdb;

	$privacy = get_option( 'inqw_privacy', array() );
	if ( empty( $privacy['delete_on_uninstall'] ) ) {
		return;
	}

	wp_clear_scheduled_hook( 'inqw_queue_tick' );

	// Tables: every table named {prefix}inqw_*.
	$tables = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'inqw_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall clean-up.
	foreach ( $tables as $table ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall clean-up.
	}

	// Options and transients.
	$like = $wpdb->esc_like( 'inqw_' ) . '%';
	$rows = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", $like, $wpdb->esc_like( '_transient_inqw_' ) . '%', $wpdb->esc_like( '_transient_timeout_inqw_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall clean-up.
	foreach ( $rows as $name ) {
		delete_option( $name );
	}

	delete_metadata( 'user', 0, 'inqw_guide_progress', '', true );
	delete_metadata( 'user', 0, 'inqw_pro_note_dismissed', '', true );

	// Capabilities.
	$caps = array( 'inqw_view_submissions', 'inqw_manage_submissions', 'inqw_add_notes', 'inqw_export_data', 'inqw_import_data', 'inqw_delete_data', 'inqw_view_private_fields', 'inqw_view_monitoring', 'inqw_manage_monitoring', 'inqw_view_logs', 'inqw_manage_settings' );
	foreach ( wp_roles()->role_objects as $role ) {
		foreach ( $caps as $cap ) {
			$role->remove_cap( $cap );
		}
	}

	// Stored files (attachments, screenshots, temporary imports) under uploads/inquiry-warden/.
	$dir = trailingslashit( wp_upload_dir()['basedir'] ) . 'inquiry-warden/';
	if ( is_dir( $dir ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( WP_Filesystem() ) {
			global $wp_filesystem;
			$wp_filesystem->delete( $dir, true );
		}
	}
}

if ( is_multisite() ) {
	foreach ( get_sites( array(
		'fields' => 'ids',
		'number' => 0,
	) ) as $inqw_site_id ) {
		switch_to_blog( (int) $inqw_site_id );
		inqw_uninstall_site();
		restore_current_blog();
	}
} else {
	inqw_uninstall_site();
}
