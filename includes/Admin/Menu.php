<?php
namespace InquiryWarden\Admin;

use InquiryWarden\Permissions\Caps;

defined( 'ABSPATH' ) || exit;

/**
 * Admin menu and screen asset loading. Assets load only on this plugin's screens.
 */
final class Menu implements \InquiryWarden\Core\Bootable {

	public const SLUG       = 'inquiry-warden';
	public const OVERVIEW_SLUG = 'inquiry-warden-overview';
	public const ALERTS_SLUG   = 'inquiry-warden-alerts';
	public const INBOX_SLUG    = 'inquiry-warden-inbox';
	public const SETTINGS_SLUG = 'inquiry-warden-settings';
	public const RECOVERY_SLUG = 'inquiry-warden-recovery';
	public const LOGS_SLUG     = 'inquiry-warden-logs';
	public const GUIDE_SLUG    = 'inquiry-warden-guide';
	public const ANALYTICS_SLUG = 'inquiry-warden-analytics';

	/** @var string|false */
	private static $forms_hook = false;

	/** @var string|false */
	private static $overview_hook = false;

	/** @var string|false */
	private static $alerts_hook = false;

	/** @var string|false */
	private static $inbox_hook = false;

	/** @var string|false */
	private static $settings_hook = false;

	/** @var string|false */
	private static $recovery_hook = false;

	/** @var string|false */
	private static $logs_hook = false;

	/** @var string|false */
	private static $guide_hook = false;

	/** @var string|false */
	private static $analytics_hook = false;

	public static function init(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_menu', array( self::class, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'in_admin_header', array( self::class, 'suppress_notices' ), PHP_INT_MAX );
		add_filter( 'admin_body_class', array( self::class, 'body_class' ) );
		ProTeasers::init();
	}

	/** True on any of this plugin's admin screens. */
	public static function is_own_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return false;
		}
		$ours = array( self::$forms_hook, self::$overview_hook, self::$alerts_hook, self::$inbox_hook, self::$settings_hook, self::$analytics_hook, self::$guide_hook, self::$logs_hook, self::$recovery_hook );
		return in_array( $screen->id, array_filter( $ours ), true );
	}

	/**
	 * Other plugins' and WordPress' admin notices are not shown on this plugin's screens.
	 * Runs on in_admin_header (right before the notice hooks fire), so late-added callbacks are caught too.
	 */
	public static function suppress_notices(): void {
		if ( ! self::is_own_screen() ) {
			return;
		}
		foreach ( array( 'admin_notices', 'all_admin_notices', 'network_admin_notices', 'user_admin_notices' ) as $hook ) {
			remove_all_actions( $hook );
		}
	}

	public static function body_class( string $classes ): string {
		return self::is_own_screen() ? $classes . ' inqw-screen' : $classes;
	}

	public static function register(): void {
		self::$forms_hook = add_menu_page(
			__( 'Inquiry Warden', 'inquiry-warden' ),
			__( 'Inquiry Warden', 'inquiry-warden' ),
			Caps::VIEW_MONITORING,
			self::SLUG,
			array( FormsPage::class, 'render' ),
			'dashicons-shield-alt',
			58
		);
		add_submenu_page( self::SLUG, __( 'Forms', 'inquiry-warden' ), __( 'Forms', 'inquiry-warden' ), Caps::VIEW_MONITORING, self::SLUG, array( FormsPage::class, 'render' ) );
		self::$overview_hook = add_submenu_page( self::SLUG, __( 'Overview', 'inquiry-warden' ), __( 'Overview', 'inquiry-warden' ), Caps::VIEW_MONITORING, self::OVERVIEW_SLUG, array( DashboardPage::class, 'render' ) );
		self::$alerts_hook = add_submenu_page( self::SLUG, __( 'Alerts', 'inquiry-warden' ), __( 'Alerts', 'inquiry-warden' ), Caps::VIEW_MONITORING, self::ALERTS_SLUG, array( AlertsPage::class, 'render' ) );
		self::$inbox_hook = add_submenu_page( self::SLUG, __( 'Inbox', 'inquiry-warden' ), __( 'Inbox', 'inquiry-warden' ), Caps::VIEW_SUBMISSIONS, self::INBOX_SLUG, array( InboxPage::class, 'render' ) );
		self::$recovery_hook = add_submenu_page( self::SLUG, __( 'Recovery', 'inquiry-warden' ), __( 'Recovery', 'inquiry-warden' ), Caps::MANAGE_SUBMISSIONS, self::RECOVERY_SLUG, array( RecoveryPage::class, 'render' ) );
		self::$logs_hook = add_submenu_page( self::SLUG, __( 'Logs', 'inquiry-warden' ), __( 'Logs', 'inquiry-warden' ), Caps::VIEW_LOGS, self::LOGS_SLUG, array( LogsPage::class, 'render' ) );
		self::$analytics_hook = add_submenu_page( self::SLUG, __( 'Analytics', 'inquiry-warden' ), __( 'Analytics', 'inquiry-warden' ), Caps::VIEW_SUBMISSIONS, self::ANALYTICS_SLUG, array( AnalyticsPage::class, 'render' ) );
		self::$guide_hook = add_submenu_page( self::SLUG, __( 'Troubleshooting', 'inquiry-warden' ), __( 'Troubleshooting', 'inquiry-warden' ), Caps::VIEW_MONITORING, self::GUIDE_SLUG, array( GuidePage::class, 'render' ) );
		self::$settings_hook = add_submenu_page( self::SLUG, __( 'Settings', 'inquiry-warden' ), __( 'Settings', 'inquiry-warden' ), Caps::MANAGE_SETTINGS, self::SETTINGS_SLUG, array( SettingsPage::class, 'render' ) );
	}

	public static function enqueue( string $hook_suffix ): void {
		$ver = INQW_VERSION;
		$ours = array( self::$forms_hook, self::$overview_hook, self::$alerts_hook, self::$inbox_hook, self::$settings_hook, self::$analytics_hook, self::$guide_hook, self::$logs_hook, self::$recovery_hook );
		if ( in_array( $hook_suffix, array_filter( $ours ), true ) ) {
			// Shared interface helpers (dropdown, tile icons) load first on every plugin screen.
				wp_enqueue_script( 'inqw-controls', INQW_URL . 'assets/js/controls.js', array( 'inqw-ui' ), $ver, array( 'in_footer' => true, 'strategy' => 'defer' ) );
			wp_enqueue_script( 'inqw-ui', INQW_URL . 'assets/js/ui.js', array( 'wp-api-fetch' ), $ver, array(
				'in_footer' => true,
				'strategy' => 'defer',
			) );
			wp_add_inline_script(
				'inqw-ui',
				'window.INQW_UI_CONFIG = ' . wp_json_encode(
					array(
						'logo'    => INQW_URL . 'assets/images/logo-64.png',
						'loading' => __( 'Loading…', 'inquiry-warden' ),
						// Dates are shown in the website time zone (like Analytics, exports and report schedules), not the browser's.
						'tz'      => wp_timezone_string(),
						'cancel'  => __( 'Cancel', 'inquiry-warden' ),
						'close'   => __( 'Close', 'inquiry-warden' ),
							'controls' => array( 'less' => __( 'Decrease', 'inquiry-warden' ), 'more' => __( 'Increase', 'inquiry-warden' ), 'pickDate' => __( 'Select a date', 'inquiry-warden' ), 'pickTime' => __( 'Select a time', 'inquiry-warden' ), 'pickColor' => __( 'Choose a colour', 'inquiry-warden' ), 'prevMonth' => __( 'Previous month', 'inquiry-warden' ), 'nextMonth' => __( 'Next month', 'inquiry-warden' ), 'clear' => __( 'Clear', 'inquiry-warden' ), 'today' => __( 'Today', 'inquiry-warden' ), 'apply' => __( 'Apply', 'inquiry-warden' ), 'hour' => __( 'Hour', 'inquiry-warden' ), 'minute' => __( 'Minute', 'inquiry-warden' ), 'hex' => __( 'Hex code', 'inquiry-warden' ) ),
						// Plain-language text for the short reason codes webhook and chat-channel deliveries report.
						'reasons' => array(
							'timeout'         => __( 'the address did not answer in time', 'inquiry-warden' ),
							'dns'             => __( 'the address could not be found', 'inquiry-warden' ),
							'tls'             => __( 'the secure connection (HTTPS certificate) failed', 'inquiry-warden' ),
							'blocked_address' => __( 'the address points to a private or local network and is not allowed', 'inquiry-warden' ),
							'blocked'         => __( 'the address points to a private or local network and is not allowed', 'inquiry-warden' ),
							'network'         => __( 'the connection could not be made', 'inquiry-warden' ),
							'redirect'        => __( 'the address redirected instead of answering', 'inquiry-warden' ),
							/* translators: %s: HTTP status number */
							'http'            => __( 'the address answered with HTTP %s', 'inquiry-warden' ),
						),
					)
				) . ';',
				'before'
			);
		}
		if ( self::$forms_hook && $hook_suffix === self::$forms_hook ) {
			wp_enqueue_style( 'inqw-admin', INQW_URL . 'assets/css/admin.css', array(), $ver );
			wp_enqueue_script( 'inqw-forms', INQW_URL . 'assets/js/forms.js', array( 'inqw-ui', 'wp-api-fetch' ), $ver, array(
				'in_footer' => true,
				'strategy' => 'defer',
			) );
			$builders = array();
			foreach ( \InquiryWarden\Adapters\Registry::all() as $slug => $adapter ) {
				$builders[ $slug ] = $adapter->label();
			}
			wp_add_inline_script(
				'inqw-forms',
				'window.INQW_FORMS = ' . wp_json_encode(
					array(
						'builders'  => (object) $builders,
						'canManage' => Caps::can( Caps::MANAGE_MONITORING ),
						'pro'       => ProTeasers::active(),
						'i18n'      => FormsPage::strings(),
					)
				) . ';',
				'before'
			);
			return;
		}
		if ( self::$overview_hook && $hook_suffix === self::$overview_hook ) {
			wp_enqueue_style( 'inqw-admin', INQW_URL . 'assets/css/admin.css', array(), $ver );
			wp_enqueue_script( 'inqw-dashboard', INQW_URL . 'assets/js/dashboard.js', array( 'inqw-ui', 'wp-api-fetch' ), $ver, array(
				'in_footer' => true,
				'strategy' => 'defer',
			) );
			wp_add_inline_script( 'inqw-dashboard', 'window.INQW_DASHBOARD = ' . wp_json_encode( DashboardPage::config() ) . ';', 'before' );
			return;
		}
		if ( self::$alerts_hook && $hook_suffix === self::$alerts_hook ) {
			wp_enqueue_style( 'inqw-admin', INQW_URL . 'assets/css/admin.css', array(), $ver );
			wp_enqueue_script( 'inqw-alerts', INQW_URL . 'assets/js/alerts.js', array( 'inqw-ui', 'wp-api-fetch' ), $ver, array(
				'in_footer' => true,
				'strategy' => 'defer',
			) );
			wp_add_inline_script( 'inqw-alerts', 'window.INQW_ALERTS = ' . wp_json_encode( AlertsPage::config() ) . ';', 'before' );
			return;
		}
		if ( self::$inbox_hook && $hook_suffix === self::$inbox_hook ) {
			wp_enqueue_style( 'inqw-admin', INQW_URL . 'assets/css/admin.css', array(), $ver );
			wp_enqueue_script( 'inqw-inbox', INQW_URL . 'assets/js/inbox.js', array( 'inqw-ui', 'wp-api-fetch' ), $ver, array(
				'in_footer' => true,
				'strategy' => 'defer',
			) );
			wp_add_inline_script( 'inqw-inbox', 'window.INQW_INBOX = ' . wp_json_encode( InboxPage::config() ) . ';', 'before' );
			return;
		}
		if ( self::$settings_hook && $hook_suffix === self::$settings_hook ) {
			wp_enqueue_style( 'inqw-admin', INQW_URL . 'assets/css/admin.css', array(), $ver );
			wp_enqueue_script( 'inqw-settings', INQW_URL . 'assets/js/settings.js', array( 'inqw-ui', 'wp-api-fetch' ), $ver, array(
				'in_footer' => true,
				'strategy' => 'defer',
			) );
			wp_add_inline_script( 'inqw-settings', 'window.INQW_SETTINGS = ' . wp_json_encode( SettingsPage::config() ) . ';', 'before' );
			wp_enqueue_script( 'inqw-settings-save', INQW_URL . 'assets/js/settings-save.js', array( 'inqw-ui', 'inqw-settings', 'wp-api-fetch' ), $ver, array(
				'in_footer' => true,
				'strategy' => 'defer',
			) );
		}
		if ( self::$analytics_hook && $hook_suffix === self::$analytics_hook ) {
			wp_enqueue_style( 'inqw-admin', INQW_URL . 'assets/css/admin.css', array(), $ver );
			wp_enqueue_script( 'inqw-analytics', INQW_URL . 'assets/js/analytics.js', array( 'inqw-ui', 'wp-api-fetch' ), $ver, array(
				'in_footer' => true,
				'strategy' => 'defer',
			) );
			wp_add_inline_script( 'inqw-analytics', 'window.INQW_ANALYTICS = ' . wp_json_encode( AnalyticsPage::config() ) . ';', 'before' );
			return;
		}
		if ( self::$guide_hook && $hook_suffix === self::$guide_hook ) {
			wp_enqueue_style( 'inqw-admin', INQW_URL . 'assets/css/admin.css', array(), $ver );
			wp_enqueue_script( 'inqw-guide', INQW_URL . 'assets/js/guide.js', array( 'inqw-ui', 'wp-api-fetch' ), $ver, array(
				'in_footer' => true,
				'strategy' => 'defer',
			) );
			wp_add_inline_script( 'inqw-guide', 'window.INQW_GUIDE = ' . wp_json_encode( GuidePage::config() ) . ';', 'before' );
			return;
		}
		if ( self::$logs_hook && $hook_suffix === self::$logs_hook ) {
			wp_enqueue_style( 'inqw-admin', INQW_URL . 'assets/css/admin.css', array(), $ver );
			wp_enqueue_script( 'inqw-logs', INQW_URL . 'assets/js/logs.js', array( 'inqw-ui', 'wp-api-fetch' ), $ver, array(
				'in_footer' => true,
				'strategy' => 'defer',
			) );
			wp_add_inline_script( 'inqw-logs', 'window.INQW_LOGS = ' . wp_json_encode( LogsPage::config() ) . ';', 'before' );
			return;
		}
		if ( self::$recovery_hook && $hook_suffix === self::$recovery_hook ) {
			wp_enqueue_style( 'inqw-admin', INQW_URL . 'assets/css/admin.css', array(), $ver );
			wp_enqueue_script( 'inqw-recovery', INQW_URL . 'assets/js/recovery.js', array( 'inqw-ui', 'wp-api-fetch' ), $ver, array(
				'in_footer' => true,
				'strategy' => 'defer',
			) );
			wp_add_inline_script( 'inqw-recovery', 'window.INQW_RECOVERY = ' . wp_json_encode( RecoveryPage::config() ) . ';', 'before' );
		}
	}
}
