<?php
namespace InquiryWarden\Email;

use InquiryWarden\Database\Db;
use InquiryWarden\Events\EventBus;
use InquiryWarden\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 31: send one real test email through wp_mail() and report what WordPress could do.
 * "accepted" only means the mail transport accepted the message, not that it arrived.
 */
final class MailTest {

	public const LIMIT  = 5;
	public const WINDOW = 600;

	public const CATEGORIES = array( 'accepted', 'no_mail_function', 'smtp_connect', 'smtp_auth', 'invalid_address', 'unknown' );

	/**
	 * @return array<string,mixed>|\WP_Error the stored test.
	 */
	public static function send( string $recipient, int $user_id ) {
		$recipient = trim( $recipient );
		if ( ! is_email( $recipient ) ) {
			return new \WP_Error( 'inqw_bad_recipient', __( 'Enter one valid email address.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		$key   = 'inqw_mailtest_' . $user_id;
		$count = (int) get_transient( $key );
		if ( $count >= self::LIMIT ) {
			return new \WP_Error( 'inqw_rate_limited', __( 'Too many test emails. Please wait a few minutes.', 'inquiry-warden' ), array( 'status' => 429 ) );
		}
		set_transient( $key, $count + 1, self::WINDOW );

		$token     = bin2hex( random_bytes( 6 ) );
		$ctoken    = bin2hex( random_bytes( 16 ) );
		$transport = array(
			'type' => 'unknown',
			'host' => '',
			'port' => 0,
			'encryption' => '',
		);
		$error     = '';
		$on_init   = static function ( $mailer ) use ( &$transport ): void {
			$transport = array(
				'type'       => (string) $mailer->Mailer, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				'host'       => 'smtp' === $mailer->Mailer ? mb_substr( (string) $mailer->Host, 0, 120 ) : '', // phpcs:ignore WordPress.NamingConventions.ValidVariableName
				'port'       => 'smtp' === $mailer->Mailer ? (int) $mailer->Port : 0, // phpcs:ignore WordPress.NamingConventions.ValidVariableName
				'encryption' => 'smtp' === $mailer->Mailer ? (string) $mailer->SMTPSecure : '', // phpcs:ignore WordPress.NamingConventions.ValidVariableName
			);
		};
		$on_fail = static function ( $e ) use ( &$error ): void {
			$error = $e instanceof \WP_Error ? $e->get_error_message() : '';
		};
		add_action( 'phpmailer_init', $on_init, 9999 );
		add_action( 'wp_mail_failed', $on_fail );
		$start = microtime( true );
		try {
			/* translators: %s: site name */
			$subject = sprintf( __( 'Inquiry Warden mail test for %s', 'inquiry-warden' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
			$body    = sprintf( "%s\n\nTest code: %s\nSent: %s UTC\n\n%s\n%s", __( 'This is a test email sent from your website to check that it can send email. You can ignore it.', 'inquiry-warden' ), $token, gmdate( 'Y-m-d H:i:s' ), __( 'To confirm that this email reached you, open this link (valid for 7 days):', 'inquiry-warden' ), Receipt::url( $ctoken ) );
			$sent    = (bool) wp_mail( $recipient, $subject, $body );
		} catch ( \Throwable $e ) {
			$sent  = false;
			$error = $e->getMessage();
		} finally {
			remove_action( 'phpmailer_init', $on_init, 9999 );
			remove_action( 'wp_mail_failed', $on_fail );
		}
		$ms       = (int) round( ( microtime( true ) - $start ) * 1000 );
		$category = $sent ? 'accepted' : self::classify( $error );
		$row      = array(
			'user_id'          => $user_id,
			'recipient_masked' => ConfigCheck::mask( $recipient ),
			'token'            => $token,
			'confirm_hash'     => hash( 'sha256', $ctoken ),
			'status'           => $sent ? 'accepted' : 'failed',
			'category'         => $category,
			'error_message'    => $sent ? null : mb_substr( sanitize_text_field( $error ), 0, 500 ),
			'transport'        => mb_substr( $transport['type'], 0, 20 ),
			'host'             => mb_substr( $transport['host'], 0, 120 ),
			'port'             => $transport['port'],
			'encryption'       => mb_substr( $transport['encryption'], 0, 10 ),
			'duration_ms'      => $ms,
			'created_at'       => gmdate( 'Y-m-d H:i:s' ),
		);
		Db::insert( 'mail_tests', $row );
		$id = (int) Db::insert_id();
		EventBus::emit( 'mail.tested', array(
			'id' => $id,
			'status' => $row['status'],
			'category' => $category,
		) );
		if ( ! $sent ) {
			Logger::warning( 'Mail test failed: ' . $category, array( 'category' => $category ), 'integration', 'mail_test' );
		}
		return self::get( $id );
	}

	public static function classify( string $error ): string {
		$e = strtolower( $error );
		if ( false !== strpos( $e, 'could not instantiate mail function' ) || false !== strpos( $e, 'mail() has been disabled' ) ) {
			return 'no_mail_function';
		}
		if ( false !== strpos( $e, 'could not authenticate' ) || false !== strpos( $e, 'authentication' ) || false !== strpos( $e, 'username' ) || false !== strpos( $e, '535' ) ) {
			return 'smtp_auth';
		}
		if ( false !== strpos( $e, 'smtp connect() failed' ) || false !== strpos( $e, 'smtp error' ) || false !== strpos( $e, 'connection' ) || false !== strpos( $e, 'could not connect' ) ) {
			return 'smtp_connect';
		}
		if ( false !== strpos( $e, 'invalid address' ) || false !== strpos( $e, 'recipient' ) || false !== strpos( $e, 'you must provide at least one' ) ) {
			return 'invalid_address';
		}
		return 'unknown';
	}

	public static function advice( string $category ): string {
		switch ( $category ) {
			case 'accepted':
				return __( 'WordPress handed the email to its mail system without an error. Check the inbox (and spam folder) of the address you used. This does not prove it arrived.', 'inquiry-warden' );
			case 'no_mail_function':
				return __( 'Your server cannot send email with PHP\'s built-in mail function. Install an SMTP plugin and connect it to a real mail account, or ask your host to enable mail.', 'inquiry-warden' );
			case 'smtp_connect':
				return __( 'The mail server could not be reached. Check the SMTP host, port and encryption in your SMTP plugin, and that your host does not block outgoing mail ports.', 'inquiry-warden' );
			case 'smtp_auth':
				return __( 'The mail server refused the login. Check the SMTP username and password (or app password) in your SMTP plugin.', 'inquiry-warden' );
			case 'invalid_address':
				return __( 'The address or sender was rejected as invalid. Check the recipient and the "From" address.', 'inquiry-warden' );
		}
		return __( 'The email could not be sent for a reason that could not be identified. See the technical message below.', 'inquiry-warden' );
	}

	/** @return array<string,mixed>|null */
	public static function get( int $id ): ?array {
		$r = Db::row( 'SELECT * FROM {mail_tests} WHERE id = %d', array( $id ) );
		return $r ? self::present( $r ) : null;
	}

	/** @return array<int,array<string,mixed>> */
	public static function recent( int $limit = 10 ): array {
		$rows = Db::results( 'SELECT * FROM {mail_tests} ORDER BY id DESC LIMIT %d', array( max( 1, min( 50, $limit ) ) ) );
		return array_map( array( self::class, 'present' ), (array) $rows );
	}

	/**
	 * @param object $r
	 * @return array<string,mixed>
	 */
	private static function receipt_state( $r ): array {
		$made = (int) strtotime( $r->created_at . ' UTC' );
		if ( ! empty( $r->confirmed_at ) ) {
			$at = (int) strtotime( $r->confirmed_at . ' UTC' );
			return array(
				'state' => 'confirmed',
				'confirmed_at' => gmdate( 'Y-m-d\TH:i:s\Z', $at ),
				'minutes' => (int) max( 0, round( ( $at - $made ) / 60 ) ),
			);
		}
		if ( 'accepted' !== $r->status ) {
			return array(
				'state' => 'none',
				'confirmed_at' => null,
				'minutes' => null,
			);
		}
		return array(
			'state' => time() - $made > Receipt::VALID_FOR ? 'expired' : 'pending',
			'confirmed_at' => null,
			'minutes' => null,
		);
	}

	/** @param object $r */
	private static function present( $r ): array {
		return array(
			'id'           => (int) $r->id,
			'recipient'    => (string) $r->recipient_masked,
			'status'       => (string) $r->status,
			'category'     => (string) $r->category,
			'advice'       => self::advice( (string) $r->category ),
			'error'        => $r->error_message,
			'transport'    => array(
				'type' => (string) $r->transport,
				'host' => (string) $r->host,
				'port' => (int) $r->port,
				'encryption' => (string) $r->encryption,
			),
			'duration_ms'  => (int) $r->duration_ms,
			'created_at'   => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $r->created_at . ' UTC' ) ),
			'receipt'      => self::receipt_state( $r ),
		);
	}
}
