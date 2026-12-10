<?php
namespace InquiryWarden\Admin;

use InquiryWarden\Permissions\Caps;

defined( 'ABSPATH' ) || exit;

/**
 * Troubleshooting screen (Feature 53).
 */
final class GuidePage {

	/** @return array<string,mixed> */
	public static function config(): array {
		return array(
			'i18n' => array(
				'loadError' => __( 'The guide could not be loaded.', 'inquiry-warden' ),
				'causes'    => __( 'Possible causes, most common first', 'inquiry-warden' ),
				/* translators: 1: steps done, 2: all steps */
				'progress'  => __( '%1$d of %2$d steps done', 'inquiry-warden' ),
				'reset'     => __( 'Reset progress', 'inquiry-warden' ),
				'saveError' => __( 'Your progress could not be saved.', 'inquiry-warden' ),
			),
		);
	}

	public static function render(): void {
		if ( ! Caps::can( Caps::VIEW_MONITORING ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'inquiry-warden' ), 403 );
		}
		?>
		<div class="wrap inqw-wrap">
			<div class="inqw-app" data-inqw="app">
				<?php Chrome::top( Menu::GUIDE_SLUG ); ?>
				<header class="inqw-app__header">
					<div>
						<h1 class="inqw-app__title"><?php esc_html_e( 'Troubleshooting', 'inquiry-warden' ); ?></h1>
						<p class="inqw-app__subtitle"><?php esc_html_e( 'Step-by-step checklists for the most common form and email problems.', 'inquiry-warden' ); ?></p>
					</div>
				</header>
				<div data-inqw="notice" role="status" aria-live="polite"></div>
				<div class="inqw-side-layout">
					<aside class="inqw-side-layout__menu">
						<div class="inqw-tabs inqw-tabs--side" role="tablist" aria-orientation="vertical" data-inqw="categories" aria-label="<?php esc_attr_e( 'Kind of problem', 'inquiry-warden' ); ?>"></div>
					</aside>
					<div class="inqw-side-layout__main">
						<section class="inqw-app__card inqw-guide" data-inqw="guide" role="tabpanel" aria-live="polite"></section>
					</div>
				</div>
			</div>
		</div>
		<?php
	}
}
