<?php
namespace InquiryWarden\Admin;

use InquiryWarden\Permissions\Caps;

defined( 'ABSPATH' ) || exit;

/**
 * Forms inventory screen (Feature 3). Server renders the static shell; data
 * is loaded from the REST API by assets/js/forms.js (no data is embedded here).
 */
final class FormsPage {

	/** @return array<string,string> */
	public static function strings(): array {
		return array(
			'loading'        => __( 'Loading forms…', 'inquiry-warden' ),
			'loaded'         => __( 'Forms list updated.', 'inquiry-warden' ),
			'loadError'      => __( 'The forms list could not be loaded.', 'inquiry-warden' ),
			'retry'          => __( 'Try again', 'inquiry-warden' ),
			'noForms'        => __( 'No supported forms found yet', 'inquiry-warden' ),
			'noFormsText'    => __( 'Install and activate a supported form builder, create a form, then choose "Rescan now".', 'inquiry-warden' ),
			'noMatches'      => __( 'No forms match your filters', 'inquiry-warden' ),
			'noMatchesText'  => __( 'Try a different search or clear the filters.', 'inquiry-warden' ),
			'rescanning'     => __( 'Scanning…', 'inquiry-warden' ),
			'rescan'         => __( 'Rescan now', 'inquiry-warden' ),
			/* translators: 1: new forms, 2: updated forms, 3: removed forms */
			'rescanDone'     => __( 'Scan complete: %1$d new, %2$d updated, %3$d removed.', 'inquiry-warden' ),
			'rescanError'    => __( 'The scan failed. Check the log for details.', 'inquiry-warden' ),
			/* translators: 1: first item, 2: last item, 3: total */
			'showing'        => __( 'Showing %1$d–%2$d of %3$d', 'inquiry-warden' ),
			/* translators: 1: current page, 2: total pages */
			'pageOf'         => __( 'Page %1$d of %2$d', 'inquiry-warden' ),
			'notDetected'    => __( 'Not detected', 'inquiry-warden' ),
			/* translators: %d: number of additional locations */
			'more'           => __( '+%d more', 'inquiry-warden' ),
			'none'           => '—',
			'notTested'      => __( 'Not tested yet', 'inquiry-warden' ),
			'monitoringOff'  => __( 'Off', 'inquiry-warden' ),
			'statusActive'   => __( 'Active', 'inquiry-warden' ),
			'statusDraft'    => __( 'Draft', 'inquiry-warden' ),
			'statusTrashed'  => __( 'In trash', 'inquiry-warden' ),
			'statusDeleted'  => __( 'Deleted', 'inquiry-warden' ),
			'builderInactive' => __( 'Builder plugin is inactive', 'inquiry-warden' ),
			'fieldKey'       => __( 'Field', 'inquiry-warden' ),
			'fieldType'      => __( 'Type', 'inquiry-warden' ),
			'fieldRequired'  => __( 'Required', 'inquiry-warden' ),
			'yes'            => __( 'Yes', 'inquiry-warden' ),
			'no'             => __( 'No', 'inquiry-warden' ),
			'noFields'       => __( 'This builder did not report any fields.', 'inquiry-warden' ),
			'detailsOf'      => __( 'Form details', 'inquiry-warden' ),
			'sortedAsc'      => __( 'sorted ascending', 'inquiry-warden' ),
			'sortedDesc'     => __( 'sorted descending', 'inquiry-warden' ),
			'dId'             => __( 'ID', 'inquiry-warden' ),
			'dBuilder'        => __( 'Builder', 'inquiry-warden' ),
			'dStatus'         => __( 'Status', 'inquiry-warden' ),
			'dMonitoring'     => __( 'Monitoring', 'inquiry-warden' ),
			'dSubmissions'    => __( 'Submissions', 'inquiry-warden' ),
			'dLastSubmission' => __( 'Last submission', 'inquiry-warden' ),
			'dLastTest'       => __( 'Last successful test', 'inquiry-warden' ),
			'dHealth'         => __( 'Health', 'inquiry-warden' ),
			'dFirstSeen'      => __( 'First seen', 'inquiry-warden' ),
			'dLastScan'       => __( 'Last scanned', 'inquiry-warden' ),
			'dPages'          => __( 'Pages', 'inquiry-warden' ),
			'dFields'         => __( 'Fields', 'inquiry-warden' ),
			'dChanges'        => __( 'Changes', 'inquiry-warden' ),
			'testNow'         => __( 'Test now', 'inquiry-warden' ),
			'testing'         => __( 'Testing…', 'inquiry-warden' ),
			'testTitle'       => __( 'Form test', 'inquiry-warden' ),
			'testError'       => __( 'The test could not be started.', 'inquiry-warden' ),
			'basicNote'       => __( 'This is a basic check: the page was downloaded from your website and its HTML was inspected. It does NOT test whether the form is visible, whether JavaScript works, or whether sending succeeds.', 'inquiry-warden' ),
			'runStarted'      => __( 'Started', 'inquiry-warden' ),
			'runCompleted'    => __( 'Completed', 'inquiry-warden' ),
			'runDuration'     => __( 'Duration', 'inquiry-warden' ),
			'runResult'       => __( 'Result', 'inquiry-warden' ),
			/* translators: %d: milliseconds */
			'ms'              => __( '%d ms', 'inquiry-warden' ),
			'resPassed'       => __( 'Passed', 'inquiry-warden' ),
			'resFailed'       => __( 'Failed', 'inquiry-warden' ),
			'resWarning'      => __( 'Warnings', 'inquiry-warden' ),
			'resError'        => __( 'Could not test', 'inquiry-warden' ),
			'chPass'          => __( 'Passed', 'inquiry-warden' ),
			'chFail'          => __( 'Failed', 'inquiry-warden' ),
			'chWarn'          => __( 'Warning', 'inquiry-warden' ),
			'chSkip'          => __( 'Skipped', 'inquiry-warden' ),
			'colCheck'        => __( 'Check', 'inquiry-warden' ),
			'colPage'         => __( 'Page', 'inquiry-warden' ),
			'colDetails'      => __( 'Details', 'inquiry-warden' ),
			'hHealthy'        => __( 'Healthy', 'inquiry-warden' ),
			'hWarning'        => __( 'Warnings', 'inquiry-warden' ),
			'hFailing'        => __( 'Failing', 'inquiry-warden' ),
			'dTests'          => __( 'Recent tests', 'inquiry-warden' ),
			'monTitle'        => __( 'Monitoring', 'inquiry-warden' ),
			'monActive'       => __( 'Running', 'inquiry-warden' ),
			'monPaused'       => __( 'Paused', 'inquiry-warden' ),
			'monOff'          => __( 'Off', 'inquiry-warden' ),
			'intHourly'       => __( 'Every hour', 'inquiry-warden' ),
			'intSix'          => __( 'Every 6 hours', 'inquiry-warden' ),
			'intDaily'        => __( 'Every day', 'inquiry-warden' ),
			'monInterval'     => __( 'Test schedule', 'inquiry-warden' ),
			'monStart'        => __( 'Start monitoring', 'inquiry-warden' ),
			'monPause'        => __( 'Pause', 'inquiry-warden' ),
			'monResume'       => __( 'Resume', 'inquiry-warden' ),
			'monStop'         => __( 'Stop monitoring', 'inquiry-warden' ),
			'monNext'         => __( 'Next test', 'inquiry-warden' ),
			'monState'        => __( 'Status', 'inquiry-warden' ),
			'monError'        => __( 'The monitoring change could not be saved.', 'inquiry-warden' ),
			'monLocalNote'    => __( 'This schedule runs from your own website, so it only runs when your site receives visits (or your server calls wp-cron.php regularly). A reliable cloud scheduler is planned but not available yet.', 'inquiry-warden' ),
			'noTests'         => __( 'No test has been run yet.', 'inquiry-warden' ),
			'viewTest'        => __( 'View', 'inquiry-warden' ),
			'engineBasic'     => __( 'basic check', 'inquiry-warden' ),
			'engineBrowser'   => __( 'real browser', 'inquiry-warden' ),
			'brokeAfter'      => __( 'Broke after this change', 'inquiry-warden' ),
			'runWhy'          => __( 'Started by', 'inquiry-warden' ),
			'whyScheduled'    => __( 'Schedule', 'inquiry-warden' ),
			'whyManual'       => __( 'Test now', 'inquiry-warden' ),
			'conf'            => array(
				'pending'   => __( 'Retest pending', 'inquiry-warden' ),
				'transient' => __( 'Temporary', 'inquiry-warden' ),
				'confirmed' => __( 'Confirmed', 'inquiry-warden' ),
				'cancelled' => __( 'Retest cancelled', 'inquiry-warden' ),
			),
			'histViewAll'     => __( 'View all history', 'inquiry-warden' ),
			'histTitle'       => __( 'Test history', 'inquiry-warden' ),
			'histBack'        => __( '← Back', 'inquiry-warden' ),
			'histResult'      => __( 'Result', 'inquiry-warden' ),
			'histType'        => __( 'Started by', 'inquiry-warden' ),
			'histAll'         => __( 'All', 'inquiry-warden' ),
			'histFrom'        => __( 'From', 'inquiry-warden' ),
			'histTo'          => __( 'To', 'inquiry-warden' ),
			'whyUpdate'       => __( 'After an update', 'inquiry-warden' ),
			'histNone'        => __( 'No test matches these filters.', 'inquiry-warden' ),
			'histCompare'     => __( 'Compare with previous', 'inquiry-warden' ),
			'cmpVerdict'      => array(
				'regression' => __( 'Got worse', 'inquiry-warden' ),
				'improvement' => __( 'Got better', 'inquiry-warden' ),
				'mixed' => __( 'Some fixed, some broken', 'inquiry-warden' ),
				'changed' => __( 'Changed', 'inquiry-warden' ),
				'same' => __( 'No difference', 'inquiry-warden' ),
			),
			/* translators: 1: earlier duration in ms, 2: later duration in ms */
			'cmpDuration'     => __( 'Test duration: %1$d ms before, %2$d ms after.', 'inquiry-warden' ),
			'cmpBefore'       => __( 'Before:', 'inquiry-warden' ),
			'cmpAfter'        => __( 'After:', 'inquiry-warden' ),
			'cmpShotBefore'   => __( 'Screenshot before', 'inquiry-warden' ),
			'cmpShotAfter'    => __( 'Screenshot after', 'inquiry-warden' ),
			'cmpTiming'       => __( 'Pages that became slower or faster', 'inquiry-warden' ),
			'cmpLatestPrev'   => __( 'Latest vs previous', 'inquiry-warden' ),
			'cmpLatestPass'   => __( 'Latest vs last passing', 'inquiry-warden' ),
			'histNoChange'    => __( 'No check changed between these two tests.', 'inquiry-warden' ),
			/* translators: 1: total tests, 2: pass rate percent, 3: average ms */
			'prev'            => __( 'Previous', 'inquiry-warden' ),
			'next'            => __( 'Next', 'inquiry-warden' ),
			/* translators: 1: number of tests, 2: percent passed, 3: average milliseconds */
			'histStats'       => __( '%1$d tests, %2$d% passed or passed with warnings, average %3$d ms.', 'inquiry-warden' ),
			/* translators: %d: number of tests */
			'histFailStreak'  => __( 'Failing for the last %d tests.', 'inquiry-warden' ),
			/* translators: %d: number of tests */
			'histPassStreak'  => __( 'Healthy for the last %d tests.', 'inquiry-warden' ),
			/* translators: %s: date */
			'histLastFail'    => __( 'Last failure: %s.', 'inquiry-warden' ),
			/* translators: 1: first test date, 2: second test date, 3: newly failing, 4: fixed, 5: changed, 6: unchanged */
			'histCompareSummary' => __( 'Comparing %1$s with %2$s: %3$d newly failing, %4$d fixed, %5$d changed, %6$d unchanged.', 'inquiry-warden' ),
			'dEmail'          => __( 'Email settings', 'inquiry-warden' ),
			'emailProblem'    => __( 'Problem', 'inquiry-warden' ),
			/* translators: 1: ok checks, 2: warnings, 3: problems */
			'emailSummary'    => __( '%1$d fine, %2$d to look at, %3$d problems. Nothing was sent to check this.', 'inquiry-warden' ),
			'mstat'           => array(
				'ok'      => __( 'Working', 'inquiry-warden' ),
				'failing' => __( 'Failing', 'inquiry-warden' ),
				'missing' => __( 'Emails missing', 'inquiry-warden' ),
				'mail_off' => __( 'Email notification is off', 'inquiry-warden' ),
				'unknown' => __( 'Not enough data', 'inquiry-warden' ),
			),
			/* translators: %d: number of submissions */
			'mstatMissing'    => __( '%d recent submissions have no notification email. Spam-flagged submissions may be listed here because the form builder does not email them.', 'inquiry-warden' ),
			/* translators: %d: number of failures */
			'mstatFailing'    => __( 'The latest notification email failed (%d failures in the last 24 hours).', 'inquiry-warden' ),
			'dOwner'          => __( 'Alert owner', 'inquiry-warden' ),
			'ownerNone'       => __( 'Nobody (alerts are not assigned automatically)', 'inquiry-warden' ),
			'ownerHelp'       => __( 'New alerts of this form are assigned to this person, who is emailed.', 'inquiry-warden' ),
			'ownerSaved'      => __( 'Saved.', 'inquiry-warden' ),
			'dMailEvents'     => __( 'Notification emails', 'inquiry-warden' ),
			/* translators: 1: emails handed over, 2: emails that failed */
			'mailCounts'      => __( 'Last 30 days: %1$d handed to the mail system, %2$d failed. "Handed over" does not prove the email arrived.', 'inquiry-warden' ),
			'mailNone'        => __( 'No notification email has been recorded for this form yet.', 'inquiry-warden' ),
			'mailOk'          => __( 'Handed over', 'inquiry-warden' ),
			'mailFailed'      => __( 'Failed', 'inquiry-warden' ),
			'dProtect'        => __( 'Spam protection', 'inquiry-warden' ),
			'protConfigured'  => __( 'Set up in the form builder:', 'inquiry-warden' ),
			'protSeen'        => __( 'Seen on the page at the last test:', 'inquiry-warden' ),
			'protNone'        => __( 'none', 'inquiry-warden' ),
			'protNotTested'   => __( 'not tested yet', 'inquiry-warden' ),
			'protNotLoaded'   => __( 'did not load', 'inquiry-warden' ),
			'dAvail'          => __( 'Pages and availability', 'inquiry-warden' ),
			'noPageChecks'    => __( 'No page has been checked yet. Run a test to see whether visitors can reach the form.', 'inquiry-warden' ),
			'cat'             => array(
				'ok'                => __( 'Reachable', 'inquiry-warden' ),
				'redirected'        => __( 'Redirected', 'inquiry-warden' ),
				'slow'              => __( 'Slow', 'inquiry-warden' ),
				'not_found'         => __( 'Not found', 'inquiry-warden' ),
				'gone'              => __( 'Removed', 'inquiry-warden' ),
				'forbidden'         => __( 'Blocked', 'inquiry-warden' ),
				'login_required'    => __( 'Login required', 'inquiry-warden' ),
				'rate_limited'      => __( 'Rate limited', 'inquiry-warden' ),
				'maintenance'       => __( 'Unavailable', 'inquiry-warden' ),
				'server_error'      => __( 'Server error', 'inquiry-warden' ),
				'client_error'      => __( 'Refused', 'inquiry-warden' ),
				'off_site_redirect' => __( 'Leaves your site', 'inquiry-warden' ),
				'redirect_loop'     => __( 'Redirect loop', 'inquiry-warden' ),
				'timeout'           => __( 'Timed out', 'inquiry-warden' ),
				'dns'               => __( 'Address not found', 'inquiry-warden' ),
				'tls'               => __( 'Certificate problem', 'inquiry-warden' ),
				'network'           => __( 'Network problem', 'inquiry-warden' ),
				'unknown'           => __( 'Unknown', 'inquiry-warden' ),
				'skipped'           => __( 'Not checked', 'inquiry-warden' ),
			),
			'runEngine'       => __( 'Test type', 'inquiry-warden' ),
			'screenshot'      => __( 'Screenshot', 'inquiry-warden' ),
			'browserNote'     => __( 'This test was run in a real browser: the page was opened, its JavaScript ran, and the form shown to visitors was inspected. It does NOT send the form or check what happens after sending.', 'inquiry-warden' ),
			'bActive'         => __( 'Active', 'inquiry-warden' ),
			'bInactive'       => __( 'Plugin not active', 'inquiry-warden' ),
			/* translators: %s: version number */
			'bVersion'        => __( 'Version %s', 'inquiry-warden' ),
			/* translators: %s: list of abilities */
			'bCan'            => __( 'Can: %s', 'inquiry-warden' ),
			/* translators: %s: list of abilities */
			'bCannot'         => __( 'Not available: %s', 'inquiry-warden' ),
			'bManualNo'       => __( 'Manual monitoring: not available yet (planned with the custom test builder).', 'inquiry-warden' ),
			'bManualYes'      => __( 'Manual monitoring: possible.', 'inquiry-warden' ),
			'bPlannedYes'     => __( 'Integration planned: yes.', 'inquiry-warden' ),
			'bPlannedNo'      => __( 'Integration planned: no.', 'inquiry-warden' ),
			'bPremium'        => __( 'Premium product', 'inquiry-warden' ),
			'notSupported'    => __( 'Not supported yet', 'inquiry-warden' ),
			'cap_discover'    => __( 'find forms', 'inquiry-warden' ),
			'cap_fields'      => __( 'read fields', 'inquiry-warden' ),
			'cap_locations'   => __( 'find pages', 'inquiry-warden' ),
			'cap_capture'     => __( 'capture submissions as they are sent', 'inquiry-warden' ),
			'cap_attachments' => __( 'read uploaded files', 'inquiry-warden' ),
			'cap_errors'      => __( 'detect errors', 'inquiry-warden' ),
			'cap_test_submit' => __( 'run test submissions', 'inquiry-warden' ),
			'cap_notification_settings' => __( 'check notification settings', 'inquiry-warden' ),
			'noChanges'       => __( 'No changes recorded yet.', 'inquiry-warden' ),
			'mayAffect'       => __( 'May affect monitoring', 'inquiry-warden' ),
			'changedRecently' => __( 'Changed in the last 30 days', 'inquiry-warden' ),
		);
	}

	public static function render(): void {
		if ( ! Caps::can( Caps::VIEW_MONITORING ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'inquiry-warden' ), 403 );
		}
		$can_manage = Caps::can( Caps::MANAGE_MONITORING );
		$heads      = array(
			array( 'name', __( 'Form', 'inquiry-warden' ), false ),
			array( null, __( 'ID', 'inquiry-warden' ), true ),
			array( 'builder', __( 'Builder', 'inquiry-warden' ), false ),
			array( null, __( 'Page', 'inquiry-warden' ), true ),
			array( 'status', __( 'Status', 'inquiry-warden' ), false ),
			array( null, __( 'Monitoring', 'inquiry-warden' ), true ),
			array( 'submissions', __( 'Submissions', 'inquiry-warden' ), false ),
			array( 'last_submission', __( 'Last submission', 'inquiry-warden' ), true ),
			array( null, __( 'Last successful test', 'inquiry-warden' ), true ),
			array( null, __( 'Health', 'inquiry-warden' ), false ),
		);
		?>
		<div class="wrap inqw-wrap">
			<div class="inqw-app" data-inqw="app">
				<?php Chrome::top( Menu::SLUG ); ?>
				<header class="inqw-app__header">
					<div>
						<h1 class="inqw-app__title"><?php esc_html_e( 'Forms', 'inquiry-warden' ); ?></h1>
						<p class="inqw-app__subtitle"><?php esc_html_e( 'Every form found in your supported form builders.', 'inquiry-warden' ); ?></p>
					</div>
					<?php if ( $can_manage ) : ?>
						<button type="button" class="inqw-button inqw-button--primary" data-inqw="rescan"><?php esc_html_e( 'Rescan now', 'inquiry-warden' ); ?></button>
					<?php endif; ?>
				</header>

				<div data-inqw="notice" role="status" aria-live="polite"></div>
				<p class="inqw-app__live" data-inqw="live" role="status" aria-live="polite"></p>

				<section class="inqw-app__card inqw-builders" data-inqw="builders" aria-label="<?php esc_attr_e( 'Form builders', 'inquiry-warden' ); ?>" hidden>
					<div class="inqw-builders__section">
						<h2 class="inqw-builders__title"><?php esc_html_e( 'Supported builders', 'inquiry-warden' ); ?></h2>
						<ul class="inqw-builders__list" data-inqw="supported"></ul>
					</div>
					<div class="inqw-builders__section" data-inqw="unsupported-wrap" hidden>
						<h2 class="inqw-builders__title"><?php esc_html_e( 'Detected, not supported yet', 'inquiry-warden' ); ?></h2>
						<ul class="inqw-builders__list" data-inqw="unsupported"></ul>
					</div>
				</section>

				<section class="inqw-app__card" aria-label="<?php esc_attr_e( 'Forms inventory', 'inquiry-warden' ); ?>">
					<form class="inqw-toolbar" data-inqw="filters" role="search">
						<div class="inqw-toolbar__group inqw-toolbar__group--grow inqw-field">
							<label class="inqw-field__label" for="inqw-search"><?php esc_html_e( 'Search', 'inquiry-warden' ); ?></label>
							<input class="inqw-field__control" type="search" id="inqw-search" name="search" maxlength="200" placeholder="<?php esc_attr_e( 'Form name, ID or page address', 'inquiry-warden' ); ?>" autocomplete="off">
						</div>
						<div class="inqw-toolbar__group inqw-field">
							<label class="inqw-field__label" for="inqw-builder"><?php esc_html_e( 'Builder', 'inquiry-warden' ); ?></label>
							<select class="inqw-field__control" id="inqw-builder" name="builder">
								<option value=""><?php esc_html_e( 'All builders', 'inquiry-warden' ); ?></option>
							</select>
						</div>
						<div class="inqw-toolbar__group inqw-field">
							<label class="inqw-field__label" for="inqw-status"><?php esc_html_e( 'Status', 'inquiry-warden' ); ?></label>
							<select class="inqw-field__control" id="inqw-status" name="status">
								<option value=""><?php esc_html_e( 'Current (not deleted)', 'inquiry-warden' ); ?></option>
								<option value="active"><?php esc_html_e( 'Active', 'inquiry-warden' ); ?></option>
								<option value="draft"><?php esc_html_e( 'Draft', 'inquiry-warden' ); ?></option>
								<option value="trashed"><?php esc_html_e( 'In trash', 'inquiry-warden' ); ?></option>
								<option value="deleted"><?php esc_html_e( 'Deleted', 'inquiry-warden' ); ?></option>
								<option value="all"><?php esc_html_e( 'All', 'inquiry-warden' ); ?></option>
							</select>
						</div>
						<div class="inqw-toolbar__group">
							<button type="button" class="inqw-button" data-inqw="clear"><?php esc_html_e( 'Clear filters', 'inquiry-warden' ); ?></button>
						</div>
					</form>

					<div class="inqw-table__scroll">
						<table class="inqw-table" data-inqw="table">
							<caption class="inqw-app__live"><?php esc_html_e( 'Forms', 'inquiry-warden' ); ?></caption>
							<thead class="inqw-table__head">
								<tr>
									<?php foreach ( $heads as $h ) : ?>
										<th scope="col" class="inqw-table__heading<?php echo $h[2] ? ' inqw-table__heading--optional' : ''; ?>"<?php echo $h[0] ? ' data-sort-th="' . esc_attr( $h[0] ) . '" aria-sort="none"' : ''; ?>>
											<?php if ( $h[0] ) : ?>
												<button type="button" class="inqw-table__sort" data-sort="<?php echo esc_attr( $h[0] ); ?>"><?php echo esc_html( $h[1] ); ?></button>
											<?php else : ?>
												<?php echo esc_html( $h[1] ); ?>
											<?php endif; ?>
										</th>
									<?php endforeach; ?>
								</tr>
							</thead>
							<tbody data-inqw="rows"></tbody>
						</table>
					</div>

					<div data-inqw="state" hidden></div>

					<div class="inqw-pagination" data-inqw="pagination" hidden>
						<span class="inqw-pagination__summary" data-inqw="summary"></span>
						<div class="inqw-pagination__controls">
							<button type="button" class="inqw-button" data-inqw="prev"><?php esc_html_e( 'Previous', 'inquiry-warden' ); ?></button>
							<span data-inqw="pageinfo"></span>
							<button type="button" class="inqw-button" data-inqw="next"><?php esc_html_e( 'Next', 'inquiry-warden' ); ?></button>
						</div>
					</div>
				</section>

				<dialog class="inqw-modal" data-inqw="dialog" aria-labelledby="inqw-dialog-title">
					<div class="inqw-modal__wrapper">
						<div class="inqw-modal__header">
							<h2 class="inqw-modal__title" id="inqw-dialog-title" data-inqw="dialog-title"></h2>
							<button type="button" class="inqw-button" data-inqw="dialog-close" aria-label="<?php esc_attr_e( 'Close', 'inquiry-warden' ); ?>"><?php esc_html_e( 'Close', 'inquiry-warden' ); ?></button>
						</div>
						<div class="inqw-modal__body" data-inqw="dialog-body"></div>
					</div>
				</dialog>
			</div>
		</div>
		<?php
	}
}
