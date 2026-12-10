<?php
namespace InquiryWarden\Email;

use InquiryWarden\Adapters\Registry;
use InquiryWarden\Database\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 30: static check of a form's notification email settings. Sends nothing.
 */
final class ConfigCheck {

	/** Mail tags every builder understands besides the form's own fields. */
	private const SPECIAL_TAG = '/^_(site_title|site_description|site_url|site_admin_email|url|date|time|post_[a-z_]+|user_[a-z_]+|remote_ip|user_agent|serial_number|invalid_fields|[a-z_]+)$/';

	/**
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function run( int $form_id ) {
		$form = Db::row( 'SELECT builder, external_id FROM {forms} WHERE id = %d', array( $form_id ) );
		if ( ! $form ) {
			return new \WP_Error( 'inqw_not_found', __( 'Form not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		$out     = array(
			'form_id' => $form_id,
			'builder' => (string) $form->builder,
			'supported' => false,
			'active' => null,
			'summary' => array(
				'pass' => 0,
				'warn' => 0,
				'fail' => 0,
			),
			'items' => array(),
			'reason' => '',
		);
		$adapter = Registry::get( (string) $form->builder );
		if ( ! $adapter || ! $adapter->is_available() || ! method_exists( $adapter, 'mail_config' ) ) {
			$out['reason'] = __( 'This form builder cannot report its email settings yet.', 'inquiry-warden' );
			return $out;
		}
		$cfg = $adapter->mail_config( (string) $form->external_id );
		if ( ! is_array( $cfg ) ) {
			return new \WP_Error( 'inqw_not_found', __( 'The form no longer exists in its form builder.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		$out['supported'] = true;
		$out['active']    = (bool) $cfg['active'];
		$out['items']     = self::evaluate( $cfg );
		foreach ( $out['items'] as $i ) {
			++$out['summary'][ $i['status'] ];
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $c normalised config: active, recipient, sender, subject, body, headers, fields(list of keys).
	 * @return array<int,array<string,string>>
	 */
	public static function evaluate( array $c ): array {
		$items = array();
		$add   = static function ( string $key, string $status, string $title, string $message ) use ( &$items ): void {
			$items[] = array(
				'key' => $key,
				'status' => $status,
				'title' => $title,
				'message' => $message,
			);
		};
		$fields    = array_map( 'strval', (array) ( $c['fields'] ?? array() ) );
		$tags_in   = static function ( string $s ): array {
			preg_match_all( '/\[([a-zA-Z0-9_\-.:]+)(?:\s[^\]]*)?\]/', $s, $m );
			return array_values( array_unique( $m[1] ) );
		};
		$is_visitor = static function ( string $s ) use ( $fields, $tags_in ): bool {
			foreach ( $tags_in( $s ) as $t ) {
				if ( in_array( $t, $fields, true ) ) {
					return true;
				}
			}
			return false;
		};

		// 1. enabled
		if ( empty( $c['active'] ) ) {
			$add( 'mail_enabled', 'fail', __( 'Notification email is on', 'inquiry-warden' ), __( 'The notification email is switched off for this form, so nobody is told about new messages.', 'inquiry-warden' ) );
		} else {
			$add( 'mail_enabled', 'pass', __( 'Notification email is on', 'inquiry-warden' ), __( 'The notification email is switched on.', 'inquiry-warden' ) );
		}

		// 2. recipient
		$recipient = trim( (string) ( $c['recipient'] ?? '' ) );
		$rtitle    = __( 'Recipient', 'inquiry-warden' );
		if ( '' === $recipient ) {
			$add( 'recipient_present', 'fail', $rtitle, __( 'No recipient is set, so the email has nowhere to go.', 'inquiry-warden' ) );
		} elseif ( $is_visitor( $recipient ) ) {
			$add( 'recipient_present', 'warn', $rtitle, __( 'The recipient is taken from a field the visitor fills in. Visitors could send your form\'s email to any address, and a bad or empty value stops the email.', 'inquiry-warden' ) );
		} else {
			$bad  = array();
			$good = array();
			foreach ( array_filter( array_map( 'trim', explode( ',', $recipient ) ) ) as $r ) {
				$addr = self::address( self::expand_special( $r ) );
				if ( is_email( $addr ) ) {
					$good[] = self::mask( $addr );
				} else {
					$bad[] = $r;
				}
			}
			if ( $bad ) {
				/* translators: %s: invalid entries */
				$add( 'recipient_present', 'fail', $rtitle, sprintf( __( 'These recipient entries are not valid email addresses: %s', 'inquiry-warden' ), implode( ', ', array_map( array( self::class, 'mask_text' ), $bad ) ) ) );
			} else {
				/* translators: %s: masked addresses */
				$add( 'recipient_present', 'pass', $rtitle, sprintf( __( 'Sends to: %s', 'inquiry-warden' ), implode( ', ', $good ) ) );
			}
		}

		// 3. sender
		$sender = trim( (string) ( $c['sender'] ?? '' ) );
		$stitle = __( 'Sender (From address)', 'inquiry-warden' );
		if ( '' === $sender ) {
			$add( 'sender_valid', 'fail', $stitle, __( 'No sender is set. Mail servers may reject an email without a valid From address.', 'inquiry-warden' ) );
		} elseif ( $is_visitor( $sender ) ) {
			$add( 'sender_valid', 'warn', $stitle, __( 'The sender is the visitor\'s own address. Many mail providers reject or mark such emails as spam because the website is not allowed to send for that domain. Use an address of your own site as sender and put the visitor in Reply-To.', 'inquiry-warden' ) );
		} else {
			$addr = self::address( self::expand_special( $sender ) );
			if ( ! is_email( $addr ) ) {
				$add( 'sender_valid', 'fail', $stitle, __( 'The sender is not a valid email address.', 'inquiry-warden' ) );
			} else {
				$site = strtolower( (string) preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
				$dom  = strtolower( (string) substr( strrchr( $addr, '@' ), 1 ) );
				if ( $dom !== $site && ! str_ends_with( $site, '.' . $dom ) && ! str_ends_with( $dom, '.' . $site ) ) {
					/* translators: %s: domain */
					$add( 'sender_valid', 'warn', $stitle, sprintf( __( 'The sender uses the domain "%s", which is not this website\'s domain. Mail may be treated as spam unless that domain allows this server to send for it (SPF/DKIM).', 'inquiry-warden' ), $dom ) );
				} else {
					$add( 'sender_valid', 'pass', $stitle, __( 'The sender is a valid address on this website\'s domain.', 'inquiry-warden' ) );
				}
			}
		}

		// 4. subject
		$subject = trim( (string) ( $c['subject'] ?? '' ) );
		$add( 'subject_present', '' === $subject ? 'warn' : 'pass', __( 'Subject', 'inquiry-warden' ), '' === $subject ? __( 'The subject is empty. Emails without a subject are often filtered as spam.', 'inquiry-warden' ) : __( 'A subject is set.', 'inquiry-warden' ) );

		// 5. message
		$body  = trim( (string) ( $c['body'] ?? '' ) );
		$btext = __( 'Message', 'inquiry-warden' );
		if ( '' === $body ) {
			$add( 'body_present', 'fail', $btext, __( 'The message is empty, so you would receive an email without the visitor\'s answers.', 'inquiry-warden' ) );
		} elseif ( $fields && ! $is_visitor( $body ) ) {
			$add( 'body_present', 'warn', $btext, __( 'The message does not contain any field of the form, so the visitor\'s answers would not be in the email.', 'inquiry-warden' ) );
		} else {
			$add( 'body_present', 'pass', $btext, __( 'The message includes the visitor\'s answers.', 'inquiry-warden' ) );
		}

		// 6. unknown mail tags anywhere
		$unknown = array();
		foreach ( array( $recipient, $sender, $subject, $body, (string) ( $c['headers'] ?? '' ) ) as $s ) {
			foreach ( $tags_in( $s ) as $t ) {
				if ( ! in_array( $t, $fields, true ) && ! preg_match( self::SPECIAL_TAG, $t ) ) {
					$unknown[ $t ] = true;
				}
			}
		}
		if ( $unknown ) {
			/* translators: %s: tag names */
			$add( 'tags_exist', 'fail', __( 'Mail tags', 'inquiry-warden' ), sprintf( __( 'These mail tags do not match any field of the form, so they stay empty or break the email: %s', 'inquiry-warden' ), implode( ', ', array_map( 'sanitize_text_field', array_keys( $unknown ) ) ) ) );
		} else {
			$add( 'tags_exist', 'pass', __( 'Mail tags', 'inquiry-warden' ), __( 'Every mail tag matches a field of the form.', 'inquiry-warden' ) );
		}

		// 7. reply-to
		$headers = (string) ( $c['headers'] ?? '' );
		if ( preg_match( '/^\s*reply-to\s*:/im', $headers ) ) {
			$add( 'reply_to', 'pass', __( 'Reply-To', 'inquiry-warden' ), __( 'A Reply-To header is set, so replying goes to the visitor.', 'inquiry-warden' ) );
		} else {
			$add( 'reply_to', 'warn', __( 'Reply-To', 'inquiry-warden' ), __( 'No Reply-To header is set. Replying to the notification will not reach the visitor unless you add one.', 'inquiry-warden' ) );
		}
		return $items;
	}

	/** Replace special mail tags that stand for site addresses. */
	private static function expand_special( string $s ): string {
		return str_replace( array( '[_site_admin_email]', '[_site_title]' ), array( (string) get_option( 'admin_email' ), (string) get_bloginfo( 'name' ) ), $s );
	}

	/** Address part of "Name <email>" or a bare address. */
	private static function address( string $s ): string {
		$s = trim( $s );
		return preg_match( '/<([^>]+)>\s*$/', $s, $m ) ? trim( $m[1] ) : $s;
	}

	public static function mask( string $email ): string {
		$p = explode( '@', $email, 2 );
		return isset( $p[1] ) ? mb_substr( $p[0], 0, 1 ) . '***@' . $p[1] : $email;
	}

	public static function mask_text( string $s ): string {
		return false !== strpos( $s, '@' ) ? self::mask( self::address( $s ) ) : sanitize_text_field( $s );
	}
}
