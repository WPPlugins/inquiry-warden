<?php
namespace InquiryWarden\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * One short, dismissible note on the Settings screen about the separate Inquiry Warden Pro add-on.
 * It does nothing and contacts nothing. It is shown only on this plugin's Settings screen, only to
 * users who can manage settings, and each user can hide it for good. It disappears when the add-on is active.
 */
final class ProTeasers {

	public const META_DISMISSED = 'inqw_pro_note_dismissed';
	public const ACTION         = 'inqw_dismiss_pro_note';

	public static function init(): void {
		add_action( 'inqw_settings_cards', array( self::class, 'settings_cards' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'dismiss' ) );
	}

	public static function active(): bool {
		return (bool) apply_filters( 'inqw_pro_active', defined( 'INQW_PRO_VERSION' ) );
	}

	public static function dismissed(): bool {
		return (bool) get_user_meta( get_current_user_id(), self::META_DISMISSED, true );
	}

	public static function dismiss(): void {
		check_admin_referer( self::ACTION );
		if ( ! \InquiryWarden\Permissions\Caps::can( \InquiryWarden\Permissions\Caps::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'inquiry-warden' ), '', array( 'response' => 403 ) );
		}
		update_user_meta( get_current_user_id(), self::META_DISMISSED, 1 );
		wp_safe_redirect( admin_url( 'admin.php?page=inquiry-warden-settings' ) );
		exit;
	}

	public static function settings_cards(): void {
		if ( self::active() || self::dismissed() || ! \InquiryWarden\Permissions\Caps::can( \InquiryWarden\Permissions\Caps::MANAGE_SETTINGS ) ) {
			return;
		}
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION ), self::ACTION );
		?>
		<section class="inqw-app__card inqw-settings inqw-pro-teaser" data-inqw="pro-note">
			<h2 class="inqw-settings__title"><?php esc_html_e( 'Inquiry Warden Pro (separate add-on)', 'inquiry-warden' ); ?></h2>
			<p class="inqw-settings__help"><?php esc_html_e( 'Everything in this plugin works without it. The separate Pro add-on is not active on this site; it adds scheduled and PDF reports, report branding, webhook events and an API with keys.', 'inquiry-warden' ); ?></p>
			<p class="inqw-pro-teaser__note"><a class="inqw-button inqw-button--link" href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'Hide this note', 'inquiry-warden' ); ?></a></p>
		</section>
		<?php
	}
}
