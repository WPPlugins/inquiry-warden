<?php
namespace InquiryWarden\Testing;

use InquiryWarden\Database\Db;
use InquiryWarden\Events\EventBus;
use InquiryWarden\Logging\Logger;
use InquiryWarden\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 20: validates and stores a result posted by a (signed) browser worker.
 * Only validated data is stored; nothing the worker sends is ever executed.
 */
final class BrowserResults {

	public const MAX_CHECKS = 200;
	public const MAX_SHOT   = 1572864;

	/**
	 * @param array<string,mixed> $p decoded payload.
	 * @return array<string,mixed>|\WP_Error the stored run.
	 */
	public static function ingest( array $p ) {
		$form_id = (int) ( $p['form_id'] ?? 0 );
		if ( ! $form_id || ! Db::var( 'SELECT id FROM {forms} WHERE id = %d', array( $form_id ) ) ) {
			return new \WP_Error( 'inqw_unknown_form', __( 'Unknown form.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		$type = (string) ( $p['run_type'] ?? 'manual' );
		if ( ! in_array( $type, array( 'manual', 'scheduled' ), true ) ) {
			return new \WP_Error( 'inqw_bad_run_type', __( 'Invalid run type.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		$raw = $p['checks'] ?? null;
		if ( ! is_array( $raw ) || ! $raw || count( $raw ) > self::MAX_CHECKS ) {
			return new \WP_Error( 'inqw_bad_checks', __( 'A result needs between 1 and 200 checks.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}

		$checks = array();
		foreach ( $raw as $c ) {
			if ( ! is_array( $c ) || ! preg_match( '/^[a-z_]{1,40}$/', (string) ( $c['key'] ?? '' ) ) || ! in_array( $c['status'] ?? '', array( 'pass', 'fail', 'warn', 'skip' ), true ) ) {
				return new \WP_Error( 'inqw_bad_check', __( 'A check has an invalid key or status.', 'inquiry-warden' ), array( 'status' => 400 ) );
			}
			$evidence = self::clean_evidence( $c['evidence'] ?? array() );
			if ( 'browser_antispam' === $c['key'] ) {
				$evidence['types']      = Protection::sanitize_types( $evidence['types'] ?? array() );
				$evidence['not_loaded'] = Protection::sanitize_types( $evidence['not_loaded'] ?? array() );
			}
			if ( 'browser_page_load' === $c['key'] ) {
				$evidence['category'] = self::category( (string) $c['status'], $evidence );
			}
			if ( ! empty( $c['screenshot_b64'] ) ) {
				$path = self::store_png( (string) $c['screenshot_b64'] );
				if ( is_wp_error( $path ) ) {
					return $path;
				}
				$evidence['screenshot'] = $path;
			}
			$checks[] = array(
				'key'          => (string) $c['key'],
				'status'       => (string) $c['status'],
				'title'        => mb_substr( sanitize_text_field( (string) ( $c['title'] ?? '' ) ), 0, 200 ),
				'message'      => mb_substr( sanitize_text_field( (string) ( $c['message'] ?? '' ) ), 0, 500 ),
				'location_url' => isset( $c['location_url'] ) ? mb_substr( esc_url_raw( (string) $c['location_url'] ), 0, 2083 ) : null,
				'evidence'     => $evidence,
				'duration_ms'  => max( 0, min( 600000, (int) ( $c['duration_ms'] ?? 0 ) ) ),
			);
		}
		$duration = max( 0, min( 3600000, (int) ( $p['duration_ms'] ?? 0 ) ) );
		return self::store( $form_id, $type, $checks, $duration );
	}

	/**
	 * @param array<int,array<string,mixed>> $checks cleaned checks.
	 * @return array<string,mixed>
	 */
	private static function store( int $form_id, string $type, array $checks, int $duration ): array {
		$now  = gmdate( 'Y-m-d H:i:s' );
		Db::insert( 'test_runs', array(
			'form_id' => $form_id,
			'run_type' => $type,
			'engine' => 'browser',
			'status' => 'running',
			'started_at' => gmdate( 'Y-m-d H:i:s', time() - (int) ceil( $duration / 1000 ) ),
		) );
		$run_id  = (int) Db::insert_id();
		$summary = array(
			'pass' => 0,
			'fail' => 0,
			'warn' => 0,
			'skip' => 0,
		);
		foreach ( $checks as $c ) {
			++$summary[ $c['status'] ];
			Db::insert( 'test_checks', array(
				'run_id'        => $run_id,
				'check_key'     => $c['key'],
				'location_url'  => $c['location_url'],
				'status'        => $c['status'],
				'title'         => $c['title'],
				'message'       => $c['message'],
				'evidence_json' => $c['evidence'] ? wp_json_encode( $c['evidence'] ) : null,
				'duration_ms'   => $c['duration_ms'],
				'created_at'    => $now,
			) );
		}
		$status = $summary['fail'] > 0 ? 'failed' : ( 0 === $summary['pass'] ? 'error' : ( $summary['warn'] > 0 ? 'warning' : 'passed' ) );
		Db::update( 'test_runs', array(
			'status' => $status,
			'summary_json' => wp_json_encode( $summary ),
			'finished_at' => $now,
			'duration_ms' => $duration,
		), array( 'id' => $run_id ) );
		EventBus::emit( 'form.tested', array(
			'run_id' => $run_id,
			'form_id' => $form_id,
			'status' => $status,
			'engine' => 'browser',
			'run_type' => $type,
		) );
		Logger::info( 'Browser test result stored', array(
			'run_id' => $run_id,
			'status' => $status,
		), 'cloud', 'browser_results', $form_id );
		return (array) Runner::get( $run_id );
	}

	/**
	 * Keep only small, plain evidence values (no nested objects beyond one level).
	 *
	 * @param mixed $ev
	 * @return array<string,mixed>
	 */
	private static function clean_evidence( $ev ): array {
		$out = array();
		if ( ! is_array( $ev ) ) {
			return $out;
		}
		foreach ( array_slice( $ev, 0, 20, true ) as $k => $v ) {
			$k = preg_replace( '/[^a-z0-9_]/i', '', (string) $k );
			if ( '' === $k || 'screenshot' === $k ) {
				continue;
			}
			if ( is_scalar( $v ) || null === $v ) {
				$out[ $k ] = is_string( $v ) ? mb_substr( sanitize_text_field( $v ), 0, 300 ) : $v;
			} elseif ( is_array( $v ) ) {
				$out[ $k ] = array_map( static fn( $i ) => is_scalar( $i ) ? mb_substr( sanitize_text_field( (string) $i ), 0, 200 ) : '', array_slice( array_values( $v ), 0, 10 ) );
			}
		}
		return $out;
	}

	/** @param array<string,mixed> $ev */
	private static function category( string $status, array $ev ): string {
		if ( 'skip' === $status ) {
			return 'skipped';
		}
		if ( isset( $ev['http_status'] ) && (int) $ev['http_status'] > 0 ) {
			return Availability::classify_status( (int) $ev['http_status'] );
		}
		$e = strtolower( (string) ( $ev['error'] ?? '' ) );
		if ( false !== strpos( $e, 'timeout' ) ) {
			return 'timeout';
		}
		if ( false !== strpos( $e, 'name_not_resolved' ) ) {
			return 'dns';
		}
		if ( false !== strpos( $e, 'cert' ) || false !== strpos( $e, 'ssl' ) ) {
			return 'tls';
		}
		return $e ? 'network' : 'unknown';
	}

	/** @return string|\WP_Error relative storage path. */
	private static function store_png( string $b64 ) {
		$bin = base64_decode( $b64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decoding an uploaded PNG, not obfuscated code.
		if ( false === $bin || strlen( $bin ) > self::MAX_SHOT || 0 !== strncmp( $bin, "\x89PNG\r\n\x1a\n", 8 ) ) {
			return new \WP_Error( 'inqw_bad_screenshot', __( 'Invalid screenshot (a PNG up to 1.5 MB is required).', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		$bucket = bin2hex( random_bytes( 1 ) );
		$dir    = Storage::dir( 'shots/' . $bucket );
		$name   = bin2hex( random_bytes( 16 ) );
		file_put_contents( $dir . $name, $bin ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return 'shots/' . $bucket . '/' . $name;
	}
}
