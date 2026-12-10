<?php
namespace InquiryWarden\Testing;

use InquiryWarden\Database\Db;
use InquiryWarden\Permissions\Caps;
use InquiryWarden\Support\Request;
use InquiryWarden\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Authenticated delivery of screenshot evidence stored by browser tests.
 */
final class Evidence implements \InquiryWarden\Core\Bootable {

	public const ACTION = 'inqw_shot';

	public static function init(): void {
		$handler = new self();
		add_action( 'admin_post_' . self::ACTION, array( $handler, 'handle' ) );
	}

	public static function url( int $check_id ): string {
		if ( ! Caps::can( Caps::VIEW_MONITORING ) ) {
			return '';
		}
		return add_query_arg(
			array(
				'action' => self::ACTION,
				'check' => $check_id,
				'_wpnonce' => wp_create_nonce( self::ACTION . '_' . $check_id ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	public function handle(): void {
		$id = Request::query()->absint( 'check' );
		if ( ! Caps::can( Caps::VIEW_MONITORING ) ) {
			wp_die( esc_html__( 'You are not allowed to view this file.', 'inquiry-warden' ), 403 );
		}
		check_admin_referer( self::ACTION . '_' . $id );
		$ev   = Db::var( 'SELECT evidence_json FROM {test_checks} WHERE id = %d', array( $id ) );
		$path = $ev ? ( (array) json_decode( $ev, true ) )['screenshot'] ?? '' : '';
		$file = $path ? Storage::resolve( (string) $path ) : null;
		if ( ! $file ) {
			wp_die( esc_html__( 'File not found.', 'inquiry-warden' ), 404 );
		}
		nocache_headers();
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Security-Policy: sandbox' );
		header( 'Content-Type: image/png' );
		header( 'Content-Length: ' . (string) filesize( $file ) );
		readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streaming a verified PNG after capability and nonce checks.
		exit;
	}
}
