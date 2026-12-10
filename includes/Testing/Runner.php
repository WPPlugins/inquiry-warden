<?php
namespace InquiryWarden\Testing;

use InquiryWarden\Adapters\Registry;
use InquiryWarden\Database\Db;
use InquiryWarden\Discovery\Discovery;
use InquiryWarden\Events\EventBus;
use InquiryWarden\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Runs a form test and stores the run and its checks (Feature 18).
 * Engine "basic" = HTML-only inspection (see BasicChecker).
 */
final class Runner {

	/**
	 * @return array<string,mixed>|\WP_Error the stored run (see present()).
	 */
	public static function run_basic( int $form_id, string $run_type = 'manual', ?int $user_id = null, ?int $parent_run_id = null, ?array $trigger = null ) {
		$form  = Db::row( 'SELECT * FROM {forms} WHERE id = %d', array( $form_id ) );
		if ( ! $form ) {
			return new \WP_Error( 'inqw_not_found', __( 'Form not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		if ( 'active' !== $form->status ) {
			return new \WP_Error( 'inqw_not_testable', __( 'Only active forms can be tested.', 'inquiry-warden' ), array( 'status' => 422 ) );
		}
		$adapter = Registry::get( (string) $form->builder );
		if ( ! $adapter || ! $adapter->is_available() || ! method_exists( $adapter, 'frontend_markers' ) ) {
			return new \WP_Error( 'inqw_not_testable', __( 'This form builder is not active or cannot be tested yet.', 'inquiry-warden' ), array( 'status' => 422 ) );
		}
		$locations = Discovery::stored_locations( $form_id );
		if ( ! $locations ) {
			return new \WP_Error( 'inqw_not_testable', __( 'No page with this form was found, so there is nothing to test. Add the form to a page and rescan.', 'inquiry-warden' ), array( 'status' => 422 ) );
		}

		$start = microtime( true );
		$prev  = (string) Db::var( "SELECT status FROM {test_runs} WHERE form_id = %d AND status IN ('passed','warning','failed') ORDER BY id DESC LIMIT 1", array( $form_id ) );
		Db::insert( 'test_runs', array(
			'form_id'       => $form_id,
			'run_type'      => $run_type,
			'engine'        => 'basic',
			'status'        => 'running',
			'triggered_by'  => $user_id,
			'parent_run_id' => $parent_run_id,
			'trigger_json'  => $trigger ? wp_json_encode( $trigger ) : null,
			'started_at'    => gmdate( 'Y-m-d H:i:s' ),
		) );
		$run_id = (int) Db::insert_id();

		try {
			$markers = (array) $adapter->frontend_markers( (string) $form->external_id );
			$fields  = (array) json_decode( (string) $form->fields_json, true );
			$all     = array();
			foreach ( $locations as $loc ) {
				foreach ( BasicChecker::check_location( (string) $loc['url'], $markers, $fields ) as $c ) {
					$all[] = $c;
				}
			}
			foreach ( $all as $c ) {
				Db::insert( 'test_checks', array(
					'run_id'        => $run_id,
					'check_key'     => $c['key'],
					'location_url'  => mb_substr( (string) $c['location_url'], 0, 2083 ),
					'status'        => $c['status'],
					'title'         => mb_substr( (string) $c['title'], 0, 200 ),
					'message'       => $c['message'],
					'evidence_json' => $c['evidence'] ? wp_json_encode( $c['evidence'] ) : null,
					'duration_ms'   => (int) $c['duration_ms'],
					'created_at'    => gmdate( 'Y-m-d H:i:s' ),
				) );
			}
			$summary = array(
				'pass' => 0,
				'fail' => 0,
				'warn' => 0,
				'skip' => 0,
			);
			foreach ( $all as $c ) {
				++$summary[ $c['status'] ];
			}
			if ( $summary['fail'] > 0 ) {
				$status = 'failed';
			} elseif ( 0 === $summary['pass'] ) {
				$status = 'error'; // Nothing could actually be tested.
			} elseif ( $summary['warn'] > 0 ) {
				$status = 'warning';
			} else {
				$status = 'passed';
			}
			$message = 'error' === $status ? __( 'Nothing could be tested (every check was skipped).', 'inquiry-warden' ) : null;
		} catch ( \Throwable $e ) {
			$status  = 'error';
			$summary = array(
				'pass' => 0,
				'fail' => 0,
				'warn' => 0,
				'skip' => 0,
			);
			$message = __( 'The test stopped because of an unexpected error. See the log.', 'inquiry-warden' );
			Logger::error( 'Form test crashed: ' . $e->getMessage(), array( 'run_id' => $run_id ), 'integration', 'test_runner', $form_id );
		}

		Db::update( 'test_runs', array(
			'status'        => $status,
			'summary_json'  => wp_json_encode( $summary ),
			'error_message' => $message,
			'finished_at'   => gmdate( 'Y-m-d H:i:s' ),
			'duration_ms'   => (int) round( ( microtime( true ) - $start ) * 1000 ),
		), array( 'id' => $run_id ) );
		EventBus::emit( 'form.tested', array(
			'run_id' => $run_id,
			'form_id' => $form_id,
			'status' => $status,
			'engine' => 'basic',
			'run_type' => $run_type,
		) );
		if ( 'post_update' === $run_type && 'failed' === $status && in_array( $prev, array( 'passed', 'warning' ), true ) ) {
			$trigger             = (array) $trigger;
			$trigger['regressed'] = true;
			Db::update( 'test_runs', array( 'trigger_json' => wp_json_encode( $trigger ) ), array( 'id' => $run_id ) );
			EventBus::emit( 'form.regressed_after_update', array(
				'run_id' => $run_id,
				'form_id' => $form_id,
				'trigger' => $trigger,
			) );
		}
		Retest::after_run( $run_id, $form_id, $run_type, $status );
		return self::get( $run_id );
	}

	/** @return array<string,mixed>|null */
	public static function get( int $run_id ): ?array {
		$r = Db::row( 'SELECT * FROM {test_runs} WHERE id = %d', array( $run_id ) );
		if ( ! $r ) {
			return null;
		}
		$checks = array();
		foreach ( (array) Db::results( 'SELECT * FROM {test_checks} WHERE run_id = %d ORDER BY id ASC', array( $run_id ) ) as $c ) {
			$ev = $c->evidence_json ? (array) json_decode( $c->evidence_json, true ) : array();
			if ( isset( $ev['screenshot'] ) ) {
				unset( $ev['screenshot'] ); // Internal storage path is never exposed.
				$ev['screenshot_url'] = Evidence::url( (int) $c->id );
			}
			$checks[] = array(
				'key'          => $c->check_key,
				'location_url' => $c->location_url,
				'status'       => $c->status,
				'title'        => $c->title,
				'message'      => $c->message,
				'evidence'     => (object) $ev,
				'error_category' => \InquiryWarden\Diagnostics\Categorizer::for_check( (string) $c->check_key, (string) $c->status, (string) $c->message, $ev ),
				'duration_ms'  => null === $c->duration_ms ? null : (int) $c->duration_ms,
			);
		}
		return self::present( $r, $checks );
	}

	/**
	 * @param object                         $r
	 * @param array<int,array<string,mixed>> $checks
	 * @return array<string,mixed>
	 */
	public static function present( $r, array $checks = array() ): array {
		$trg = $r->trigger_json ? (array) json_decode( $r->trigger_json, true ) : array();
		$regressed    = ! empty( $trg['regressed'] );
		$confirmation = isset( $trg['confirmation'] ) ? (string) $trg['confirmation'] : null;
		unset( $trg['regressed'], $trg['confirmation'] );
		$iso = static fn( $v ) => $v ? gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $v . ' UTC' ) ) : null;
		return array(
			'id'            => (int) $r->id,
			'form_id'       => (int) $r->form_id,
			'run_type'      => (string) $r->run_type,
			'engine'        => (string) $r->engine,
			'status'        => (string) $r->status,
			'summary'       => (object) ( $r->summary_json ? json_decode( $r->summary_json, true ) : array() ),
			'error_message' => $r->error_message,
			'trigger'       => $trg ? $trg : null,
			'regressed'     => $regressed,
			'confirmation'  => $confirmation,
			'retest_of'     => null === $r->parent_run_id ? null : (int) $r->parent_run_id,
			'started_at'    => $iso( $r->started_at ),
			'finished_at'   => $iso( $r->finished_at ),
			'duration_ms'   => null === $r->duration_ms ? null : (int) $r->duration_ms,
			'checks'        => $checks,
		);
	}
}
