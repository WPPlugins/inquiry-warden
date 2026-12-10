<?php
namespace InquiryWarden\Recovery;

use InquiryWarden\Admin\Menu;
use InquiryWarden\Alerts\Alerts;
use InquiryWarden\Conflicts\Detector;
use InquiryWarden\Diagnostics\RootCause;
use InquiryWarden\Discovery\Discovery;
use InquiryWarden\Testing\Runner;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 80: ordered next steps for an alert. Only two automatic actions exist, both safe and reversible.
 */
final class Suggestions {

	public const ACTIONS = array( 'retest', 'rescan' );

	private static function page( string $slug, string $extra = '' ): string {
		return admin_url( 'admin.php?page=' . $slug . $extra );
	}

	/**
	 * @param array<string,mixed> $alert from Alerts::get()
	 * @return array<int,array<string,mixed>>
	 */
	public static function for_alert( array $alert ): array {
		$kind  = (string) $alert['kind'];
		$fid   = (int) $alert['form_id'];
		$steps = array();
		$add   = static function ( string $id, string $title, string $why, string $type, array $more = array() ) use ( &$steps ): void {
			$steps[] = array(
				'id' => $id,
				'title' => $title,
				'why' => $why,
				'type' => $type,
				'safe' => true,
			) + $more;
		};
		$cat = 'integration';
		try {
			$rc  = RootCause::for_alert( $alert );
			$cat = (string) ( $rc[0]['problem']['category'] ?? 'integration' );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		$retest = static fn() => $add( 'retest', __( 'Run the test again', 'inquiry-warden' ), __( 'The problem may already be over. A passing test closes this alert by itself.', 'inquiry-warden' ), 'action', array( 'action' => 'retest' ) );
		$guide  = static fn() => $add( 'guide', __( 'Follow the troubleshooting guide for this kind of problem', 'inquiry-warden' ), __( 'A checklist of the usual causes, most common first.', 'inquiry-warden' ), 'link', array( 'url' => self::page( Menu::GUIDE_SLUG, '&category=' . rawurlencode( $cat ) ) ) );
		$change = static function () use ( $add, $fid ): void {
			try {
				$c = Detector::for_form( $fid );
				if ( $c['candidates'] && 'high' === $c['candidates'][0]['likelihood'] ) {
					$x = $c['candidates'][0];
					$add( 'change', sprintf( /* translators: 1: kind of change, 2: name */ __( 'Review the recent change: %1$s %2$s', 'inquiry-warden' ), strtolower( $x['label'] ), $x['name'] ), sprintf( /* translators: %d: minutes */ __( 'It happened %d minutes before the first failure. If you can, undo it on a copy of the site first.', 'inquiry-warden' ), $x['minutes_before'] ), 'link', array( 'url' => self::page( Menu::SLUG, '&form=' . $fid ) ) );
				}
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		};
		if ( 'test_failure' === $kind ) {
			$retest();
			$change();
			if ( 'rendering' === $cat ) {
				$add( 'rescan', __( 'Rescan your forms', 'inquiry-warden' ), __( 'The form may have been moved or removed from its page; a rescan updates where the plugin looks.', 'inquiry-warden' ), 'action', array( 'action' => 'rescan' ) );
			}
			$guide();
			$add( 'form', __( 'Open the form details', 'inquiry-warden' ), __( 'See the latest test results, pages and history of this form.', 'inquiry-warden' ), 'link', array( 'url' => self::page( Menu::SLUG, '&form=' . $fid ) ) );
		} elseif ( 0 === strpos( $kind, 'email_' ) ) {
			$add( 'mail_setup', __( 'Check the mail setup and send a test email', 'inquiry-warden' ), __( 'Notification emails depend on the mail setup of this website.', 'inquiry-warden' ), 'link', array( 'url' => self::page( Menu::SETTINGS_SLUG ) ) );
			$guide();
			$add( 'recovery', __( 'Read the recent submissions in the Inbox', 'inquiry-warden' ), __( 'While emails fail, enquiries can arrive without anyone being told. The Inbox lists the ones that were saved.', 'inquiry-warden' ), 'link', array( 'url' => self::page( Menu::INBOX_SLUG ) ) );
			$add( 'analytics', __( 'See how often emails fail', 'inquiry-warden' ), __( 'The email analytics show the trend and the reasons.', 'inquiry-warden' ), 'link', array( 'url' => self::page( Menu::ANALYTICS_SLUG ) ) );
		} elseif ( 'volume_drop' === $kind ) {
			$retest();
			$add( 'recovery', __( 'Check for submissions that need to be recovered', 'inquiry-warden' ), __( 'If visitors submitted but nothing arrived, the Recovery screen may list them.', 'inquiry-warden' ), 'link', array( 'url' => self::page( Menu::RECOVERY_SLUG ) ) );
			$change();
			$guide();
			$add( 'analytics', __( 'Compare with earlier weeks', 'inquiry-warden' ), __( 'The analytics show whether this is a real drop or a normal quiet period.', 'inquiry-warden' ), 'link', array( 'url' => self::page( Menu::ANALYTICS_SLUG ) ) );
		} elseif ( 'slow_down' === $kind || 'flapping' === $kind ) {
			$retest();
			$change();
			$guide();
			$add( 'analytics', __( 'See the speed and failure trend', 'inquiry-warden' ), __( 'The analytics show when it started.', 'inquiry-warden' ), 'link', array( 'url' => self::page( Menu::ANALYTICS_SLUG ) ) );
		} elseif ( 'webhook_failing' === $kind ) {
			$add( 'webhooks', __( 'Check the webhook addresses and their receivers', 'inquiry-warden' ), __( 'Open the webhook settings, send a test and look at the last result of each endpoint.', 'inquiry-warden' ), 'link', array( 'url' => self::page( Menu::SETTINGS_SLUG ) ) );
			$guide();
			$add( 'analytics', __( 'See the delivery results', 'inquiry-warden' ), __( 'The webhook section of the analytics shows successes, failures and the main reason.', 'inquiry-warden' ), 'link', array( 'url' => self::page( Menu::ANALYTICS_SLUG ) ) );
		} elseif ( 'tests_stale' === $kind ) {
			$retest();
			$guide();
			$add( 'settings', __( 'Check the test schedule', 'inquiry-warden' ), __( 'Scheduled tests need WordPress scheduled tasks (WP-Cron) to run.', 'inquiry-warden' ), 'link', array( 'url' => self::page( Menu::SETTINGS_SLUG ) ) );
		} else {
			$guide();
		}
		return $steps;
	}

	/**
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function run_action( int $alert_id, string $action, int $user_id ) {
		$a = Alerts::get( $alert_id );
		if ( ! $a ) {
			return new \WP_Error( 'inqw_not_found', __( 'Alert not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		if ( 'open' !== $a['status'] ) {
			return new \WP_Error( 'inqw_not_open', __( 'This alert is already closed.', 'inquiry-warden' ), array( 'status' => 409 ) );
		}
		$allowed = array_column( array_filter( self::for_alert( $a ), static fn( $s ) => 'action' === $s['type'] ), 'action' );
		if ( ! in_array( $action, self::ACTIONS, true ) || ! in_array( $action, $allowed, true ) ) {
			return new \WP_Error( 'inqw_bad_action', __( 'This action is not suggested for this alert.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		if ( 'rescan' === $action ) {
			$r = Discovery::run();
			return array(
				'action' => 'rescan',
				'created' => (int) $r['created'],
				'updated' => (int) $r['updated'],
				'deleted' => (int) $r['deleted'],
			);
		}
		$run = Runner::run_basic( (int) $a['form_id'], 'manual', $user_id );
		if ( is_wp_error( $run ) ) {
			return $run;
		}
		$after = Alerts::get( $alert_id );
		return array(
			'action' => 'retest',
			'status' => (string) ( $run['status'] ?? '' ),
			'run_id' => (int) ( $run['id'] ?? 0 ),
			'alert_closed' => $after && 'open' !== $after['status'],
		);
	}
}
