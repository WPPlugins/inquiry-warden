<?php
namespace InquiryWarden\Admin;

use InquiryWarden\Permissions\Caps;

defined( 'ABSPATH' ) || exit;

/**
 * Overview screen (Feature 29).
 */
final class DashboardPage {

	/** @return array<string,mixed> */
	public static function config(): array {
		return array(
			'urls' => array(
				'forms'    => admin_url( 'admin.php?page=' . Menu::SLUG ),
				'inbox'    => admin_url( 'admin.php?page=' . Menu::INBOX_SLUG ),
				'recovery' => admin_url( 'admin.php?page=' . Menu::RECOVERY_SLUG ),
			),
			'canRecover' => Caps::can( Caps::MANAGE_SUBMISSIONS ),
			'canInbox'   => Caps::can( Caps::VIEW_SUBMISSIONS ),
			'i18n'       => array(
				'loadError'   => __( 'The overview could not be loaded.', 'inquiry-warden' ),
				'retry'       => __( 'Try again', 'inquiry-warden' ),
				'refresh'     => __( 'Refresh', 'inquiry-warden' ),
				'emptyTitle'  => __( 'No forms yet', 'inquiry-warden' ),
				'emptyText'   => __( 'No active form was found. Add a form with a supported form builder, then open Forms and press "Rescan now".', 'inquiry-warden' ),
				'scoreTitle'  => __( 'Diagnostic health score', 'inquiry-warden' ),
				'scoreNone'   => __( 'Not enough data yet. Run a test on at least one form to get a score.', 'inquiry-warden' ),
				/* translators: 1: scored forms, 2: active forms */
				'scoreForms'  => __( '%1$d of %2$d active forms have enough data.', 'inquiry-warden' ),
				'scoreWeak'   => __( 'Weakest forms', 'inquiry-warden' ),
				'grades'      => array(
					'excellent' => __( 'Excellent', 'inquiry-warden' ),
					'good' => __( 'Good', 'inquiry-warden' ),
					'attention' => __( 'Needs attention', 'inquiry-warden' ),
					'critical' => __( 'Critical', 'inquiry-warden' ),
				),
				'tHealthy'    => __( 'Healthy', 'inquiry-warden' ),
				'tWarning'    => __( 'Warning', 'inquiry-warden' ),
				'tFailing'    => __( 'Failing', 'inquiry-warden' ),
				'tUnknown'    => __( 'Not tested', 'inquiry-warden' ),
				'formsTitle'  => __( 'Form health', 'inquiry-warden' ),
				'attention'   => __( 'Needs attention', 'inquiry-warden' ),
				'allGood'     => __( 'Nothing needs attention right now.', 'inquiry-warden' ),
				'monitoring'  => __( 'Monitoring', 'inquiry-warden' ),
				/* translators: 1: running, 2: paused, 3: off */
				'monText'     => __( '%1$d running, %2$d paused, %3$d off', 'inquiry-warden' ),
				'submissions' => __( 'Submissions', 'inquiry-warden' ),
				/* translators: 1: today, 2: last 7 days, 3: last 30 days */
				'subText'     => __( '%1$d today, %2$d in 7 days, %3$d in 30 days', 'inquiry-warden' ),
				'capture'     => __( 'Capture problems', 'inquiry-warden' ),
				'captureNone' => __( 'All received submissions were saved.', 'inquiry-warden' ),
				/* translators: %d: number of entries */
				'captureText' => __( '%d entries could not be saved yet.', 'inquiry-warden' ),
				'openRecovery' => __( 'Open recovery', 'inquiry-warden' ),
				'unsupported' => __( 'Unsupported form builders', 'inquiry-warden' ),
				'mrNone'      => __( 'No submissions or notification emails in this period.', 'inquiry-warden' ),
				/* translators: 1: submissions, 2: handed over, 3: failed, 4: missing */
				'mrTotals'    => __( '%1$d submissions, %2$d notification emails handed to the mail system, %3$d failed, %4$d missing. "Handed over" does not prove arrival.', 'inquiry-warden' ),
				/* translators: 1: tests, 2: accepted, 3: confirmed */
				'mrTests'     => __( 'Mail tests: %1$d sent, %2$d accepted, %3$d confirmed received.', 'inquiry-warden' ),
				'mrForm'      => __( 'Form', 'inquiry-warden' ),
				'mrSubs'      => __( 'Submissions', 'inquiry-warden' ),
				'mrOk'        => __( 'Handed over', 'inquiry-warden' ),
				'mrFailed'    => __( 'Failed', 'inquiry-warden' ),
				'mrMissing'   => __( 'Missing', 'inquiry-warden' ),
				'mrReasons'   => __( 'Failure reasons:', 'inquiry-warden' ),
				'mrCsv'       => __( 'Download CSV', 'inquiry-warden' ),
				'mrError'     => __( 'The report could not be loaded.', 'inquiry-warden' ),
				'recent'      => __( 'Recent tests', 'inquiry-warden' ),
				'noRecent'    => __( 'No test has been run yet.', 'inquiry-warden' ),
				'allForms'    => __( 'View all forms', 'inquiry-warden' ),
				'openForm'    => __( 'Open', 'inquiry-warden' ),
				'reasons'     => array(
					'failing'        => __( 'The last test failed.', 'inquiry-warden' ),
					'regressed'      => __( 'It stopped working after a recent change.', 'inquiry-warden' ),
					'retest_pending' => __( 'The last test failed; a retest is waiting.', 'inquiry-warden' ),
					'warning'        => __( 'The last test found a problem that needs a look.', 'inquiry-warden' ),
					'mail_missing'   => __( 'Submissions arrived but no notification email was sent for them.', 'inquiry-warden' ),
					'mail_failed'    => __( 'Its last notification email could not be sent.', 'inquiry-warden' ),
					'never_tested'   => __( 'Monitoring is on, but no test has finished yet.', 'inquiry-warden' ),
					'stale'          => __( 'Monitoring is on, but the last test is too old.', 'inquiry-warden' ),
				),
				'results'     => array(
					'passed'  => __( 'Passed', 'inquiry-warden' ),
					'warning' => __( 'Warning', 'inquiry-warden' ),
					'failed'  => __( 'Failed', 'inquiry-warden' ),
					'error'   => __( 'Could not test', 'inquiry-warden' ),
				),
				'engineBrowser' => __( 'real browser', 'inquiry-warden' ),
				'engineBasic'   => __( 'basic check', 'inquiry-warden' ),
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
				<?php Chrome::top( Menu::OVERVIEW_SLUG ); ?>
				<header class="inqw-app__header">
					<div>
						<h1 class="inqw-app__title"><?php esc_html_e( 'Overview', 'inquiry-warden' ); ?></h1>
						<p class="inqw-app__subtitle"><?php esc_html_e( 'Are your forms working right now? Problems are shown first.', 'inquiry-warden' ); ?></p>
					</div>
					<button type="button" class="inqw-button" data-inqw="refresh"><?php esc_html_e( 'Refresh', 'inquiry-warden' ); ?></button>
				</header>
				<div data-inqw="notice" role="status" aria-live="polite"></div>
				<div data-inqw="content" aria-live="polite"></div>
				<section class="inqw-app__card inqw-stats__card" data-inqw="healthscore" aria-label="<?php esc_attr_e( 'Diagnostic health score', 'inquiry-warden' ); ?>"></section>
				<section class="inqw-app__card inqw-stats__card" data-inqw="mailreport" aria-labelledby="inqw-mailreport-title">
					<h2 class="inqw-stats__heading" id="inqw-mailreport-title"><?php esc_html_e( 'Email delivery', 'inquiry-warden' ); ?></h2>
					<div class="inqw-field">
						<label class="inqw-field__label" for="inqw-mailreport-days"><?php esc_html_e( 'Period', 'inquiry-warden' ); ?></label>
						<select class="inqw-field__control" id="inqw-mailreport-days" data-inqw="mailreport-days"><option value="7"><?php esc_html_e( 'Last 7 days', 'inquiry-warden' ); ?></option><option value="30" selected><?php esc_html_e( 'Last 30 days', 'inquiry-warden' ); ?></option><option value="90"><?php esc_html_e( 'Last 90 days', 'inquiry-warden' ); ?></option></select>
					</div>
					<div data-inqw="mailreport-body"></div>
				</section>
			</div>
		</div>
		<?php
	}
}
