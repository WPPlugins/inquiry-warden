<?php
namespace InquiryWarden\Submissions;

use InquiryWarden\Logging\Logger;
use InquiryWarden\Permissions\Caps;
use InquiryWarden\Privacy\FieldClassifier;
use InquiryWarden\Privacy\Privacy;
use InquiryWarden\Support\Request;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 12: streaming CSV/JSON export of submissions.
 *
 * - Needs `inqw_export_data` and a valid nonce.
 * - Values are masked unless the user also has `inqw_view_private_fields`.
 * - CSV cells that could be interpreted as formulas are neutralised.
 * - Rows are read in keyset-paginated chunks so memory stays flat.
 */
final class Export implements \InquiryWarden\Core\Bootable {

	public const ACTION   = 'inqw_export';
	public const MAX_ROWS = 100000;

	/** Request parameters read by args_from_request(). */
	public const REQUEST_KEYS = array( 'format', 'tab', 'form_id', 'builder', 'status', 'date_from', 'date_to', 'search', 'field_key', 'field_value', 'ids' );
	private const CHUNK   = 500;

	public static function init(): void {
		$handler = new self();
		add_action( 'admin_post_' . self::ACTION, array( $handler, 'handle' ) );
	}

	public static function url( array $args = array() ): string {
		return add_query_arg(
			array_merge( $args, array(
				'action' => self::ACTION,
				'_wpnonce' => wp_create_nonce( self::ACTION ),
			) ),
			admin_url( 'admin-post.php' )
		);
	}

	public function handle(): void {
		if ( ! Caps::can( Caps::EXPORT ) ) {
			wp_die( esc_html__( 'You are not allowed to export submissions.', 'inquiry-warden' ), 403 );
		}
		check_admin_referer( self::ACTION );

		$args = self::args_from_request( Request::query()->only( self::REQUEST_KEYS ) );
		if ( is_wp_error( $args ) ) {
			wp_die( esc_html( $args->get_error_message() ), 400 );
		}
		$format = $args['format'];
		$stamp  = gmdate( 'Ymd-His' );
		$name   = "inquiry-warden-submissions-{$stamp}.{$format}";

		nocache_headers();
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Type: ' . ( 'csv' === $format ? 'text/csv' : 'application/json' ) . '; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );

		$count = self::write( $args, static function ( string $chunk ): void {
			echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV/JSON file body, not HTML.
			flush();
		} );
		if ( is_wp_error( $count ) ) {
			return; // Headers already sent only if rows were written; error is logged by write().
		}
		exit;
	}

	/**
	 * Validate and normalise request arguments.
	 *
	 * @param array<string,mixed> $src
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function args_from_request( array $src ) {
		$g   = static fn( string $k ): string => isset( $src[ $k ] ) ? sanitize_text_field( (string) $src[ $k ] ) : '';
		$out = array(
			'format'      => $g( 'format' ) ?: 'csv',
			'tab'         => $g( 'tab' ) ?: 'all',
			'form_id'     => (int) $g( 'form_id' ),
			'builder'     => $g( 'builder' ),
			'status'      => $g( 'status' ),
			'date_from'   => $g( 'date_from' ),
			'date_to'     => $g( 'date_to' ),
			'search'      => $g( 'search' ),
			'field_key'   => $g( 'field_key' ),
			'field_value' => $g( 'field_value' ),
			'ids'         => array_filter( array_map( 'intval', explode( ',', $g( 'ids' ) ) ) ),
		);
		$bad = ! in_array( $out['format'], array( 'csv', 'json' ), true )
			|| ! in_array( $out['tab'], array( 'inbox', 'starred', 'archived', 'all' ), true )
			|| ! preg_match( '/^[a-z0-9_]{0,40}$/', $out['builder'] )
			|| ! in_array( $out['status'], array( '', 'unread', 'read' ), true )
			|| ! preg_match( '/^(\d{4}-\d{2}-\d{2})?$/', $out['date_from'] )
			|| ! preg_match( '/^(\d{4}-\d{2}-\d{2})?$/', $out['date_to'] )
			|| ! preg_match( '/^[A-Za-z0-9_-]{0,64}$/', $out['field_key'] )
			|| count( $out['ids'] ) > 5000;
		return $bad ? new \WP_Error( 'inqw_bad_export_args', __( 'Invalid export options.', 'inquiry-warden' ) ) : $out;
	}

	/**
	 * Stream the export through $emit.
	 *
	 * @param array<string,mixed> $args normalised arguments (see args_from_request).
	 * @return int|\WP_Error number of exported rows.
	 */
	public static function write( array $args, callable $emit ) {
		$private = Caps::can( Caps::VIEW_PRIVATE_FIELDS );

		$total = Query::scope( $args, $private )->count();
		if ( $total > self::MAX_ROWS ) {
			return new \WP_Error( 'inqw_export_too_large', __( 'Too many rows to export at once. Narrow the filters.', 'inquiry-warden' ) );
		}

		$fetch = static function ( int $after_id ) use ( $args, $private ): array {
			return Query::scope( $args, $private )
				->select( 's.id', 's.builder', 's.fields_json', 's.status', 's.is_starred', 's.is_archived', 's.is_synthetic', 's.source_url', 's.submitted_at', 'f.name AS form_name' )
				->where( 's.id > %d', $after_id )
				->order_by( 's.id', 'ASC' )
				->limit( self::CHUNK )
				->results();
		};

		$format = (string) $args['format'];
		$keys   = array();
		if ( 'csv' === $format ) { // First pass: union of field keys (stable column set).
			$last = 0;
			while ( $rows = $fetch( $last ) ) {
				foreach ( $rows as $r ) {
					$last = (int) $r->id;
					foreach ( (array) json_decode( (string) $r->fields_json, true ) as $fld ) {
						$keys[ (string) ( $fld['key'] ?? '' ) ] = true;
					}
				}
			}
			unset( $keys[''] );
			$keys = array_keys( $keys );
			$emit( self::csv_line( array_merge( array( 'id', 'form', 'builder', 'submitted_at_utc', 'status', 'starred', 'archived', 'test', 'source_url' ), $keys ) ) );
		} else {
			$emit( '[' );
		}

		$count = 0;
		$last  = 0;
		while ( $rows = $fetch( $last ) ) {
			foreach ( $rows as $r ) {
				$last   = (int) $r->id;
				$values = array();
				foreach ( (array) json_decode( (string) $r->fields_json, true ) as $fld ) {
					$k = (string) ( $fld['key'] ?? '' );
					if ( '' === $k ) {
						continue;
					}
					$class = (string) ( $fld['class'] ?? FieldClassifier::classify( $k, (string) ( $fld['label'] ?? '' ), (string) ( $fld['type'] ?? '' ) ) );
					$value = ! empty( $fld['not_stored'] ) ? '[not stored]' : $fld['value'] ?? '';
					$value = $private ? $value : Privacy::display_value( $class, $value );
					$values[ $k ] = is_array( $value ) ? implode( '; ', array_map( 'strval', $value ) ) : (string) $value;
				}
				$base = array(
					'id'               => (int) $r->id,
					'form'             => (string) $r->form_name,
					'builder'          => (string) $r->builder,
					'submitted_at_utc' => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $r->submitted_at . ' UTC' ) ),
					'status'           => (string) $r->status,
					'starred'          => $r->is_starred ? 'yes' : 'no',
					'archived'         => $r->is_archived ? 'yes' : 'no',
					'test'             => $r->is_synthetic ? 'yes' : 'no',
					'source_url'       => (string) $r->source_url,
				);
				if ( 'csv' === $format ) {
					$line = array_values( $base );
					foreach ( $keys as $k ) {
						$line[] = $values[ $k ] ?? '';
					}
					$emit( self::csv_line( $line ) );
				} else {
					$emit( ( $count ? ',' : '' ) . wp_json_encode( array_merge( $base, array( 'fields' => (object) $values ) ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
				}
				++$count;
			}
		}
		if ( 'json' === $format ) {
			$emit( ']' );
		}

		Logger::info(
			'Submissions exported',
			array(
				'user_id' => get_current_user_id(),
				'format'  => $format,
				'rows'    => $count,
				'tab'     => $args['tab'],
				'masked'  => ! $private,
			),
			'integration',
			'export'
		);
		return $count;
	}

	/**
	 * One CSV line (RFC 4180 quoting) with spreadsheet-formula protection.
	 *
	 * @param array<int,mixed> $cells
	 */
	public static function csv_line( array $cells ): string {
		$out = array();
		foreach ( $cells as $c ) {
			$c = (string) $c;
			if ( '' !== $c && preg_match( '/^[=+\-@\t\r]/', $c ) ) {
				$c = "'" . $c;
			}
			$out[] = '"' . str_replace( '"', '""', $c ) . '"';
		}
		return implode( ',', $out ) . "\r\n";
	}
}
