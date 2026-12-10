<?php
namespace InquiryWarden\Support;

use InquiryWarden\Database\Db;
use InquiryWarden\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 15: copies files uploaded through supported forms into protected
 * storage (opaque names, deny rules) and records their metadata.
 *
 * Validation: size cap, WordPress' own allowed-type list (so scripts such as
 * .php are never accepted) checked with wp_check_filetype_and_ext.
 * Status values: stored, blocked, failed, referenced (no file available).
 */
final class Attachments {

	public const MAX_BYTES = 10485760;

	/**
	 * @param array<string,mixed> $a {name, path?, mime?, size?}
	 * @return array{status:string,reason:string,stored_path:?string,mime:?string,size:int,sha256:?string}
	 */
	public static function ingest( array $a ): array {
		$name = sanitize_file_name( (string) ( $a['name'] ?? 'file' ) );
		$path = (string) ( $a['path'] ?? '' );
		$out  = array(
			'status' => 'referenced',
			'reason' => '',
			'stored_path' => null,
			'mime' => $a['mime'] ?? null,
			'size' => max( 0, (int) ( $a['size'] ?? 0 ) ),
			'sha256' => null,
		);

		if ( '' === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			return $out; // Nothing to copy (e.g. imported record).
		}
		$size = (int) filesize( $path );
		if ( $size > self::MAX_BYTES ) {
			return array_merge( $out, array(
				'status' => 'blocked',
				'reason' => 'too_large',
				'size' => $size,
			) );
		}
		$check = wp_check_filetype_and_ext( $path, $name );
		if ( empty( $check['type'] ) || empty( $check['ext'] ) ) {
			return array_merge( $out, array(
				'status' => 'blocked',
				'reason' => 'type_not_allowed',
				'size' => $size,
			) );
		}

		$bucket = bin2hex( random_bytes( 1 ) );
		$dir    = Storage::dir( 'files/' . $bucket );
		$file   = bin2hex( random_bytes( 16 ) );
		if ( ! copy( $path, $dir . $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- plain local copy into protected storage.
			Logger::error( 'Attachment could not be copied to protected storage', array(), 'integration', 'attachments' );
			return array_merge( $out, array(
				'status' => 'failed',
				'reason' => 'copy_failed',
				'size' => $size,
			) );
		}
		@chmod( $dir . $file, 0640 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- keep the stored file private to the web server user
		return array(
			'status'      => 'stored',
			'reason'      => '',
			'stored_path' => 'files/' . $bucket . '/' . $file,
			'mime'        => (string) $check['type'],
			'size'        => $size,
			'sha256'      => hash_file( 'sha256', $dir . $file ),
		);
	}

	/**
	 * Persist one attachment row for a submission.
	 *
	 * @param array<string,mixed> $a
	 */
	public static function record( int $submission_id, array $a ): void {
		$r = self::ingest( $a );
		Db::insert( 'submission_attachments', array(
			'submission_id' => $submission_id,
			'original_name' => substr( sanitize_file_name( (string) ( $a['name'] ?? 'file' ) ), 0, 255 ),
			'stored_path'   => $r['stored_path'],
			'mime_type'     => $r['mime'] ? substr( (string) $r['mime'], 0, 100 ) : null,
			'size_bytes'    => $r['size'],
			'sha256'        => $r['sha256'],
			'status'        => $r['status'],
			'created_at'    => gmdate( 'Y-m-d H:i:s' ),
		) );
		if ( 'blocked' === $r['status'] || 'failed' === $r['status'] ) {
			Logger::warning( 'Attachment not stored: ' . $r['reason'], array(
				'submission_id' => $submission_id,
				'status' => $r['status'],
			), 'integration', 'attachments' );
		}
	}
}
