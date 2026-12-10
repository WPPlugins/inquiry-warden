<?php
namespace InquiryWarden\Admin;

use InquiryWarden\Permissions\Caps;

defined( 'ABSPATH' ) || exit;

/**
 * Alerts screen (Feature 41; history and actions grow in Features 42-47).
 */
final class AlertsPage {

	/** @return array<string,mixed> */
	public static function config(): array {
		return array(
			'urls' => array(
				'forms' => admin_url( 'admin.php?page=' . Menu::SLUG ),
				'settings' => admin_url( 'admin.php?page=' . Menu::SETTINGS_SLUG ),
			),
			'canManage' => Caps::can( Caps::MANAGE_MONITORING ),
			'csvBase'   => \InquiryWarden\Alerts\Alerts::csv_url(),
			'i18n' => array(
				'loadError'  => __( 'The alerts could not be loaded.', 'inquiry-warden' ),
				'emptyTitle' => __( 'No open alerts', 'inquiry-warden' ),
				'emptyText'  => __( 'Everything that is monitored is working. When a form fails its tests or stops sending notification emails, an alert appears here and an email is sent.', 'inquiry-warden' ),
				'colForm'    => __( 'Form', 'inquiry-warden' ),
				'colProblem' => __( 'Problem', 'inquiry-warden' ),
				'colSince'   => __( 'Since', 'inquiry-warden' ),
				'colSeen'    => __( 'Times seen', 'inquiry-warden' ),
				'colEmail'   => __( 'Email', 'inquiry-warden' ),
				'critical'   => __( 'Critical', 'inquiry-warden' ),
				'warning'    => __( 'Warning', 'inquiry-warden' ),
				'info'       => __( 'Info', 'inquiry-warden' ),
				'mailOk'     => __( 'Sent', 'inquiry-warden' ),
				'mailFailed' => __( 'Not sent (error)', 'inquiry-warden' ),
				'mailSkipOff' => __( 'Not sent: alerts are off', 'inquiry-warden' ),
				'mailSkipLimit' => __( 'Not sent: hourly limit', 'inquiry-warden' ),
				'tabOpen'    => __( 'Open', 'inquiry-warden' ),
				'tabResolved' => __( 'Resolved', 'inquiry-warden' ),
				'tabAll'     => __( 'All', 'inquiry-warden' ),
				'colLasted'  => __( 'Lasted', 'inquiry-warden' ),
				'emptyResolved' => __( 'No resolved alerts yet.', 'inquiry-warden' ),
				/* translators: 1: hours, 2: minutes */
				'durHm'      => __( '%1$d h %2$d min', 'inquiry-warden' ),
				/* translators: %d: minutes */
				'durM'       => __( '%d min', 'inquiry-warden' ),
				'recoverySent' => __( 'Recovery email sent', 'inquiry-warden' ),
				/* translators: %d: level */
				'escalated'  => __( 'Escalated (level %d)', 'inquiry-warden' ),
				'fKind'      => __( 'Problem', 'inquiry-warden' ),
				'fSeverity'  => __( 'Severity', 'inquiry-warden' ),
				'fFrom'      => __( 'From', 'inquiry-warden' ),
				'fTo'        => __( 'To', 'inquiry-warden' ),
				'fAny'       => __( 'Any', 'inquiry-warden' ),
				'kinds'      => array(
					'test_failure' => __( 'Form failing its tests', 'inquiry-warden' ),
					'email_missing' => __( 'Notification emails missing', 'inquiry-warden' ),
					'email_failing' => __( 'Notification emails failing', 'inquiry-warden' ),
					'email_handoff' => __( 'A single email failure', 'inquiry-warden' ),
					'volume_drop' => __( 'Far fewer submissions than usual', 'inquiry-warden' ),
					'slow_down' => __( 'Page much slower', 'inquiry-warden' ),
					'flapping' => __( 'Form switching between working and failing', 'inquiry-warden' ),
					'tests_stale' => __( 'Scheduled tests stopped', 'inquiry-warden' ),
					'webhook_failing' => __( 'A webhook keeps failing', 'inquiry-warden' ),
				),
				'csv'        => __( 'Download CSV', 'inquiry-warden' ),
				'history'    => __( 'History', 'inquiry-warden' ),
				'historyTitle' => __( 'What happened to this alert', 'inquiry-warden' ),
				'close'      => __( 'Close', 'inquiry-warden' ),
				'prev'       => __( 'Previous', 'inquiry-warden' ),
				'next'       => __( 'Next', 'inquiry-warden' ),
				/* translators: 1: current page, 2: total pages */
				'pageOf'     => __( 'Page %1$d of %2$d', 'inquiry-warden' ),
				'noMatch'    => __( 'No alert matches these filters.', 'inquiry-warden' ),
				'ev'         => array(
					'opened' => __( 'Opened', 'inquiry-warden' ),
					'repeat' => __( 'Seen again', 'inquiry-warden' ),
					'delivered' => __( 'Sent', 'inquiry-warden' ),
					'assigned' => __( 'Assignment', 'inquiry-warden' ),
					'acknowledged' => __( 'Acknowledged', 'inquiry-warden' ),
					'escalated' => __( 'Escalated', 'inquiry-warden' ),
					'resolved' => __( 'Resolved', 'inquiry-warden' ),
					'recovery_sent' => __( 'Recovery sent', 'inquiry-warden' ),
				),
				/* translators: %s: time */
				'held'       => __( 'Held for quiet hours until %s', 'inquiry-warden' ),
				'causes'     => __( 'Likely causes', 'inquiry-warden' ),
				'causesTitle' => __( 'Likely causes and what to do', 'inquiry-warden' ),
				'nextSteps'  => __( 'Next steps', 'inquiry-warden' ),
				'stepsTitle' => __( 'What to do next', 'inquiry-warden' ),
				'stepRun'    => __( 'Do it now', 'inquiry-warden' ),
				'stepOpen'   => __( 'Open', 'inquiry-warden' ),
				'stepRunning' => __( 'Running...', 'inquiry-warden' ),
				'stepClosed' => __( 'The alert is closed.', 'inquiry-warden' ),
				'stepStillOpen' => __( 'The alert stays open.', 'inquiry-warden' ),
				'stepRescanned' => __( 'The forms were scanned again.', 'inquiry-warden' ),
				'resStatus'  => array(
					'passed' => __( 'The test passed.', 'inquiry-warden' ),
					'warning' => __( 'The test passed with warnings.', 'inquiry-warden' ),
					'failed' => __( 'The test still fails.', 'inquiry-warden' ),
					'error' => __( 'Nothing could be tested.', 'inquiry-warden' ),
				),
				'changesTitle' => __( 'Recent changes before the failure', 'inquiry-warden' ),
				'changesNone' => __( 'No change to plugins, themes or WordPress was recorded before the failure; the cause is probably outside WordPress.', 'inquiry-warden' ),
				'changesNotFailing' => __( 'This form is not failing right now.', 'inquiry-warden' ),
				'changesSitewide' => __( 'Other forms started failing at the same time: a site-wide change is likely.', 'inquiry-warden' ),
				/* translators: 1: plugin, 2: plugin, 3: minutes */
				'changesPair' => __( 'Possible conflict: %1$s and %2$s changed within %3$d minutes of each other.', 'inquiry-warden' ),
				'noCauses'   => __( 'No specific cause was found.', 'inquiry-warden' ),
				'why'        => __( 'Why we think so', 'inquiry-warden' ),
				'steps'      => __( 'What to do', 'inquiry-warden' ),
				'likelihood' => array(
					'high' => __( 'Very likely', 'inquiry-warden' ),
					'medium' => __( 'Possible', 'inquiry-warden' ),
					'low' => __( 'Less likely', 'inquiry-warden' ),
				),
				'colOwner'   => __( 'Owner', 'inquiry-warden' ),
				'unassigned' => __( 'Nobody', 'inquiry-warden' ),
				'assign'     => __( 'Assign', 'inquiry-warden' ),
				'ack'        => __( 'Acknowledge', 'inquiry-warden' ),
				/* translators: %s: user name */
				'ackedBy'    => __( 'Acknowledged by %s', 'inquiry-warden' ),
				'chooseUser' => __( 'Choose a person', 'inquiry-warden' ),
				'actionError' => __( 'The change could not be saved.', 'inquiry-warden' ),
				'settings'   => __( 'Alert settings', 'inquiry-warden' ),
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
				<?php Chrome::top( Menu::ALERTS_SLUG ); ?>
				<header class="inqw-app__header">
					<div>
						<h1 class="inqw-app__title"><?php esc_html_e( 'Alerts', 'inquiry-warden' ); ?></h1>
						<p class="inqw-app__subtitle"><?php esc_html_e( 'Problems that need your attention. Each problem is reported once while it stays open.', 'inquiry-warden' ); ?></p>
					</div>
				</header>
				<div data-inqw="notice" role="status" aria-live="polite"></div>
				<div class="inqw-toolbar" data-inqw="filters"></div>
				<div class="inqw-segmented" role="group" aria-label="<?php esc_attr_e( 'Alert status', 'inquiry-warden' ); ?>" data-inqw="tabs"></div>
				<section class="inqw-app__card" data-inqw="list" aria-label="<?php esc_attr_e( 'Open alerts', 'inquiry-warden' ); ?>"></section>
			</div>
		</div>
		<?php
	}
}
