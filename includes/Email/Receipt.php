<?php
namespace InquiryWarden\Email;

use InquiryWarden\Database\Db;
use InquiryWarden\Events\EventBus;
use InquiryWarden\Support\Request;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 34: one-time receipt confirmation link for mail tests. No tracking pixel; a person must click.
 */
final class Receipt implements \InquiryWarden\Core\Bootable {

	public const ACTION   = 'inqw_receipt';
	public const VALID_FOR = 7 * DAY_IN_SECONDS;

	public static function init(): void {
		$handler = new self();
		add_action( 'admin_post_nopriv_' . self::ACTION, array( $handler, 'handle' ) );
		add_action( 'admin_post_' . self::ACTION, array( $handler, 'handle' ) );
	}

	public static function url( string $token ): string {
		return add_query_arg( array(
			'action' => self::ACTION,
			't' => $token,
		), admin_url( 'admin-post.php' ) );
	}

	/** Mark a test confirmed. Returns true only the first time with a valid, unexpired token. */
	public static function confirm( string $token ): bool {
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
			return false;
		}
		$row = Db::row( 'SELECT id, created_at, confirmed_at, confirm_hash FROM {mail_tests} WHERE confirm_hash = %s', array( hash( 'sha256', $token ) ) );
		if ( ! $row || ! hash_equals( (string) $row->confirm_hash, hash( 'sha256', $token ) ) || null !== $row->confirmed_at ) {
			return false;
		}
		if ( time() - (int) strtotime( $row->created_at . ' UTC' ) > self::VALID_FOR ) {
			return false;
		}
		Db::update( 'mail_tests', array( 'confirmed_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => (int) $row->id ) );
		EventBus::emit( 'mail.receipt_confirmed', array( 'id' => (int) $row->id ) );
		return true;
	}

	public function handle(): void {
		// The unguessable one-time token is the credential, so there is no nonce.
		$token = Request::query()->string( 't', '', 200 );
		$done  = self::confirm( $token );
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Content-Type: text/html; charset=utf-8' );
		$msg = $done
			? __( 'Thank you. The test email reached you. This only confirms that the message arrived; you can close this page.', 'inquiry-warden' )
			: __( 'This confirmation link is not valid any more.', 'inquiry-warden' );
		echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>' . esc_html( get_bloginfo( 'name' ) ) . '</title></head><body style="font-family:sans-serif;max-width:480px;margin:15vh auto;padding:0 16px"><p>' . esc_html( $msg ) . '</p></body></html>';
		exit;
	}
}
