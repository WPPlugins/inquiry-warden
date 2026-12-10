<?php
namespace InquiryWarden\Email;

use InquiryWarden\Adapters\Registry;
use InquiryWarden\Database\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 36: step-by-step delivery timeline of one submission. No submission values are returned.
 */
final class Timeline {

	/** @return array<string,mixed>|null */
	public static function for_submission( int $id ): ?array {
		$s = Db::row( 'SELECT id, form_id, submitted_at, captured_at, is_synthetic FROM {submissions} WHERE id = %d', array( $id ) );
		if ( ! $s ) {
			return null;
		}
		$iso      = static fn( $v ) => $v ? gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $v . ' UTC' ) ) : null;
		$sub_ts   = (int) strtotime( $s->submitted_at . ' UTC' );
		$cap_ts   = (int) strtotime( $s->captured_at . ' UTC' );
		$delay    = max( 0, $cap_ts - $sub_ts );
		$steps    = array();
		$steps[]  = array(
			'key' => 'submitted',
			'status' => 'done',
			'title' => __( 'Submitted on your website', 'inquiry-warden' ),
			'at' => $iso( $s->submitted_at ),
			'detail' => '',
		);
		$steps[]  = array(
			'key'    => 'captured',
			'status' => 'done',
			'title'  => __( 'Saved by Inquiry Warden', 'inquiry-warden' ),
			'at'     => $iso( $s->captured_at ),
			/* translators: %d: seconds */
			'detail' => $delay > 300 ? sprintf( __( 'Saved %d seconds after it was sent (the first attempt had to be retried).', 'inquiry-warden' ), $delay ) : '',
		);

		$mail = array(
			'key' => 'notification',
			'status' => 'unknown',
			'title' => __( 'Notification email', 'inquiry-warden' ),
			'at' => null,
			'detail' => __( 'This form builder does not report email handover.', 'inquiry-warden' ),
		);
		if ( (int) $s->is_synthetic ) {
			$mail['detail'] = __( 'Not applicable: this entry was imported, recovered or created by a test.', 'inquiry-warden' );
		} else {
			$active = null;
			$form   = Db::row( 'SELECT builder, external_id FROM {forms} WHERE id = %d', array( (int) $s->form_id ) );
			$adapter = $form ? Registry::get( (string) $form->builder ) : null;
			if ( $form && $adapter && $adapter->is_available() && method_exists( $adapter, 'mail_config' ) ) {
				$cfg    = $adapter->mail_config( (string) $form->external_id );
				$active = is_array( $cfg ) ? (bool) $cfg['active'] : null;
			}
			$e  = Db::row( 'SELECT * FROM {mail_events} WHERE form_id = %d AND created_at >= DATE_SUB(%s, INTERVAL %d SECOND) AND created_at <= DATE_ADD(%s, INTERVAL %d SECOND) ORDER BY ABS(TIMESTAMPDIFF(SECOND, created_at, %s)) ASC LIMIT 1', array(
				(int) $s->form_id,
				$s->submitted_at,
				FailureDetector::BEFORE,
				$s->submitted_at,
				FailureDetector::GRACE,
				$s->submitted_at,
			) );
			if ( $e ) {
				$mail['at'] = $iso( $e->created_at );
				if ( 'handed_off' === $e->status ) {
					$mail['status'] = 'done';
					$mail['detail'] = __( 'Handed to the mail system without an error.', 'inquiry-warden' );
				} else {
					$mail['status'] = 'failed';
					$mail['detail'] = MailTest::advice( (string) $e->category ) . ( $e->error_message ? ' (' . $e->error_message . ')' : '' );
				}
			} elseif ( ! $form || Handoff::BUILDER !== (string) $form->builder ) {
				$mail['status'] = 'unknown'; // Keeps the "does not report email handover" detail.
			} elseif ( false === $active ) {
				$mail['status'] = 'unknown';
				$mail['detail'] = __( 'Email notification is switched off for this form, so no email was expected.', 'inquiry-warden' );
			} elseif ( time() - $sub_ts < FailureDetector::GRACE ) {
				$mail['status'] = 'unknown';
				$mail['detail'] = __( 'Still within the first minutes; the email may not be recorded yet.', 'inquiry-warden' );
			} elseif ( null === $active ) {
				$mail['detail'] = __( 'No email handover was recorded and this form builder cannot say whether one was expected.', 'inquiry-warden' );
			} else {
				$mail['status'] = 'warn';
				$mail['detail'] = __( 'No notification email was recorded for this submission. It may not have been sent (spam-flagged submissions are not emailed by the form builder).', 'inquiry-warden' );
			}
		}
		$steps[] = $mail;
		$steps[] = array(
			'key' => 'arrival',
			'status' => 'unknown',
			'title' => __( 'Arrival in the inbox', 'inquiry-warden' ),
			'at' => null,
			'detail' => __( 'This cannot be checked automatically. Use the Email test with its confirmation link to prove that your website\'s email reaches your inbox.', 'inquiry-warden' ),
		);
		return array(
			'submission_id' => (int) $s->id,
			'form_id' => (int) $s->form_id,
			'steps' => $steps,
		);
	}
}
