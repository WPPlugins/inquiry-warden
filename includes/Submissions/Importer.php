<?php
namespace InquiryWarden\Submissions;

use InquiryWarden\Adapters\SubmissionValidator;
use InquiryWarden\Capture\Recorder;
use InquiryWarden\Database\Db;
use InquiryWarden\Logging\Logger;
use InquiryWarden\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 13: two-step import (preview, then commit) of files produced by the
 * export feature. Never overwrites existing submissions; duplicates are skipped.
 */
final class Importer {

	public const MAX_BYTES = 10485760;
	public const MAX_ROWS  = 20000;
	public const TTL       = 3600;
	private const FIXED    = array( 'id', 'form', 'builder', 'submitted_at_utc', 'status', 'starred', 'archived', 'test', 'source_url' );

	/**
	 * Parse and validate an uploaded file and keep the valid rows for the commit step.
	 *
	 * @param array<string,mixed> $file one entry of $_FILES / WP_REST_Request::get_file_params().
	 * @return array<string,mixed>|\WP_Error summary incl. token.
	 */
	public static function preview( array $file ) {
		$name = (string) ( $file['name'] ?? '' );
		$tmp  = (string) ( $file['tmp_name'] ?? '' );
		$ext  = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( '' === $tmp || ! is_readable( $tmp ) || ! empty( $file['error'] ) ) {
			return new \WP_Error( 'inqw_import_upload', __( 'The file could not be read.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		if ( ! in_array( $ext, array( 'json', 'csv' ), true ) ) {
			return new \WP_Error( 'inqw_import_type', __( 'Only .json and .csv files exported by Inquiry Warden can be imported.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		if ( filesize( $tmp ) > self::MAX_BYTES ) {
			return new \WP_Error( 'inqw_import_size', __( 'The file is larger than 10 MB.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		$raw = (string) file_get_contents( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( '' !== $raw && ! mb_check_encoding( $raw, 'UTF-8' ) ) {
			return new \WP_Error( 'inqw_import_utf8', __( 'The file is not valid UTF-8.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		$raw = preg_replace( '/^\xEF\xBB\xBF/', '', $raw );

		$records = 'json' === $ext ? self::records_from_json( $raw ) : self::records_from_csv( $raw );
		if ( is_wp_error( $records ) ) {
			return $records;
		}
		if ( count( $records ) > self::MAX_ROWS ) {
			return new \WP_Error( 'inqw_import_rows', __( 'The file has more than 20,000 rows.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}

		$valid      = array();
		$invalid    = array();
		$duplicates = 0;
		$seen       = array();
		foreach ( $records as $i => $rec ) {
			$line = $i + 1;
			$norm = self::normalize( (array) $rec );
			if ( is_wp_error( $norm ) ) {
				$invalid[] = array(
					'row' => $line,
					'reason' => $norm->get_error_message(),
				);
				continue;
			}
			$hash = Recorder::event_hash( $norm );
			if ( isset( $seen[ $hash ] ) || self::exists( $norm, $hash ) ) {
				++$duplicates;
				continue;
			}
			$seen[ $hash ] = true;
			$valid[]       = $norm;
		}

		$token = bin2hex( random_bytes( 16 ) );
		$dir   = Storage::dir( 'tmp' );
		Storage::purge_older_than( 'tmp', self::TTL );
		file_put_contents( $dir . $token . '.json', wp_json_encode( array(
			'user_id' => get_current_user_id(),
			'rows' => $valid,
		) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		return array(
			'token'      => $token,
			'format'     => $ext,
			'total'      => count( $records ),
			'valid'      => count( $valid ),
			'duplicates' => $duplicates,
			'invalid'    => count( $invalid ),
			'problems'   => array_slice( $invalid, 0, 20 ),
			'expires_in' => self::TTL,
		);
	}

	/**
	 * Insert the rows kept by the preview.
	 *
	 * @return array<string,int>|\WP_Error
	 */
	public static function commit( string $token ) {
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
			return new \WP_Error( 'inqw_import_token', __( 'Unknown import. Please preview the file again.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		$path = Storage::dir( 'tmp' ) . $token . '.json';
		if ( ! is_file( $path ) || filemtime( $path ) < time() - self::TTL ) {
			return new \WP_Error( 'inqw_import_expired', __( 'The preview has expired. Please preview the file again.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		$data = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! is_array( $data ) || (int) ( $data['user_id'] ?? 0 ) !== get_current_user_id() ) {
			return new \WP_Error( 'inqw_import_token', __( 'Unknown import. Please preview the file again.', 'inquiry-warden' ), array( 'status' => 403 ) );
		}
		$inserted   = 0;
		$duplicates = 0;
		$failed     = 0;
		foreach ( (array) $data['rows'] as $row ) {
			try {
				$id = Recorder::record( $row );
				if ( $id && ! Recorder::$last_was_duplicate ) {
					++$inserted;
				} else {
					++$duplicates;
				}
			} catch ( \Throwable $e ) {
				++$failed;
			}
		}
		wp_delete_file( $path );
		Logger::info( 'Submissions imported', array(
			'user_id' => get_current_user_id(),
			'inserted' => $inserted,
			'duplicates' => $duplicates,
			'failed' => $failed,
		), 'integration', 'import' );
		return array(
			'inserted' => $inserted,
			'duplicates' => $duplicates,
			'failed' => $failed,
		);
	}

	/** @return array<int,array<string,mixed>>|\WP_Error */
	private static function records_from_json( string $raw ) {
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) || ( $data && array_keys( $data ) !== range( 0, count( $data ) - 1 ) ) ) {
			return new \WP_Error( 'inqw_import_json', __( 'The JSON file must contain a list of submissions exported by Inquiry Warden.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		return $data;
	}

	/** @return array<int,array<string,mixed>>|\WP_Error */
	private static function records_from_csv( string $raw ) {
		$rows = array();
		$fh   = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- in-memory stream, not a file.
		fwrite( $fh, $raw ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- in-memory stream.
		rewind( $fh );
		$header = fgetcsv( $fh, 0, ',', '"', '\\' );
		if ( ! is_array( $header ) || array_slice( $header, 0, count( self::FIXED ) ) !== self::FIXED ) {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- in-memory stream.
			return new \WP_Error( 'inqw_import_csv', __( 'The CSV header does not match an Inquiry Warden export.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		$keys = array_slice( $header, count( self::FIXED ) );
		while ( false !== ( $line = fgetcsv( $fh, 0, ',', '"', '\\' ) ) ) {
			if ( array( null ) === $line ) {
				continue;
			}
			$rec           = array_combine( self::FIXED, array_pad( array_slice( $line, 0, count( self::FIXED ) ), count( self::FIXED ), '' ) );
			$rec['fields'] = array();
			foreach ( $keys as $i => $k ) {
				$v = (string) ( $line[ count( self::FIXED ) + $i ] ?? '' );
				if ( '' !== $v ) {
					$rec['fields'][ $k ] = $v;
				}
			}
			$rows[] = $rec;
			if ( count( $rows ) > self::MAX_ROWS ) {
				break;
			}
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- in-memory stream.
		return $rows;
	}

	/**
	 * @param array<string,mixed> $rec
	 * @return array<string,mixed>|\WP_Error normalized submission (contract) or error with reason.
	 */
	private static function normalize( array $rec ) {
		$builder = (string) ( $rec['builder'] ?? '' );
		$form    = (string) ( $rec['form'] ?? '' );
		if ( ! preg_match( '/^[a-z0-9_]{2,40}$/', $builder ) ) {
			return new \WP_Error( 'x', __( 'Missing or invalid builder.', 'inquiry-warden' ) );
		}
		if ( '' === trim( $form ) ) {
			// The plugin's own export leaves the form blank for submissions whose form is gone; they must import back.
			$form = '(unknown form)';
		}
		$ts = strtotime( (string) ( $rec['submitted_at_utc'] ?? '' ) );
		if ( false === $ts || $ts < 0 || $ts > time() + 86400 ) {
			return new \WP_Error( 'x', __( 'Missing or invalid date.', 'inquiry-warden' ) );
		}
		if ( ! isset( $rec['fields'] ) || ! is_array( $rec['fields'] ) ) {
			return new \WP_Error( 'x', __( 'Missing fields.', 'inquiry-warden' ) );
		}
		$fields = array();
		foreach ( $rec['fields'] as $key => $value ) {
			$key = (string) $key;
			if ( ! preg_match( '/^[A-Za-z0-9_\-.:]{1,100}$/', $key ) || ! ( is_scalar( $value ) || null === $value ) ) {
				return new \WP_Error( 'x', __( 'Invalid field name or value.', 'inquiry-warden' ) );
			}
			$value    = (string) $value;
			$field    = array(
				'key' => $key,
				'label' => $key,
				'type' => 'text',
				'value' => $value,
			);
			$fields[] = $field;
		}
		$external = self::external_form_id( $builder, trim( $form ) );
		$norm     = array(
			'builder'                => $builder,
			'external_form_id'       => $external,
			'external_submission_id' => null,
			'fields'                 => $fields,
			'submitted_at'           => gmdate( 'Y-m-d H:i:s', $ts ),
			'source_url'             => isset( $rec['source_url'] ) && '' !== (string) $rec['source_url'] ? esc_url_raw( (string) $rec['source_url'] ) : null,
			'meta'                   => array(),
			'attachments'            => array(),
			'is_synthetic'           => 'yes' === ( $rec['test'] ?? '' ),
			'processing_status'      => 'imported',
			'_form_name'             => trim( $form ),
		);
		$valid = SubmissionValidator::validate( $norm );
		return is_wp_error( $valid ) ? new \WP_Error( 'x', $valid->get_error_message() ) : $norm;
	}

	/** Reuse an existing form with the same builder and name; otherwise a stable id derived from the name. */
	private static function external_form_id( string $builder, string $name ): string {
		$id = Db::var( "SELECT external_id FROM {forms} WHERE builder = %s AND name = %s AND status <> 'deleted' ORDER BY id ASC LIMIT 1", array( $builder, $name ) );
		return $id ? (string) $id : 'import-' . substr( md5( $name ), 0, 10 );
	}

	/** Duplicate = same event hash, or same form + same timestamp + same email. */
	private static function exists( array $norm, string $hash ): bool {
		if ( Db::var( 'SELECT id FROM {submissions} WHERE event_hash = %s', array( $hash ) ) ) {
			return true;
		}
		$email = '';
		foreach ( $norm['fields'] as $f ) {
			if ( is_email( $f['value'] ) ) {
				$email = strtolower( $f['value'] );
				break;
			}
		}
		if ( '' === $email ) {
			return false;
		}
		$form = Db::var( 'SELECT id FROM {forms} WHERE builder = %s AND external_id = %s', array( $norm['builder'], $norm['external_form_id'] ) );
		if ( ! $form ) {
			return false;
		}
		return (bool) Db::var( 'SELECT s.id FROM {submissions} s INNER JOIN {submission_search} x ON x.submission_id = s.id WHERE s.form_id = %d AND s.submitted_at = %s AND x.email = %s LIMIT 1', array( (int) $form, $norm['submitted_at'], $email ) );
	}
}
