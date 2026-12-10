<?php
namespace InquiryWarden\Admin;

use InquiryWarden\Permissions\Caps;

defined( 'ABSPATH' ) || exit;

/**
 * Recovery screen (Feature 17): submissions that could not be saved locally.
 */
final class RecoveryPage {

	/** @return array<string,mixed> */
	public static function config(): array {
		return array(
			'canDelete' => Caps::can( Caps::DELETE_DATA ),
			'i18n'      => array(
				'loadError'   => __( 'The recovery list could not be loaded.', 'inquiry-warden' ),
				'retry'       => __( 'Try again', 'inquiry-warden' ),
				'emptyTitle'  => __( 'Nothing to recover', 'inquiry-warden' ),
				'emptyText'   => __( 'Every captured submission was saved. If a visitor sent a form while this plugin was not able to capture it (for example it was deactivated, or the form builder did not report it), that data was never received and cannot be recovered here.', 'inquiry-warden' ),
				'statusFailed' => __( 'Failed', 'inquiry-warden' ),
				'statusRetrying' => __( 'Retrying automatically', 'inquiry-warden' ),
				'source'      => __( 'Source: capture queue (the database save failed)', 'inquiry-warden' ),
				/* translators: %d: number of attempts */
				'attempts'    => __( '%d attempts', 'inquiry-warden' ),
				'reason'      => __( 'Last error', 'inquiry-warden' ),
				'form'        => __( 'Form', 'inquiry-warden' ),
				'recoverBtn'  => __( 'Recover now', 'inquiry-warden' ),
				'working'     => __( 'Working…', 'inquiry-warden' ),
				/* translators: %d: submission number */
				'recovered'   => __( 'Recovered: stored as submission #%d.', 'inquiry-warden' ),
				/* translators: %d: submission number */
				'alreadyStored' => __( 'This submission was already stored as #%d. Nothing was duplicated.', 'inquiry-warden' ),
				'recoverError' => __( 'It still could not be stored. The entry is kept so you can try again.', 'inquiry-warden' ),
				'discard'     => __( 'Discard', 'inquiry-warden' ),
				'confirmDiscard' => __( 'Yes, discard permanently', 'inquiry-warden' ),
				'discarded'   => __( 'The entry was discarded.', 'inquiry-warden' ),
			),
		);
	}

	public static function render(): void {
		if ( ! Caps::can( Caps::MANAGE_SUBMISSIONS ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'inquiry-warden' ), 403 );
		}
		?>
		<div class="wrap inqw-wrap">
			<div class="inqw-app" data-inqw="app">
				<?php Chrome::top( Menu::RECOVERY_SLUG ); ?>
				<header class="inqw-app__header">
					<div>
						<h1 class="inqw-app__title"><?php esc_html_e( 'Recovery', 'inquiry-warden' ); ?></h1>
						<p class="inqw-app__subtitle"><?php esc_html_e( 'Submissions that were received but could not be saved. Values are partly hidden for your safety.', 'inquiry-warden' ); ?></p>
					</div>
				</header>
				<div data-inqw="notice" role="status" aria-live="polite"></div>
				<section class="inqw-app__card" aria-label="<?php esc_attr_e( 'Entries to recover', 'inquiry-warden' ); ?>" data-inqw="list"></section>
			</div>
		</div>
		<?php
	}
}
