<?php
namespace InquiryWarden\Email;

use InquiryWarden\Database\Db;
use InquiryWarden\Events\EventBus;
use InquiryWarden\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 33: records whether each notification email was handed to WordPress's mail system.
 * Stores no subject, no message and no visitor value; recipients are masked.
 */
final class Handoff implements \InquiryWarden\Core\Bootable {

	/** The only builder whose notification emails are recorded. For any other, no record does not mean no email. */
	public const BUILDER = 'cf7';

	/** @var string last wp_mail_failed message seen in this request */
	private static string $last_error = '';

	public static function init(): void {
		add_action( 'wp_mail_failed', array( self::class, 'remember_error' ), 5 );
		add_action( 'wpcf7_mail_sent', array( self::class, 'on_sent' ), 20 );
		add_action( 'wpcf7_mail_failed', array( self::class, 'on_failed' ), 20 );
	}

	/** @param mixed $error */
	public static function remember_error( $error ): void {
		self::$last_error = $error instanceof \WP_Error ? mb_substr( sanitize_text_field( $error->get_error_message() ), 0, 500 ) : '';
	}

	/** @param mixed $form */
	public static function on_sent( $form ): void {
		self::record( $form, 'handed_off' );
	}

	/** @param mixed $form */
	public static function on_failed( $form ): void {
		self::record( $form, 'failed' );
	}

	/** @param mixed $contact_form WPCF7_ContactForm */
	private static function record( $contact_form, string $status ): void {
		try {
			if ( ! is_object( $contact_form ) || ! method_exists( $contact_form, 'id' ) ) {
				return;
			}
			$form_id = (int) Db::var( "SELECT id FROM {forms} WHERE builder = 'cf7' AND external_id = %s", array( (string) $contact_form->id() ) );
			if ( ! $form_id ) {
				Logger::warning( 'Mail handoff for a form not known to the plugin yet', array( 'builder' => 'cf7' ), 'integration', 'handoff' );
				return;
			}
			$mail = (array) $contact_form->prop( 'mail' );
			$hint = self::hint( (string) ( $mail['recipient'] ?? '' ) );
			$err  = 'failed' === $status ? self::$last_error : '';
			$cat  = 'failed' === $status ? MailTest::classify( $err ) : 'accepted';
			if ( 'failed' === $status && '' === $err ) {
				$cat = 'unknown';
			}
			Db::insert( 'mail_events', array(
				'form_id'        => $form_id,
				'status'         => $status,
				'category'       => $cat,
				'error_message'  => '' === $err ? null : $err,
				'recipient_hint' => $hint,
				'created_at'     => gmdate( 'Y-m-d H:i:s' ),
			) );
			self::$last_error = '';
			EventBus::emit( 'failed' === $status ? 'mail.handoff_failed' : 'mail.handoff_ok', array(
				'form_id' => $form_id,
				'category' => $cat,
			) );
		} catch ( \Throwable $e ) {
			Logger::error( 'Mail handoff logging failed: ' . $e->getMessage(), array(), 'integration', 'handoff' );
		}
	}

	/** Masked view of the configured recipient(s); mail tags stay as written. */
	private static function hint( string $recipient ): string {
		$parts = array_filter( array_map( 'trim', explode( ',', $recipient ) ) );
		$out   = array();
		foreach ( array_slice( $parts, 0, 3 ) as $p ) {
			$out[] = '[_site_admin_email]' === $p ? '[site admin]' : ( 0 === strpos( $p, '[' ) ? '[field]' : ConfigCheck::mask_text( $p ) );
		}
		return mb_substr( implode( ', ', $out ), 0, 190 );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function for_form( int $form_id, int $page = 1, int $per_page = 10 ): array {
		$since = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
		$rows  = Db::results( 'SELECT status, COUNT(*) AS n FROM {mail_events} WHERE form_id = %d AND created_at >= %s GROUP BY status', array( $form_id, $since ) );
		$c     = array(
			'handed_off' => 0,
			'failed' => 0,
		);
		foreach ( (array) $rows as $r ) {
			$c[ $r->status ] = (int) $r->n;
		}
		$per   = max( 1, min( 100, $per_page ) );
		$page  = max( 1, $page );
		$list  = (array) Db::results( 'SELECT * FROM {mail_events} WHERE form_id = %d ORDER BY id DESC LIMIT %d OFFSET %d', array( $form_id, $per, ( $page - 1 ) * $per ) );
		$last  = (string) Db::var( 'SELECT status FROM {mail_events} WHERE form_id = %d ORDER BY id DESC LIMIT 1', array( $form_id ) );
		return array(
			'counts' => array(
				'ok_30d' => $c['handed_off'],
				'failed_30d' => $c['failed'],
				'last_status' => '' === $last ? null : $last,
			),
			'events' => array_map(
				static fn( $r ) => array(
					'id'         => (int) $r->id,
					'status'     => (string) $r->status,
					'category'   => (string) $r->category,
					'advice'     => MailTest::advice( (string) $r->category ),
					'error'      => $r->error_message,
					'recipient'  => (string) $r->recipient_hint,
					'created_at' => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $r->created_at . ' UTC' ) ),
				),
				$list
			),
		);
	}
}
