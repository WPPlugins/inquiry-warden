<?php
/**
 * Plugin Name:       Inquiry Warden
 * Plugin URI:        https://inquirywarden.com
 * Description:       Check that your contact forms are still on the page and complete, and get an alert when one breaks.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      8.1
 * Author:            Dolytro
 * License:           GPL-2.0-or-later
 * Text Domain:       inquiry-warden
 * Domain Path:       /languages
 *
 * @package InquiryWarden
 */

defined( 'ABSPATH' ) || exit;

define( 'INQW_VERSION', '1.0.0' );
define( 'INQW_FILE', __FILE__ );
define( 'INQW_DIR', plugin_dir_path( __FILE__ ) );
define( 'INQW_URL', plugin_dir_url( __FILE__ ) );
define( 'INQW_MIN_PHP', '8.1' );

if ( version_compare( PHP_VERSION, INQW_MIN_PHP, '<' ) ) {
	add_action(
		'admin_notices',
		static function () {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html( sprintf( 'Inquiry Warden requires PHP %s or higher.', INQW_MIN_PHP ) )
			);
		}
	);
	return;
}

require_once INQW_DIR . 'includes/Core/Autoloader.php';
\InquiryWarden\Core\Autoloader::register( 'InquiryWarden\\', INQW_DIR . 'includes/' );

register_activation_hook( INQW_FILE, array( \InquiryWarden\Core\Activator::class, 'activate' ) );
register_deactivation_hook( INQW_FILE, array( \InquiryWarden\Core\Deactivator::class, 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		\InquiryWarden\Core\Plugin::instance()->boot();
	}
);
