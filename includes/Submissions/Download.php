<?php
namespace InquiryWarden\Submissions;

use InquiryWarden\Database\Db;
use InquiryWarden\Logging\Logger;
use InquiryWarden\Permissions\Caps;
use InquiryWarden\Support\Request;
use InquiryWarden\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 15: authenticated download of a stored attachment.
 * Needs a nonce bound to the attachment id and the capabilities to view
 * submissions and private fields (uploaded files can contain personal data).
 */
final class Download implements \InquiryWarden\Core\Bootable {

	public const ACTION = 'inqw_download';

	public static function init(): void {
		$handler = new self();
		add_action( 'admin_post_' . self::ACTION, array( $handler, 'handle' ) );
	}

	/** Download URL for an attachment, or '' when the current user may not download. */
	public static function url( int $attachment_id ): string {
		if ( ! self::allowed() ) {
			return '';
		}
		return add_query_arg(
			array(
				'action' => self::ACTION,
				'id' => $attachment_id,
				'_wpnonce' => wp_create_nonce( self::ACTION . '_' . $attachment_id ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	public static function allowed(): bool {
		return Caps::can( Caps::VIEW_SUBMISSIONS ) && Caps::can( Caps::VIEW_PRIVATE_FIELDS );
	}

	public function handle(): void {
		$id = Request::query()->absint( 'id' );
		if ( ! self::allowed() ) {
			wp_die( esc_html__( 'You are not allowed to download this file.', 'inquiry-warden' ), 403 );
		}
		check_admin_referer( self::ACTION . '_' . $id );

		$row = Db::row( "SELECT * FROM {submission_attachments} WHERE id = %d AND status = 'stored'", array( $id ) );
		$file = $row ? Storage::resolve( (string) $row->stored_path ) : null;
		if ( ! $row || ! $file ) {
			wp_die( esc_html__( 'File not found.', 'inquiry-warden' ), 404 );
		}

		Logger::info( 'Attachment downloaded', array(
			'attachment_id' => $id,
			'submission_id' => (int) $row->submission_id,
			'user_id' => get_current_user_id(),
		), 'integration', 'attachments' );

		$name = sanitize_file_name( (string) $row->original_name );
		nocache_headers();
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"; filename*=UTF-8\'\'' . rawurlencode( $name ) );
		header( 'Content-Length: ' . (string) filesize( $file ) );
		readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streaming a protected file after capability and nonce checks.
		exit;
	}
}
