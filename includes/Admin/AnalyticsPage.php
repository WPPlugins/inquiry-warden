<?php
namespace InquiryWarden\Admin;

use InquiryWarden\Permissions\Caps;

defined( 'ABSPATH' ) || exit;

/**
 * Analytics screen (Feature 56; Features 57-60 add sections).
 */
final class AnalyticsPage {

	/** @return array<string,mixed> */
	public static function config(): array {
		return array(
			'pro'  => ProTeasers::active(),
			'urls' => array(
				'forms' => admin_url( 'admin.php?page=' . Menu::SLUG ),
				'settings' => admin_url( 'admin.php?page=' . Menu::SETTINGS_SLUG ),
			),
			'i18n' => array(
				'loadError'  => __( 'The analytics could not be loaded.', 'inquiry-warden' ),
				'period'     => __( 'Period', 'inquiry-warden' ),
				'form'       => __( 'Form', 'inquiry-warden' ),
				'allForms'   => __( 'All forms', 'inquiry-warden' ),
				/* translators: %d: number of days */
				'lastDays'   => __( 'Last %d days', 'inquiry-warden' ),
				'subsTitle'  => __( 'Submissions', 'inquiry-warden' ),
				'tTotal'     => __( 'Submissions', 'inquiry-warden' ),
				'tAvg'       => __( 'Per day (average)', 'inquiry-warden' ),
				'tChange'    => __( 'Change vs previous period', 'inquiry-warden' ),
				'tPeak'      => __( 'Busiest hour', 'inquiry-warden' ),
				'noPrev'     => __( 'No earlier data', 'inquiry-warden' ),
				/* translators: %d: number of submissions in the previous period */
				'prevWas'    => __( 'Previous period: %d', 'inquiry-warden' ),
				'empty'      => __( 'No submissions in this period yet.', 'inquiry-warden' ),
				'daily'      => __( 'Submissions per day', 'inquiry-warden' ),
				'topForms'   => __( 'Busiest forms', 'inquiry-warden' ),
				'byHour'     => __( 'By hour of the day', 'inquiry-warden' ),
				'byWeekday'  => __( 'By day of the week', 'inquiry-warden' ),
				'byStatus'   => __( 'Inbox status', 'inquiry-warden' ),
				'byProc'     => __( 'Processing outcome', 'inquiry-warden' ),
				'colForm'    => __( 'Form', 'inquiry-warden' ),
				'colCount'   => __( 'Submissions', 'inquiry-warden' ),
				'colShare'   => __( 'Share', 'inquiry-warden' ),
				'failTitle'  => __( 'Form failures', 'inquiry-warden' ),
				'fRate'      => __( 'Failure rate', 'inquiry-warden' ),
				/* translators: 1: failed runs, 2: all runs */
				'fRuns'      => __( '%1$d of %2$d tests failed', 'inquiry-warden' ),
				/* translators: %d: failures in the previous period */
				'fPrev'      => __( 'Previous period: %d failed', 'inquiry-warden' ),
				'fOutages'   => __( 'Outages', 'inquiry-warden' ),
				/* translators: %d: outages still open */
				'fOpen'      => __( '%d still open', 'inquiry-warden' ),
				'fMttr'      => __( 'Mean time to recover', 'inquiry-warden' ),
				/* translators: %s: duration */
				'fLongest'   => __( 'Longest: %s', 'inquiry-warden' ),
				'fNone'      => __( 'No finished tests in this period yet.', 'inquiry-warden' ),
				'fDaily'     => __( 'Failed tests per day', 'inquiry-warden' ),
				'fForms'     => __( 'Least reliable forms', 'inquiry-warden' ),
				'fCats'      => __( 'What goes wrong', 'inquiry-warden' ),
				'fChecks'    => __( 'Checks that fail most', 'inquiry-warden' ),
				'fOutageList' => __( 'Outages', 'inquiry-warden' ),
				'colRuns'    => __( 'Tests', 'inquiry-warden' ),
				'colFailed'  => __( 'Failed', 'inquiry-warden' ),
				'colRate'    => __( 'Rate', 'inquiry-warden' ),
				'colCheck'   => __( 'Check', 'inquiry-warden' ),
				'colStarted' => __( 'Started', 'inquiry-warden' ),
				'colDuration' => __( 'Lasted', 'inquiry-warden' ),
				'stillOpen'  => __( 'still failing', 'inquiry-warden' ),
				/* translators: 1: hours, 2: minutes */
				'durHm'      => __( '%1$d h %2$d min', 'inquiry-warden' ),
				/* translators: %d: minutes */
				'durM'       => __( '%d min', 'inquiry-warden' ),
				'mailTitle'  => __( 'Email failures', 'inquiry-warden' ),
				'mRate'      => __( 'Email failure rate', 'inquiry-warden' ),
				/* translators: 1: failed emails, 2: all emails */
				'mCounts'    => __( '%1$d of %2$d emails failed', 'inquiry-warden' ),
				/* translators: %s: number of percentage points */
				'mChange'    => __( '%s points vs previous period', 'inquiry-warden' ),
				'mTests'     => __( 'Mail tests accepted', 'inquiry-warden' ),
				/* translators: 1: accepted, 2: all, 3: confirmed */
				'mTestsText' => __( '%1$d of %2$d accepted, %3$d confirmed received', 'inquiry-warden' ),
				'mFix'       => __( 'Mean time to fix email problems', 'inquiry-warden' ),
				'mNone'      => __( 'No email activity in this period yet.', 'inquiry-warden' ),
				'mDaily'     => __( 'Failed emails per day', 'inquiry-warden' ),
				'mReasons'   => __( 'Why emails failed', 'inquiry-warden' ),
				'mForms'     => __( 'Forms with email failures', 'inquiry-warden' ),
				'mProblems'  => __( 'Email problems', 'inquiry-warden' ),
				'colReason'  => __( 'Reason', 'inquiry-warden' ),
				'colBefore'  => __( 'Previous period', 'inquiry-warden' ),
				'colTrend'   => __( 'Trend', 'inquiry-warden' ),
				'colProblem' => __( 'Problem', 'inquiry-warden' ),
				'trends'     => array(
					'up' => __( 'Rising', 'inquiry-warden' ),
					'down' => __( 'Falling', 'inquiry-warden' ),
					'same' => __( 'Unchanged', 'inquiry-warden' ),
					'new' => __( 'New', 'inquiry-warden' ),
				),
				'kinds'      => array(
					'email_missing' => __( 'Notification emails missing', 'inquiry-warden' ),
					'email_failing' => __( 'Notification emails failing', 'inquiry-warden' ),
					'email_handoff' => __( 'A single email failure', 'inquiry-warden' ),
				),
				'convTitle'  => __( 'Conversion', 'inquiry-warden' ),
				'convOff'    => __( 'Conversion tracking is off. Turn it on in Settings to count how often your forms are shown (no cookies, no personal data).', 'inquiry-warden' ),
				'convSettings' => __( 'Open Settings', 'inquiry-warden' ),
				'cViews'     => __( 'Form views', 'inquiry-warden' ),
				'cRate'      => __( 'Conversion rate', 'inquiry-warden' ),
				/* translators: 1: submissions, 2: views */
				'cText'      => __( '%1$d submissions from %2$d views', 'inquiry-warden' ),
				/* translators: %s: number of percentage points */
				'cChange'    => __( '%s points vs previous period', 'inquiry-warden' ),
				'cNoViews'   => __( 'No views counted in this period yet.', 'inquiry-warden' ),
				'cIncomplete' => __( 'There are more submissions than counted views, so the rate is not reliable (for example because visitors blocked scripts).', 'inquiry-warden' ),
				/* translators: %s: date */
				'cSince'     => __( 'Counting since %s.', 'inquiry-warden' ),
				'cDaily'     => __( 'Conversion rate per day (%)', 'inquiry-warden' ),
				'cForms'     => __( 'Conversion by form', 'inquiry-warden' ),
				'colViews'   => __( 'Views', 'inquiry-warden' ),
				'perfTitle'  => __( 'Performance', 'inquiry-warden' ),
				'perfNone'   => __( 'No speed measurements in this period yet. Run a test to measure.', 'inquiry-warden' ),
				/* translators: 1: median, 2: 95th percentile (ms) */
				'pText'      => __( 'median %1$d ms · 95 percent of tests under %2$d ms', 'inquiry-warden' ),
				/* translators: %s: percent change */
				'pChange'    => __( '%s percent vs previous period', 'inquiry-warden' ),
				'pSlow'      => __( 'Slow (3 s or more)', 'inquiry-warden' ),
				'pDaily'     => __( 'Average page response per day (ms)', 'inquiry-warden' ),
				'pPages'     => __( 'Slowest pages', 'inquiry-warden' ),
				'pForms'     => __( 'Slowest forms', 'inquiry-warden' ),
				'colPage'    => __( 'Page', 'inquiry-warden' ),
				'colSamples' => __( 'Samples', 'inquiry-warden' ),
				'colAvg'     => __( 'Average (ms)', 'inquiry-warden' ),
				'colP95'     => __( '95th percentile (ms)', 'inquiry-warden' ),
				'colMax'     => __( 'Slowest (ms)', 'inquiry-warden' ),
				/* translators: %d: number of days */
				'weekdays'   => array( __( 'Sun', 'inquiry-warden' ), __( 'Mon', 'inquiry-warden' ), __( 'Tue', 'inquiry-warden' ), __( 'Wed', 'inquiry-warden' ), __( 'Thu', 'inquiry-warden' ), __( 'Fri', 'inquiry-warden' ), __( 'Sat', 'inquiry-warden' ) ),
				/* translators: %s: time zone */
				'zone'       => __( 'Times use the website time zone: %s.', 'inquiry-warden' ),
			),
		);
	}

	public static function render(): void {
		if ( ! Caps::can( Caps::VIEW_SUBMISSIONS ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'inquiry-warden' ), 403 );
		}
		?>
		<div class="wrap inqw-wrap">
			<div class="inqw-app" data-inqw="app">
				<?php Chrome::top( Menu::ANALYTICS_SLUG ); ?>
				<header class="inqw-app__header">
					<div>
						<h1 class="inqw-app__title"><?php esc_html_e( 'Analytics', 'inquiry-warden' ); ?></h1>
						<p class="inqw-app__subtitle"><?php esc_html_e( 'How your forms are used. Real submissions only; test submissions made by this plugin are not counted.', 'inquiry-warden' ); ?></p>
					</div>
				</header>
				<div data-inqw="notice" role="status" aria-live="polite"></div>
				<div class="inqw-toolbar" data-inqw="filters"></div>
				<div data-inqw="content" aria-live="polite"></div>
			</div>
		</div>
		<?php
	}
}
