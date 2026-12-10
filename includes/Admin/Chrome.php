<?php
namespace InquiryWarden\Admin;

use InquiryWarden\Database\Db;
use InquiryWarden\Permissions\Caps;

defined( 'ABSPATH' ) || exit;

/**
 * The bar at the top of every Inquiry Warden screen: the logo, the tab navigation (centred, with counts for what needs
 * attention) and the account on the right. It stays at the top while the page scrolls.
 */
final class Chrome {

	/** @return array<string,array{0:string,1:string}> slug => label, capability. */
	private static function tabs(): array {
		return array(
			Menu::OVERVIEW_SLUG  => array( __( 'Overview', 'inquiry-warden' ), Caps::VIEW_MONITORING ),
			Menu::SLUG           => array( __( 'Forms', 'inquiry-warden' ), Caps::VIEW_MONITORING ),
			Menu::ALERTS_SLUG    => array( __( 'Alerts', 'inquiry-warden' ), Caps::VIEW_MONITORING ),
			Menu::INBOX_SLUG     => array( __( 'Inbox', 'inquiry-warden' ), Caps::VIEW_SUBMISSIONS ),
			Menu::RECOVERY_SLUG  => array( __( 'Recovery', 'inquiry-warden' ), Caps::MANAGE_SUBMISSIONS ),
			Menu::LOGS_SLUG      => array( __( 'Logs', 'inquiry-warden' ), Caps::VIEW_LOGS ),
			Menu::ANALYTICS_SLUG => array( __( 'Analytics', 'inquiry-warden' ), Caps::VIEW_SUBMISSIONS ),
			Menu::GUIDE_SLUG     => array( __( 'Troubleshooting', 'inquiry-warden' ), Caps::VIEW_MONITORING ),
			Menu::SETTINGS_SLUG  => array( __( 'Settings', 'inquiry-warden' ), Caps::MANAGE_SETTINGS ),
		);
	}

	/**
	 * What needs attention, per tab slug: open alerts, unread submissions, submissions waiting to be recovered.
	 * A failing query only means no badge; it must never break a screen.
	 *
	 * @return array<string,int>
	 */
	private static function counts(): array {
		static $counts = null;
		if ( null !== $counts ) {
			return $counts;
		}
		$counts = array();
		try {
			if ( Caps::can( Caps::VIEW_MONITORING ) ) {
				$counts[ Menu::ALERTS_SLUG ] = (int) Db::var( "SELECT COUNT(*) FROM {alerts} WHERE status = 'open'" );
			}
			if ( Caps::can( Caps::VIEW_SUBMISSIONS ) ) {
				$counts[ Menu::INBOX_SLUG ] = (int) Db::var( "SELECT COUNT(*) FROM {submissions} WHERE status = 'unread' AND is_archived = 0 AND is_synthetic = 0" );
			}
			if ( Caps::can( Caps::MANAGE_SUBMISSIONS ) ) {
				$counts[ Menu::RECOVERY_SLUG ] = (int) Db::var( "SELECT COUNT(*) FROM {jobs} WHERE job_type = %s AND ( status = 'failed' OR ( status = 'pending' AND attempts > 0 ) OR status = 'running' )", array( \InquiryWarden\Capture\Recorder::JOB ) );
			}
		} catch ( \Throwable $e ) {
			$counts = array();
		}
		return $counts;
	}

	/** Prints the bar. $current is the slug of the screen being shown. */
	public static function top( string $current ): void {
		$counts = self::counts();
		$alerts = (int) ( $counts[ Menu::ALERTS_SLUG ] ?? 0 );
		$user   = wp_get_current_user();
		$name   = (string) $user->display_name;
		$words  = preg_split( '/\s+/', trim( $name ) ) ?: array();
		$init   = strtoupper( mb_substr( (string) ( $words[0] ?? '' ), 0, 1 ) . ( count( $words ) > 1 ? mb_substr( (string) end( $words ), 0, 1 ) : mb_substr( (string) ( $words[0] ?? '' ), 1, 1 ) ) );
		?>
		<div class="inqw-top">
			<div class="inqw-top__inner">
				<p class="inqw-top__brand">
					<img class="inqw-top__logo" src="<?php echo esc_url( INQW_URL . 'assets/images/logo-256.png' ); ?>" width="40" height="40" alt="">
					<span class="inqw-top__name"><?php esc_html_e( 'Inquiry Warden', 'inquiry-warden' ); ?></span>
				</p>
				<nav class="inqw-top__tabs" aria-label="<?php esc_attr_e( 'Inquiry Warden', 'inquiry-warden' ); ?>">
					<?php foreach ( self::tabs() as $slug => $tab ) : ?>
						<?php
						if ( ! Caps::can( $tab[1] ) ) {
							continue;
						}
						$n = (int) ( $counts[ $slug ] ?? 0 );
						?>
						<a class="inqw-top__tab<?php echo $slug === $current ? ' inqw-top__tab--active' : ''; ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=' . $slug ) ); ?>"<?php echo $slug === $current ? ' aria-current="page"' : ''; ?>>
							<?php echo esc_html( $tab[0] ); ?>
							<?php if ( $n > 0 ) : ?>
								<span class="inqw-top__count<?php echo Menu::ALERTS_SLUG === $slug ? ' inqw-top__count--danger' : ''; ?>"><?php echo esc_html( number_format_i18n( $n ) ); ?><span class="screen-reader-text"> <?php esc_html_e( 'need attention', 'inquiry-warden' ); ?></span></span>
							<?php endif; ?>
						</a>
					<?php endforeach; ?>
				</nav>
				<div class="inqw-top__side">
					<?php if ( Caps::can( Caps::VIEW_MONITORING ) ) : ?>
						<a class="inqw-top__icon<?php echo $alerts > 0 ? ' inqw-top__icon--alert' : ''; ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Menu::ALERTS_SLUG ) ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %d: number of open alerts */ _n( 'Alerts: %d open', 'Alerts: %d open', $alerts, 'inquiry-warden' ), $alerts ) ); ?>">
							<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 17V11a6 6 0 0112 0v6l1.5 2h-15z"></path><path d="M10 21h4"></path></svg>
						</a>
					<?php endif; ?>
					<a class="inqw-top__avatar" href="<?php echo esc_url( admin_url( 'profile.php' ) ); ?>" title="<?php echo esc_attr( $name ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: user name */ __( 'Your profile: %s', 'inquiry-warden' ), $name ) ); ?>"><?php echo esc_html( $init ); ?></a>
				</div>
			</div>
		</div>
		<hr class="wp-header-end">
		<?php
	}
}
