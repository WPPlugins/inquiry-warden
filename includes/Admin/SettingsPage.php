<?php
namespace InquiryWarden\Admin;

use InquiryWarden\Permissions\Caps;

defined( 'ABSPATH' ) || exit;

/**
 * Settings screen: privacy and data retention (Features 10-14 settings).
 * Values are loaded and saved through the REST API by assets/js/settings.js.
 */
final class SettingsPage {

	/** @return array<string,mixed> */
	public static function config(): array {
		return array(
			'canDelete' => Caps::can( Caps::DELETE_DATA ),
			'i18n'      => self::strings(),
		);
	}

	/** @return array<string,string> */
	public static function strings(): array {
		return array(
			'saved'          => __( 'Settings saved.', 'inquiry-warden' ),
			'saveError'      => __( 'The settings could not be saved.', 'inquiry-warden' ),
			'loadError'      => __( 'The settings could not be loaded.', 'inquiry-warden' ),
			'saving'         => __( 'Saving…', 'inquiry-warden' ),
			'save'           => __( 'Save settings', 'inquiry-warden' ),
			'unsavedTitle'   => __( 'You have unsaved changes', 'inquiry-warden' ),
			'unsavedText'    => __( 'The changes you made on this tab are not saved yet. If you leave now, they are lost.', 'inquiry-warden' ),
			'unsavedStay'    => __( 'Keep editing', 'inquiry-warden' ),
			'unsavedDiscard' => __( 'Discard changes', 'inquiry-warden' ),
			'unsavedSave'    => __( 'Save changes', 'inquiry-warden' ),
			'retentionOff'   => __( 'Automatic deletion is off. Submissions are kept until you delete them.', 'inquiry-warden' ),
			/* translators: 1: number of submissions, 2: number of days, 3: oldest date, 4: newest date */
			'retentionCount' => __( '%1$d submissions older than %2$d days would be deleted (from %3$s to %4$s).', 'inquiry-warden' ),
			/* translators: %d: number of days */
			'retentionNone'  => __( 'No submissions are older than %d days.', 'inquiry-warden' ),
			/* translators: %d: number of starred submissions */
			'retentionStar'  => __( '%d starred submissions older than the limit will be kept.', 'inquiry-warden' ),
			'deleteNow'      => __( 'Delete these submissions now', 'inquiry-warden' ),
			'deleteConfirm'  => __( 'Yes, permanently delete them', 'inquiry-warden' ),
			'deleting'       => __( 'Deleting…', 'inquiry-warden' ),
			/* translators: %d: number of deleted submissions */
			'deleted'        => __( '%d submissions were permanently deleted.', 'inquiry-warden' ),
			'deleteError'    => __( 'The deletion failed. Check the log for details.', 'inquiry-warden' ),
			'previewError'   => __( 'The preview could not be loaded.', 'inquiry-warden' ),
			'dnsDefault'     => \InquiryWarden\Email\DnsCheck::default_domain(),
			'dnsChecking'    => __( 'Looking up…', 'inquiry-warden' ),
			'dnsError'       => __( 'The check could not be run.', 'inquiry-warden' ),
			'dnsCanRun'      => \InquiryWarden\Permissions\Caps::can( \InquiryWarden\Permissions\Caps::MANAGE_MONITORING ),
			'chNone'         => __( 'No channel yet. Alerts are sent by email only.', 'inquiry-warden' ),
			'chTypes'        => array(
				'slack' => __( 'Slack-style', 'inquiry-warden' ),
				'discord' => __( 'Discord', 'inquiry-warden' ),
				'webhook' => __( 'Webhook', 'inquiry-warden' ),
			),
			'chOn'           => __( 'On', 'inquiry-warden' ),
			'chOff'          => __( 'Off', 'inquiry-warden' ),
			'chTest'         => __( 'Send test message', 'inquiry-warden' ),
			'chRemove'       => __( 'Remove', 'inquiry-warden' ),
			'chRemoveTitle'  => __( 'Remove this channel?', 'inquiry-warden' ),
			'chRemoveText'   => __( 'Alerts will no longer be sent to it. You can add it again later.', 'inquiry-warden' ),
			'ruleRemoveTitle' => __( 'Remove this rule?', 'inquiry-warden' ),
			'ruleRemoveText' => __( 'Alerts that matched this rule will follow the remaining rules, or go to every channel when none are left.', 'inquiry-warden' ),
			'chNowOn'        => __( 'Channel turned on.', 'inquiry-warden' ),
			'chNowOff'       => __( 'Channel turned off.', 'inquiry-warden' ),
			'ruleNowOn'      => __( 'Rule turned on.', 'inquiry-warden' ),
			'ruleNowOff'     => __( 'Rule turned off.', 'inquiry-warden' ),
			'chToggleOn'     => __( 'Turn on', 'inquiry-warden' ),
			'chToggleOff'    => __( 'Turn off', 'inquiry-warden' ),
			'chTestOk'       => __( 'The test message was delivered.', 'inquiry-warden' ),
			'chTestFail'     => __( 'The test message could not be delivered:', 'inquiry-warden' ),
			'chSecret'       => __( 'Signing secret (shown only now, copy it): ', 'inquiry-warden' ),
			'chAdded'        => __( 'Channel added.', 'inquiry-warden' ),
			'chError'        => __( 'The channel could not be saved.', 'inquiry-warden' ),
			'issSaved'       => __( 'Saved.', 'inquiry-warden' ),
			'issNone'        => __( 'Nothing unusual found.', 'inquiry-warden' ),
			/* translators: %d: number of findings */
			'issFound'       => __( '%d finding(s). See the Alerts screen.', 'inquiry-warden' ),
			'issOff'         => __( 'Detection is switched off.', 'inquiry-warden' ),
			'issError'       => __( 'The request failed.', 'inquiry-warden' ),
			'spSaved'        => __( 'Saved.', 'inquiry-warden' ),
			'spOn'           => __( 'The status page is public.', 'inquiry-warden' ),
			'spOff'          => __( 'The status page is not public.', 'inquiry-warden' ),
			'spError'        => __( 'The setting could not be saved.', 'inquiry-warden' ),
			'accSaved'       => __( 'Access saved.', 'inquiry-warden' ),
			'accReset'       => __( 'Defaults restored.', 'inquiry-warden' ),
			'accAdmin'       => __( 'Administrators always have full access.', 'inquiry-warden' ),
			'accSensitive'   => __( 'sensitive', 'inquiry-warden' ),
			'accCustom'      => __( '(customised)', 'inquiry-warden' ),
			'accError'       => __( 'The access could not be saved.', 'inquiry-warden' ),
			/* translators: 1: user, 2: role, 3: added, 4: removed */
			'accLog'         => __( '%1$s changed %2$s: added %3$s; removed %4$s', 'inquiry-warden' ),
			'convSaved'      => __( 'Saved.', 'inquiry-warden' ),
			'convOn'         => __( 'Form views are being counted.', 'inquiry-warden' ),
			'convOff'        => __( 'Form views are not counted.', 'inquiry-warden' ),
			'convError'      => __( 'The setting could not be saved.', 'inquiry-warden' ),
			'qDays'          => array( __( 'Sun', 'inquiry-warden' ), __( 'Mon', 'inquiry-warden' ), __( 'Tue', 'inquiry-warden' ), __( 'Wed', 'inquiry-warden' ), __( 'Thu', 'inquiry-warden' ), __( 'Fri', 'inquiry-warden' ), __( 'Sat', 'inquiry-warden' ) ),
			/* translators: %s: time zone */
			'qZone'          => __( 'Times use the website time zone: %s.', 'inquiry-warden' ),
			'qNow'           => __( 'Quiet hours are active right now.', 'inquiry-warden' ),
			'qSaved'         => __( 'Quiet hours saved.', 'inquiry-warden' ),
			'qError'         => __( 'The quiet hours could not be saved.', 'inquiry-warden' ),
			'escSaved'       => __( 'Escalation settings saved.', 'inquiry-warden' ),
			'escError'       => __( 'The escalation settings could not be saved.', 'inquiry-warden' ),
			'ruKinds'        => array(
				'test_failure' => __( 'Form failing its tests', 'inquiry-warden' ),
				'email_missing' => __( 'Notification emails missing', 'inquiry-warden' ),
				'email_failing' => __( 'Notification emails failing', 'inquiry-warden' ),
				'email_handoff' => __( 'A single email failure', 'inquiry-warden' ),
			),
			'ruSev'          => array(
				'info' => __( 'Info', 'inquiry-warden' ),
				'warning' => __( 'Warning', 'inquiry-warden' ),
				'critical' => __( 'Critical', 'inquiry-warden' ),
			),
			'ruEmail'        => __( 'Email', 'inquiry-warden' ),
			'ruNone'         => __( 'No rules: every alert goes to every channel.', 'inquiry-warden' ),
			'ruAll'          => __( 'everything', 'inquiry-warden' ),
			'ruAllCh'        => __( 'all channels', 'inquiry-warden' ),
			/* translators: 1: problems, 2: severity, 3: repeat count, 4: channels */
			'ruSummary'      => __( 'Problems: %1$s · from %2$s · after %3$d time(s) · to %4$s', 'inquiry-warden' ),
			'ruAdded'        => __( 'Rule added.', 'inquiry-warden' ),
			'ruError'        => __( 'The rule could not be saved.', 'inquiry-warden' ),
			'msPlugins'      => __( 'Mail plugins found:', 'inquiry-warden' ),
			'msNone'         => __( 'none', 'inquiry-warden' ),
			'msProblem'      => __( 'Problem', 'inquiry-warden' ),
			'msWarn'         => __( 'Look at', 'inquiry-warden' ),
			'msOk'           => __( 'Fine', 'inquiry-warden' ),
			'msError'        => __( 'The mail setup could not be read.', 'inquiry-warden' ),
			'mtMine'         => (string) wp_get_current_user()->user_email,
			'mtCanSend'      => \InquiryWarden\Permissions\Caps::can( \InquiryWarden\Permissions\Caps::MANAGE_MONITORING ),
			'mtPending'      => __( 'Waiting for you to confirm receipt: open the email and click its link.', 'inquiry-warden' ),
			/* translators: %d: minutes */
			'mtConfirmed'    => __( 'Receipt confirmed (the email arrived and was opened after %d minutes).', 'inquiry-warden' ),
			'mtExpired'      => __( 'No confirmation was received within 7 days.', 'inquiry-warden' ),
			'mtSending'      => __( 'Sending…', 'inquiry-warden' ),
			'mtAccepted'     => __( 'WordPress accepted the email for sending.', 'inquiry-warden' ),
			'mtFailed'       => __( 'The email could not be sent.', 'inquiry-warden' ),
			'mtTechnical'    => __( 'Technical message:', 'inquiry-warden' ),
			'mtVia'          => __( 'Sent through:', 'inquiry-warden' ),
			'mtHistory'      => __( 'Recent tests', 'inquiry-warden' ),
			'mtNone'         => __( 'No test email has been sent yet.', 'inquiry-warden' ),
			'mtError'        => __( 'The test could not be started.', 'inquiry-warden' ),
			'storageExposed' => __( 'Uploaded files are stored in a protected folder, but your web server serves that folder directly. Files have random names and can only be downloaded through this plugin, but you should block direct access. If your server is nginx, add this rule to the server configuration and reload nginx:', 'inquiry-warden' ),
		);
	}

	public static function render(): void {
		if ( ! Caps::can( Caps::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'inquiry-warden' ), 403 );
		}
		?>
		<div class="wrap inqw-wrap">
			<div class="inqw-app" data-inqw="app">
				<?php Chrome::top( Menu::SETTINGS_SLUG ); ?>
				<header class="inqw-app__header">
					<div>
						<h1 class="inqw-app__title"><?php esc_html_e( 'Settings', 'inquiry-warden' ); ?></h1>
						<p class="inqw-app__subtitle"><?php esc_html_e( 'Choose what is stored about visitors and how long submissions are kept.', 'inquiry-warden' ); ?></p>
					</div>
				</header>

				<div data-inqw="notice" role="status" aria-live="polite"></div>
				<div data-inqw="storage-notice" role="status" aria-live="polite"></div>

				<div class="inqw-side-layout">
				<aside class="inqw-side-layout__menu">
					<button type="submit" form="inqw-settings-form" class="inqw-button inqw-button--primary inqw-side-layout__save" data-inqw="tab-save" disabled><?php esc_html_e( 'Save settings', 'inquiry-warden' ); ?></button>
					<div class="inqw-tabs inqw-tabs--side" role="tablist" aria-orientation="vertical" data-inqw="tabs" aria-label="<?php esc_attr_e( 'Settings sections', 'inquiry-warden' ); ?>">
						<button type="button" class="inqw-tabs__tab" role="tab" data-inqw-tab-btn="general"><?php esc_html_e( 'General', 'inquiry-warden' ); ?></button>
						<button type="button" class="inqw-tabs__tab" role="tab" data-inqw-tab-btn="alerts"><?php esc_html_e( 'Alerts', 'inquiry-warden' ); ?></button>
						<button type="button" class="inqw-tabs__tab" role="tab" data-inqw-tab-btn="detection"><?php esc_html_e( 'Detection', 'inquiry-warden' ); ?></button>
						<button type="button" class="inqw-tabs__tab" role="tab" data-inqw-tab-btn="email"><?php esc_html_e( 'Email', 'inquiry-warden' ); ?></button>
						<button type="button" class="inqw-tabs__tab" role="tab" data-inqw-tab-btn="access"><?php esc_html_e( 'Access', 'inquiry-warden' ); ?></button>
						<?php if ( ProTeasers::active() || ! ProTeasers::dismissed() ) : // Without the add-on and with the note hidden, the tab would be empty. ?>
						<button type="button" class="inqw-tabs__tab" role="tab" data-inqw-tab-btn="pro"><?php esc_html_e( 'Pro', 'inquiry-warden' ); ?></button>
						<?php endif; ?>
					</div>
				</aside>
				<div class="inqw-side-layout__main" data-inqw="tabs-main">

				<form class="inqw-app__card inqw-settings" id="inqw-settings-form" data-inqw-tab="general" data-inqw="form">
					<fieldset class="inqw-settings__section">
						<legend class="inqw-settings__title"><?php esc_html_e( 'Visitor privacy', 'inquiry-warden' ); ?></legend>
						<div class="inqw-field">
							<label class="inqw-field__label" for="inqw-ip-mode"><?php esc_html_e( 'IP address of visitors', 'inquiry-warden' ); ?></label>
							<select class="inqw-field__control" id="inqw-ip-mode" name="ip_mode">
								<option value="off"><?php esc_html_e( 'Do not store (recommended)', 'inquiry-warden' ); ?></option>
								<option value="anonymized"><?php esc_html_e( 'Store anonymized (last part removed)', 'inquiry-warden' ); ?></option>
								<option value="full"><?php esc_html_e( 'Store the full address', 'inquiry-warden' ); ?></option>
							</select>
						</div>
						<label class="inqw-settings__check"><input type="checkbox" name="store_user_agent"> <?php esc_html_e( 'Store the visitor browser details', 'inquiry-warden' ); ?></label>
						<label class="inqw-settings__check"><input type="checkbox" name="mask_private"> <?php esc_html_e( 'Hide names, emails and phone numbers from team members who are not allowed to see private fields', 'inquiry-warden' ); ?></label>
						<p class="inqw-settings__help"><?php esc_html_e( 'Passwords and card numbers submitted through forms are never stored.', 'inquiry-warden' ); ?></p>
					</fieldset>

					<fieldset class="inqw-settings__section">
						<legend class="inqw-settings__title"><?php esc_html_e( 'Data retention', 'inquiry-warden' ); ?></legend>
						<div class="inqw-field">
							<label class="inqw-field__label" for="inqw-retention-days"><?php esc_html_e( 'Delete submissions older than (days)', 'inquiry-warden' ); ?></label>
							<input class="inqw-field__control" type="number" id="inqw-retention-days" name="retention_days" min="0" max="36500" step="1" aria-describedby="inqw-retention-help">
							<span class="inqw-settings__help" id="inqw-retention-help"><?php esc_html_e( '0 keeps submissions forever. Deletion is permanent and also removes notes and stored files. You are responsible for choosing a period that fits your legal obligations.', 'inquiry-warden' ); ?></span>
						</div>
						<label class="inqw-settings__check"><input type="checkbox" name="retention_keep_starred"> <?php esc_html_e( 'Always keep starred submissions', 'inquiry-warden' ); ?></label>
						<div class="inqw-notice inqw-notice--info" data-inqw="retention-preview" role="status" aria-live="polite"></div>
						<div data-inqw="retention-actions"></div>
					</fieldset>

					<fieldset class="inqw-settings__section">
						<legend class="inqw-settings__title"><?php esc_html_e( 'Duplicate detection', 'inquiry-warden' ); ?></legend>
						<div class="inqw-field">
							<label class="inqw-field__label" for="inqw-dup-window"><?php esc_html_e( 'Treat repeats within this many minutes as possible duplicates', 'inquiry-warden' ); ?></label>
							<input class="inqw-field__control" type="number" id="inqw-dup-window" name="duplicate_window_minutes" min="1" max="1440" step="1">
							<span class="inqw-settings__help"><?php esc_html_e( 'Submissions with the same email or identical answers are only flagged. Nothing is deleted automatically.', 'inquiry-warden' ); ?></span>
						</div>
					</fieldset>

					<fieldset class="inqw-settings__section">
						<legend class="inqw-settings__title"><?php esc_html_e( 'Form testing', 'inquiry-warden' ); ?></legend>
						<label class="inqw-settings__check"><input type="checkbox" name="post_update_tests"> <?php esc_html_e( 'Test all forms after WordPress, plugin or theme updates', 'inquiry-warden' ); ?></label>
						<div class="inqw-field">
							<label class="inqw-field__label" for="inqw-history-days"><?php esc_html_e( 'Keep test history for (days)', 'inquiry-warden' ); ?></label>
							<input class="inqw-field__control" type="number" id="inqw-history-days" name="history_days" min="0" max="3650" step="1">
							<span class="inqw-settings__help"><?php esc_html_e( '0 keeps test history forever. At most 500 tests per form are kept. Old tests and their screenshots are deleted automatically.', 'inquiry-warden' ); ?></span>
						</div>
						<label class="inqw-settings__check"><input type="checkbox" name="retest_enabled"> <?php esc_html_e( 'Test a form again after a scheduled or post-update test fails', 'inquiry-warden' ); ?></label>
						<div class="inqw-field">
							<label class="inqw-field__label" for="inqw-retest-delay"><?php esc_html_e( 'Wait before retesting (minutes)', 'inquiry-warden' ); ?></label>
							<input class="inqw-field__control" type="number" id="inqw-retest-delay" name="retest_delay_minutes" min="1" max="60" step="1">
						</div>
						<div class="inqw-field">
							<label class="inqw-field__label" for="inqw-retest-max"><?php esc_html_e( 'Number of retests (1-3)', 'inquiry-warden' ); ?></label>
							<input class="inqw-field__control" type="number" id="inqw-retest-max" name="retest_max" min="1" max="3" step="1">
							<span class="inqw-settings__help"><?php esc_html_e( 'A failure is called temporary if a retest passes, and confirmed if every retest fails.', 'inquiry-warden' ); ?></span>
						</div>
						<p class="inqw-settings__help"><?php esc_html_e( 'After a change, each active form is tested a few seconds apart. Tests run when your site runs its scheduled tasks.', 'inquiry-warden' ); ?></p>
					</fieldset>

					<fieldset class="inqw-settings__section">
						<legend class="inqw-settings__title"><?php esc_html_e( 'Alerts', 'inquiry-warden' ); ?></legend>
						<label class="inqw-settings__check"><input type="checkbox" name="alerts_enabled"> <?php esc_html_e( 'Email me when a form stops working', 'inquiry-warden' ); ?></label>
						<label class="inqw-settings__check"><input type="checkbox" name="alerts_recovery"> <?php esc_html_e( 'Also email me when a problem is fixed', 'inquiry-warden' ); ?></label>
						<div class="inqw-field">
							<label class="inqw-field__label" for="inqw-alert-recipients"><?php esc_html_e( 'Send alert emails to (one address per line, up to 5)', 'inquiry-warden' ); ?></label>
							<textarea class="inqw-field__control" id="inqw-alert-recipients" name="alert_recipients" rows="3" maxlength="600"></textarea>
							<span class="inqw-settings__help"><?php esc_html_e( 'Leave empty to use the site administrator address. Alerts are sent once per problem, not every time it is seen.', 'inquiry-warden' ); ?></span>
						</div>
					</fieldset>

					<fieldset class="inqw-settings__section">
						<legend class="inqw-settings__title"><?php esc_html_e( 'Uninstall', 'inquiry-warden' ); ?></legend>
						<label class="inqw-settings__check"><input type="checkbox" name="delete_on_uninstall"> <?php esc_html_e( 'Delete all plugin data when the plugin is deleted', 'inquiry-warden' ); ?></label>
					</fieldset>

					<button type="submit" hidden data-inqw="save"></button>
				</form>

				<section class="inqw-app__card inqw-settings" data-inqw-tab="alerts" data-inqw="channels" aria-labelledby="inqw-channels-title">
					<h2 class="inqw-settings__title" id="inqw-channels-title"><?php esc_html_e( 'Alert channels', 'inquiry-warden' ); ?></h2>
					<p class="inqw-settings__help"><?php esc_html_e( 'Send alerts and recovery messages to a chat or automation tool as well as email. Paste the incoming-webhook address from that tool. The address is a secret: it is stored encrypted and shown only in part. Messages contain the form name and the problem, never visitor data.', 'inquiry-warden' ); ?></p>
					<div data-inqw="channels-list"></div>
					<div class="inqw-field"><label class="inqw-field__label" for="inqw-ch-type"><?php esc_html_e( 'Type', 'inquiry-warden' ); ?></label><select class="inqw-field__control" id="inqw-ch-type" data-inqw="ch-type"><option value="slack"><?php esc_html_e( 'Slack-style incoming webhook', 'inquiry-warden' ); ?></option><option value="discord"><?php esc_html_e( 'Discord webhook', 'inquiry-warden' ); ?></option><option value="webhook"><?php esc_html_e( 'Generic webhook (signed JSON)', 'inquiry-warden' ); ?></option></select></div>
					<div class="inqw-field"><label class="inqw-field__label" for="inqw-ch-name"><?php esc_html_e( 'Name', 'inquiry-warden' ); ?></label><input class="inqw-field__control" type="text" id="inqw-ch-name" data-inqw="ch-name" maxlength="60"></div>
					<div class="inqw-field"><label class="inqw-field__label" for="inqw-ch-url"><?php esc_html_e( 'Webhook address (https://…)', 'inquiry-warden' ); ?></label><input class="inqw-field__control" type="url" id="inqw-ch-url" data-inqw="ch-url" maxlength="500" autocomplete="off"></div>
					<div class="inqw-settings__footer"><button type="button" class="inqw-button" data-inqw="ch-add"><?php esc_html_e( 'Add channel', 'inquiry-warden' ); ?></button></div>
					<div data-inqw="channels-msg" role="status" aria-live="polite"></div>
				</section>

				<section class="inqw-app__card inqw-settings" data-inqw-tab="detection" data-inqw="issues" aria-labelledby="inqw-iss-title">
					<h2 class="inqw-settings__title" id="inqw-iss-title"><?php esc_html_e( 'Automatic issue detection', 'inquiry-warden' ); ?></h2>
					<p class="inqw-settings__help"><?php esc_html_e( 'Every hour the plugin looks for quiet problems that a failed test would not show: far fewer submissions than usual, a much slower page, a form that keeps switching between working and failing, or scheduled tests that stopped. Findings become normal alerts and close by themselves when the problem is gone. Everything is calculated on this website from data it already has.', 'inquiry-warden' ); ?></p>
					<label class="inqw-settings__check"><input type="checkbox" data-inqw="iss-enabled"> <?php esc_html_e( 'Look for quiet problems automatically', 'inquiry-warden' ); ?></label>
					<div class="inqw-settings__footer"><button type="button" class="inqw-button inqw-button--primary" data-inqw="iss-save"><?php esc_html_e( 'Save', 'inquiry-warden' ); ?></button> <button type="button" class="inqw-button" data-inqw="iss-run"><?php esc_html_e( 'Run check now', 'inquiry-warden' ); ?></button></div>
					<div data-inqw="iss-msg" role="status" aria-live="polite"></div>
					<ul class="inqw-stats__list" data-inqw="iss-list"></ul>
				</section>

				<section class="inqw-app__card inqw-settings" data-inqw-tab="detection" data-inqw="statuspage" aria-labelledby="inqw-sp-title">
					<h2 class="inqw-settings__title" id="inqw-sp-title"><?php esc_html_e( 'Public status page', 'inquiry-warden' ); ?></h2>
					<p class="inqw-settings__help"><?php esc_html_e( 'Off by default. When on, a page with the shortcode below (and a public JSON address) shows whether your forms are working: only the state, the time of the last check and recent incidents. No messages, addresses or submission data are shown.', 'inquiry-warden' ); ?></p>
					<label class="inqw-settings__check"><input type="checkbox" data-inqw="sp-enabled"> <?php esc_html_e( 'Make the status page public', 'inquiry-warden' ); ?></label>
					<div class="inqw-field"><label class="inqw-field__label" for="inqw-sp-t"><?php esc_html_e( 'Title', 'inquiry-warden' ); ?></label><input class="inqw-field__control" type="text" maxlength="80" id="inqw-sp-t" data-inqw="sp-title"></div>
					<label class="inqw-settings__check"><input type="checkbox" data-inqw="sp-names"> <?php esc_html_e( 'Show the real form names (otherwise "Form 1", "Form 2")', 'inquiry-warden' ); ?></label>
					<p class="inqw-settings__help"><?php esc_html_e( 'Shortcode:', 'inquiry-warden' ); ?> <code data-inqw="sp-code"></code><br><?php esc_html_e( 'JSON address:', 'inquiry-warden' ); ?> <code data-inqw="sp-json"></code></p>
					<div class="inqw-settings__footer"><button type="button" class="inqw-button inqw-button--primary" data-inqw="sp-save"><?php esc_html_e( 'Save', 'inquiry-warden' ); ?></button></div>
					<div data-inqw="sp-msg" role="status" aria-live="polite"></div>
				</section>



				<section class="inqw-app__card inqw-settings" data-inqw-tab="access" data-inqw="access" aria-labelledby="inqw-access-title">
					<h2 class="inqw-settings__title" id="inqw-access-title"><?php esc_html_e( 'Access control', 'inquiry-warden' ); ?></h2>
					<p class="inqw-settings__help"><?php esc_html_e( 'Choose what each WordPress role may do in Inquiry Warden. Administrators always have full access. Capabilities marked "sensitive" give access to private data or change settings.', 'inquiry-warden' ); ?></p>
					<div class="inqw-field"><label class="inqw-field__label" for="inqw-access-role"><?php esc_html_e( 'Role', 'inquiry-warden' ); ?></label><select class="inqw-field__control" id="inqw-access-role" data-inqw="access-role"></select></div>
					<fieldset class="inqw-field inqw-field--group" data-inqw="access-caps"><legend class="inqw-field__label"><?php esc_html_e( 'This role may', 'inquiry-warden' ); ?></legend></fieldset>
					<div class="inqw-settings__footer">
						<button type="button" class="inqw-button inqw-button--primary" data-inqw="access-save"><?php esc_html_e( 'Save access', 'inquiry-warden' ); ?></button>
						<button type="button" class="inqw-button" data-inqw="access-reset"><?php esc_html_e( 'Reset to defaults', 'inquiry-warden' ); ?></button>
					</div>
					<div data-inqw="access-msg" role="status" aria-live="polite"></div>
					<ul class="inqw-stats__list" data-inqw="access-log"></ul>
				</section>



				<section class="inqw-app__card inqw-settings" data-inqw-tab="detection" data-inqw="conversion" aria-labelledby="inqw-conv-title">
					<h2 class="inqw-settings__title" id="inqw-conv-title"><?php esc_html_e( 'Conversion tracking', 'inquiry-warden' ); ?></h2>
					<p class="inqw-settings__help"><?php esc_html_e( 'Off by default. When on, pages that contain a monitored form count how often the form is shown, so Analytics can show a conversion rate. Only one number per form and day is stored in your own database. No cookie is set; no IP address, browser details, page address or visitor identifier is stored; nothing is sent to any other service. Visitors whose browser sends Do Not Track or Global Privacy Control are not counted, and robots are ignored.', 'inquiry-warden' ); ?></p>
					<label class="inqw-settings__check"><input type="checkbox" data-inqw="conv-enabled"> <?php esc_html_e( 'Count form views', 'inquiry-warden' ); ?></label>
					<div class="inqw-settings__footer"><button type="button" class="inqw-button inqw-button--primary" data-inqw="conv-save"><?php esc_html_e( 'Save', 'inquiry-warden' ); ?></button></div>
					<div data-inqw="conv-msg" role="status" aria-live="polite"></div>
				</section>

				<section class="inqw-app__card inqw-settings" data-inqw-tab="alerts" data-inqw="quiet" aria-labelledby="inqw-quiet-title">
					<h2 class="inqw-settings__title" id="inqw-quiet-title"><?php esc_html_e( 'Quiet hours', 'inquiry-warden' ); ?></h2>
					<p class="inqw-settings__help"><?php esc_html_e( 'During quiet hours (in your website time zone) minor alerts and recovery messages are held and sent when the quiet time ends. A window that crosses midnight belongs to the day it starts on.', 'inquiry-warden' ); ?></p>
					<label class="inqw-settings__check"><input type="checkbox" data-inqw="q-enabled"> <?php esc_html_e( 'Use quiet hours', 'inquiry-warden' ); ?></label>
					<div class="inqw-field"><label class="inqw-field__label" for="inqw-q-start"><?php esc_html_e( 'Starts at', 'inquiry-warden' ); ?></label><input class="inqw-field__control" type="time" id="inqw-q-start" data-inqw="q-start"></div>
					<div class="inqw-field"><label class="inqw-field__label" for="inqw-q-end"><?php esc_html_e( 'Ends at', 'inquiry-warden' ); ?></label><input class="inqw-field__control" type="time" id="inqw-q-end" data-inqw="q-end"></div>
					<fieldset class="inqw-field inqw-field--group" data-inqw="q-days"><legend class="inqw-field__label"><?php esc_html_e( 'Days the quiet time starts on', 'inquiry-warden' ); ?></legend></fieldset>
					<label class="inqw-settings__check"><input type="checkbox" data-inqw="q-bypass"> <?php esc_html_e( 'Critical alerts may break quiet hours', 'inquiry-warden' ); ?></label>
					<div class="inqw-settings__footer"><button type="button" class="inqw-button inqw-button--primary" data-inqw="q-save"><?php esc_html_e( 'Save quiet hours', 'inquiry-warden' ); ?></button></div>
					<div data-inqw="q-msg" role="status" aria-live="polite"></div>
				</section>

				<section class="inqw-app__card inqw-settings" data-inqw-tab="alerts" data-inqw="escalation" aria-labelledby="inqw-esc-title">
					<h2 class="inqw-settings__title" id="inqw-esc-title"><?php esc_html_e( 'Escalation', 'inquiry-warden' ); ?></h2>
					<p class="inqw-settings__help"><?php esc_html_e( 'If a critical alert is not acknowledged in time, more people are told. Acknowledge an alert on the Alerts screen to stop its escalation.', 'inquiry-warden' ); ?></p>
					<label class="inqw-settings__check"><input type="checkbox" data-inqw="esc-enabled"> <?php esc_html_e( 'Escalate unacknowledged critical alerts', 'inquiry-warden' ); ?></label>
					<div class="inqw-field"><label class="inqw-field__label" for="inqw-esc-l1"><?php esc_html_e( 'First escalation after (minutes)', 'inquiry-warden' ); ?></label><input class="inqw-field__control" type="number" id="inqw-esc-l1" data-inqw="esc-l1" min="5" max="1440"></div>
					<div class="inqw-field"><label class="inqw-field__label" for="inqw-esc-l2"><?php esc_html_e( 'Second escalation after (minutes)', 'inquiry-warden' ); ?></label><input class="inqw-field__control" type="number" id="inqw-esc-l2" data-inqw="esc-l2" min="10" max="2880"></div>
					<div class="inqw-field"><label class="inqw-field__label" for="inqw-esc-rc"><?php esc_html_e( 'Tell these people (one address per line, up to 5; empty = site administrator)', 'inquiry-warden' ); ?></label><textarea class="inqw-field__control" id="inqw-esc-rc" data-inqw="esc-rc" rows="3" maxlength="600"></textarea></div>
					<div class="inqw-settings__footer"><button type="button" class="inqw-button inqw-button--primary" data-inqw="esc-save"><?php esc_html_e( 'Save escalation', 'inquiry-warden' ); ?></button></div>
					<div data-inqw="esc-msg" role="status" aria-live="polite"></div>
				</section>

				<section class="inqw-app__card inqw-settings" data-inqw-tab="alerts" data-inqw="rules" aria-labelledby="inqw-rules-title">
					<h2 class="inqw-settings__title" id="inqw-rules-title"><?php esc_html_e( 'Alert rules', 'inquiry-warden' ); ?></h2>
					<p class="inqw-settings__help"><?php esc_html_e( 'Without rules every alert goes to every channel. Once you add a rule, only enabled rules decide where an alert is sent; an alert that matches no rule is still listed on the Alerts screen but not sent.', 'inquiry-warden' ); ?></p>
					<div data-inqw="rules-list"></div>
					<div class="inqw-field"><label class="inqw-field__label" for="inqw-rule-name"><?php esc_html_e( 'Rule name', 'inquiry-warden' ); ?></label><input class="inqw-field__control" type="text" id="inqw-rule-name" data-inqw="rule-name" maxlength="60"></div>
					<div class="inqw-field"><label class="inqw-field__label" for="inqw-rule-kinds"><?php esc_html_e( 'Problems (hold Ctrl to pick several; none = all)', 'inquiry-warden' ); ?></label><select class="inqw-field__control" id="inqw-rule-kinds" data-inqw="rule-kinds" multiple size="4"></select></div>
					<div class="inqw-field"><label class="inqw-field__label" for="inqw-rule-sev"><?php esc_html_e( 'Only from this severity up', 'inquiry-warden' ); ?></label><select class="inqw-field__control" id="inqw-rule-sev" data-inqw="rule-sev"></select></div>
					<div class="inqw-field"><label class="inqw-field__label" for="inqw-rule-min"><?php esc_html_e( 'Only after this many times (1-10)', 'inquiry-warden' ); ?></label><input class="inqw-field__control" type="number" id="inqw-rule-min" data-inqw="rule-min" min="1" max="10" value="1"></div>
					<div class="inqw-field"><label class="inqw-field__label" for="inqw-rule-channels"><?php esc_html_e( 'Send to (none = all channels)', 'inquiry-warden' ); ?></label><select class="inqw-field__control" id="inqw-rule-channels" data-inqw="rule-channels" multiple size="4"></select></div>
					<div class="inqw-settings__footer"><button type="button" class="inqw-button" data-inqw="rule-add"><?php esc_html_e( 'Add rule', 'inquiry-warden' ); ?></button></div>
					<div data-inqw="rules-msg" role="status" aria-live="polite"></div>
				</section>

				<section class="inqw-app__card inqw-settings" data-inqw-tab="email" data-inqw="mailsetup" aria-labelledby="inqw-mailsetup-title">
					<h2 class="inqw-settings__title" id="inqw-mailsetup-title"><?php esc_html_e( 'Mail setup', 'inquiry-warden' ); ?></h2>
					<div data-inqw="mailsetup-body"></div>
				</section>

				<section class="inqw-app__card inqw-settings" data-inqw-tab="email" data-inqw="dnscheck" aria-labelledby="inqw-dns-title">
					<h2 class="inqw-settings__title" id="inqw-dns-title"><?php esc_html_e( 'DNS records (SPF, DKIM, DMARC, MX)', 'inquiry-warden' ); ?></h2>
					<p class="inqw-settings__help"><?php esc_html_e( 'Looks up the public DNS records of a domain with your server\'s normal DNS resolver. Only the domain name is looked up, and only when you press the button.', 'inquiry-warden' ); ?></p>
					<div class="inqw-field">
						<label class="inqw-field__label" for="inqw-dns-domain"><?php esc_html_e( 'Domain', 'inquiry-warden' ); ?></label>
						<input class="inqw-field__control" type="text" id="inqw-dns-domain" data-inqw="dns-domain" maxlength="253" autocomplete="off">
					</div>
					<div class="inqw-settings__footer"><button type="button" class="inqw-button" data-inqw="dns-run"><?php esc_html_e( 'Check DNS records', 'inquiry-warden' ); ?></button></div>
					<div data-inqw="dns-result" role="status" aria-live="polite"></div>
				</section>

				<section class="inqw-app__card inqw-settings" data-inqw-tab="email" data-inqw="mailtest" aria-labelledby="inqw-mailtest-title">
					<h2 class="inqw-settings__title" id="inqw-mailtest-title"><?php esc_html_e( 'Email test', 'inquiry-warden' ); ?></h2>
					<p class="inqw-settings__help"><?php esc_html_e( 'Sends one test email from your website to check that it can send email at all. It uses the same mail function as your forms.', 'inquiry-warden' ); ?></p>
					<div class="inqw-field">
						<label class="inqw-field__label" for="inqw-mailtest-to"><?php esc_html_e( 'Send the test to', 'inquiry-warden' ); ?></label>
						<input class="inqw-field__control" type="email" id="inqw-mailtest-to" data-inqw="mailtest-to" maxlength="190">
					</div>
					<div class="inqw-settings__footer"><button type="button" class="inqw-button inqw-button--primary" data-inqw="mailtest-send"><?php esc_html_e( 'Send test email', 'inquiry-warden' ); ?></button></div>
					<div data-inqw="mailtest-result" role="status" aria-live="polite"></div>
					<div data-inqw="mailtest-history"></div>
				</section>

				<?php
				/** Add-ons (and the Pro teasers) add their own settings cards here. */
				do_action( 'inqw_settings_cards' );
				?>
				</div>
				</div>
			</div>
		</div>
		<?php
	}
}
