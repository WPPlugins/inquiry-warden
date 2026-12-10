<?php
namespace InquiryWarden\Admin;

use InquiryWarden\Permissions\Caps;

defined( 'ABSPATH' ) || exit;

/**
 * Logs screen (Feature 49).
 */
final class LogsPage {

	/** @return array<string,mixed> */
	public static function config(): array {
		return array(
			'csvBase'  => \InquiryWarden\Logging\Viewer::csv_url(),
			'canClear' => Caps::can( Caps::MANAGE_SETTINGS ),
			'canReport' => Caps::can( Caps::VIEW_MONITORING ),
			'reportBase' => \InquiryWarden\Diagnostics\Report::url( 'md' ),
			'i18n'     => array(
				'loadError'  => __( 'The logs could not be loaded.', 'inquiry-warden' ),
				'emptyTitle' => __( 'No log entries yet', 'inquiry-warden' ),
				'emptyText'  => __( 'When the plugin records an error, a warning or a note about a test, an email check or an alert, it appears here.', 'inquiry-warden' ),
				'noMatch'    => __( 'No log entry matches these filters.', 'inquiry-warden' ),
				'colTime'    => __( 'Time', 'inquiry-warden' ),
				'colLevel'   => __( 'Level', 'inquiry-warden' ),
				'colCategory' => __( 'Category', 'inquiry-warden' ),
				'colSource'  => __( 'Source', 'inquiry-warden' ),
				'colForm'    => __( 'Form', 'inquiry-warden' ),
				'colMessage' => __( 'Message', 'inquiry-warden' ),
				'details'    => __( 'Details', 'inquiry-warden' ),
				'hideDetails' => __( 'Hide details', 'inquiry-warden' ),
				'noContext'  => __( 'No further details were recorded.', 'inquiry-warden' ),
				'fLevel'     => __( 'Level', 'inquiry-warden' ),
				'fCategory'  => __( 'Category', 'inquiry-warden' ),
				'fForm'      => __( 'Form', 'inquiry-warden' ),
				'fFrom'      => __( 'From', 'inquiry-warden' ),
				'fTo'        => __( 'To', 'inquiry-warden' ),
				'fSearch'    => __( 'Search message', 'inquiry-warden' ),
				/* translators: %d: number of days */
				'summaryTitle' => __( 'Problems by category (last 7 days)', 'inquiry-warden' ),
				'summaryNone' => __( 'No warnings or errors in the last 7 days.', 'inquiry-warden' ),
				'causes'     => __( 'Likely causes', 'inquiry-warden' ),
				'causesTitle' => __( 'Likely causes and what to do', 'inquiry-warden' ),
				'noCauses'   => __( 'No specific cause was found.', 'inquiry-warden' ),
				'why'        => __( 'Why we think so', 'inquiry-warden' ),
				'steps'      => __( 'What to do', 'inquiry-warden' ),
				'likelihood' => array(
					'high' => __( 'Very likely', 'inquiry-warden' ),
					'medium' => __( 'Possible', 'inquiry-warden' ),
					'low' => __( 'Less likely', 'inquiry-warden' ),
				),
				'fAny'       => __( 'Any', 'inquiry-warden' ),
				'reportMd'   => __( 'Diagnostic report (Markdown)', 'inquiry-warden' ),
				'reportJson' => __( 'Diagnostic report (JSON)', 'inquiry-warden' ),
				'csv'        => __( 'Download CSV', 'inquiry-warden' ),
				'clear'      => __( 'Clear logs', 'inquiry-warden' ),
				'clearOlder' => __( 'Older than', 'inquiry-warden' ),
				'clearOpts'  => array(
					'7'  => __( '7 days', 'inquiry-warden' ),
					'30' => __( '30 days', 'inquiry-warden' ),
					'90' => __( '90 days', 'inquiry-warden' ),
					'0'  => __( 'Everything', 'inquiry-warden' ),
				),
				'clearConfirm' => __( 'Delete these log entries? This cannot be undone.', 'inquiry-warden' ),
				'clearYes'   => __( 'Yes, delete', 'inquiry-warden' ),
				'cancel'     => __( 'Cancel', 'inquiry-warden' ),
				/* translators: %d: number of rows */
				'cleared'    => __( '%d log entries deleted.', 'inquiry-warden' ),
				'prev'       => __( 'Previous', 'inquiry-warden' ),
				'next'       => __( 'Next', 'inquiry-warden' ),
				/* translators: 1: current page, 2: total pages */
				'pageOf'     => __( 'Page %1$d of %2$d', 'inquiry-warden' ),
				/* translators: %d: number of entries */
				'total'      => __( 'Entries: %d', 'inquiry-warden' ),
				'levels'     => array(
					'debug'    => __( 'Debug', 'inquiry-warden' ),
					'info'     => __( 'Info', 'inquiry-warden' ),
					'warning'  => __( 'Warning', 'inquiry-warden' ),
					'error'    => __( 'Error', 'inquiry-warden' ),
					'critical' => __( 'Critical', 'inquiry-warden' ),
				),
			),
		);
	}

	public static function render(): void {
		if ( ! Caps::can( Caps::VIEW_LOGS ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'inquiry-warden' ), 403 );
		}
		?>
		<div class="wrap inqw-wrap">
			<div class="inqw-app" data-inqw="app">
				<?php Chrome::top( Menu::LOGS_SLUG ); ?>
				<header class="inqw-app__header">
					<div>
						<h1 class="inqw-app__title"><?php esc_html_e( 'Logs', 'inquiry-warden' ); ?></h1>
						<p class="inqw-app__subtitle"><?php esc_html_e( 'What the plugin recorded. Passwords, tokens and other secrets are never shown.', 'inquiry-warden' ); ?></p>
					</div>
				</header>
				<div data-inqw="notice" role="status" aria-live="polite"></div>
				<section class="inqw-app__card inqw-logs__summary" data-inqw="summary" aria-label="<?php esc_attr_e( 'Problems by category', 'inquiry-warden' ); ?>"></section>
				<div class="inqw-toolbar" data-inqw="filters"></div>
				<section class="inqw-app__card" data-inqw="list" aria-label="<?php esc_attr_e( 'Log entries', 'inquiry-warden' ); ?>"></section>
			</div>
		</div>
		<?php
	}
}
