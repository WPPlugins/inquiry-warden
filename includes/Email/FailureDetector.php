<?php
namespace InquiryWarden\Email;

use InquiryWarden\Adapters\Registry;
use InquiryWarden\Database\Db;
use InquiryWarden\Events\EventBus;
use InquiryWarden\Logging\Logger;
use InquiryWarden\Queue\Queue;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 35: finds forms whose notification emails fail or silently never get sent.
 */
final class FailureDetector implements \InquiryWarden\Core\Bootable {

	public const OPTION    = 'inqw_mail_status';
	public const JOB       = 'mail_scan';
	public const GRACE     = 300;
	public const BEFORE    = 120;
	public const WINDOW    = 7 * DAY_IN_SECONDS;

	public static function init(): void {
		Queue::register_handler( self::JOB, array( self::class, 'scan_all' ) );
		add_action( 'init', array( self::class, 'maybe_schedule' ), 42 );
	}

	/** One scan per hour (idempotent key). */
	public static function maybe_schedule(): void {
		Queue::enqueue( self::JOB, array(), 'mailscan_' . gmdate( 'YmdH' ), 0, 2 );
	}

	/** @return array<string,mixed> */
	public static function analyse( int $form_id ): array {
		$out = array( 'status' => 'unknown', 'mail_active' => null, 'failed_24h' => 0, 'missing_7d' => 0, 'samples' => array(), 'checked_at' => gmdate( 'Y-m-d\TH:i:s\Z' ) );
		try {
			$form = Db::row( 'SELECT builder, external_id FROM {forms} WHERE id = %d', array( $form_id ) );
			if ( ! $form ) {
				return $out;
			}
			$out['mail_active'] = self::mail_active( (string) $form->builder, (string) $form->external_id );
			if ( false === $out['mail_active'] ) {
				$out['status'] = 'mail_off';
				return $out;
			}
			$out['failed_24h'] = (int) Db::var( "SELECT COUNT(*) FROM {mail_events} WHERE form_id = %d AND status = 'failed' AND created_at >= %s", array( $form_id, gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
			$last   = (string) Db::var( 'SELECT status FROM {mail_events} WHERE form_id = %d ORDER BY id DESC LIMIT 1', array( $form_id ) );
			$missing = Handoff::BUILDER !== (string) $form->builder ? array() : (array) Db::col( 'SELECT s.id FROM {submissions} s WHERE s.form_id = %d AND s.is_synthetic = 0 AND s.submitted_at <= %s AND s.submitted_at >= %s
					AND NOT EXISTS ( SELECT 1 FROM {mail_events} e WHERE e.form_id = s.form_id AND e.created_at >= DATE_SUB(s.submitted_at, INTERVAL %d SECOND) AND e.created_at <= DATE_ADD(s.submitted_at, INTERVAL %d SECOND) )
					ORDER BY s.id DESC LIMIT 200', array(
					$form_id, gmdate( 'Y-m-d H:i:s', time() - self::GRACE ), gmdate( 'Y-m-d H:i:s', time() - self::WINDOW ), self::BEFORE, self::GRACE ) );
			$out['missing_7d'] = count( $missing );
			$out['samples']    = array_map( 'intval', array_slice( $missing, 0, 5 ) );
			$has_data          = '' !== $last || $out['missing_7d'] > 0;
			if ( 'failed' === $last ) {
				$out['status'] = 'failing';
			} elseif ( $out['missing_7d'] > 0 ) {
				$out['status'] = 'missing';
			} elseif ( $has_data ) {
				$out['status'] = 'ok';
			}
		} catch ( \Throwable $e ) {
			Logger::error( 'Mail failure analysis failed: ' . $e->getMessage(), array(), 'integration', 'mail_detector', $form_id );
			$out['status'] = 'unknown';
		}
		return $out;
	}

	/**
	 * The status analyse() would report, for many forms at once: the number of queries does not grow with the forms.
	 *
	 * @param array<int,object> $forms Rows with id, builder and external_id.
	 * @return array<int,string> Form id => status.
	 */
	public static function statuses( array $forms ): array {
		$ids = array_map( static fn( $f ) => (int) $f->id, array_values( $forms ) );
		if ( ! $ids ) {
			return array();
		}
		$last = array();
		foreach ( Db::results( 'SELECT form_id, status FROM {mail_events} WHERE id IN ( SELECT MAX(id) FROM {mail_events} WHERE form_id IN ([d]) GROUP BY form_id )', array( $ids ) ) as $r ) {
			$last[ (int) $r->form_id ] = (string) $r->status;
		}
		$missing = self::missing_counts( $ids, time() - self::WINDOW );
		$out     = array();
		foreach ( $forms as $form ) {
			$id = (int) $form->id;
			try {
				if ( false === self::mail_active( (string) $form->builder, (string) $form->external_id ) ) {
					$out[ $id ] = 'mail_off';
				} elseif ( 'failed' === ( $last[ $id ] ?? '' ) ) {
					$out[ $id ] = 'failing';
				} elseif ( ! empty( $missing[ $id ] ) ) {
					$out[ $id ] = 'missing';
				} else {
					$out[ $id ] = isset( $last[ $id ] ) ? 'ok' : 'unknown';
				}
			} catch ( \Throwable $e ) {
				Logger::error( 'Mail failure analysis failed: ' . $e->getMessage(), array(), 'integration', 'mail_detector', $id );
				$out[ $id ] = 'unknown';
			}
		}
		return $out;
	}

	/**
	 * Submissions since a time (older than the grace period) without a handoff event, counted per form.
	 *
	 * @param array<int,int> $form_ids Form ids.
	 * @param int            $since    Unix time.
	 * @return array<int,int> Form id => count; forms with none are left out.
	 */
	public static function missing_counts( array $form_ids, int $since ): array {
		if ( ! $form_ids ) {
			return array();
		}
		$rows = Db::results(
			'SELECT s.form_id, COUNT(*) AS n FROM {submissions} s WHERE s.form_id IN ([d]) AND EXISTS ( SELECT 1 FROM {forms} f WHERE f.id = s.form_id AND f.builder = %s ) AND s.is_synthetic = 0 AND s.submitted_at <= %s AND s.submitted_at >= %s
					AND NOT EXISTS ( SELECT 1 FROM {mail_events} e WHERE e.form_id = s.form_id AND e.created_at >= DATE_SUB(s.submitted_at, INTERVAL %d SECOND) AND e.created_at <= DATE_ADD(s.submitted_at, INTERVAL %d SECOND) )
					GROUP BY s.form_id',
			array( $form_ids, Handoff::BUILDER, gmdate( 'Y-m-d H:i:s', time() - self::GRACE ), gmdate( 'Y-m-d H:i:s', $since ), self::BEFORE, self::GRACE )
		);
		$out  = array();
		foreach ( $rows as $r ) {
			$out[ (int) $r->form_id ] = (int) $r->n;
		}
		return $out;
	}

	/** Whether the form's notification email is switched on; null when its builder cannot say. */
	private static function mail_active( string $builder, string $external_id ): ?bool {
		$adapter = Registry::get( $builder );
		if ( $adapter && $adapter->is_available() && method_exists( $adapter, 'mail_config' ) ) {
			$cfg = $adapter->mail_config( $external_id );
			if ( is_array( $cfg ) ) {
				return (bool) $cfg['active'];
			}
		}
		return null;
	}

	/** Hourly job: analyse every active form; emit one event per status transition. */
	public static function scan_all( array $payload = array() ): int {
		$prev = (array) get_option( self::OPTION, array() );
		$next = array();
		$n    = 0;
		foreach ( (array) Db::col( "SELECT id FROM {forms} WHERE status = 'active' ORDER BY id ASC LIMIT 500" ) as $id ) {
			$id  = (int) $id;
			$res = self::analyse( $id );
			$cur = $res['status'];
			$was = $prev[ $id ] ?? 'unknown';
			$next[ $id ] = $cur;
			$bad = array( 'failing', 'missing' );
			if ( in_array( $cur, $bad, true ) && $cur !== $was ) {
				EventBus::emit( 'form.email_problem', array( 'form_id' => $id, 'status' => $cur, 'failed_24h' => $res['failed_24h'], 'missing_7d' => $res['missing_7d'] ) );
				++$n;
			} elseif ( 'ok' === $cur && in_array( $was, $bad, true ) ) {
				EventBus::emit( 'form.email_recovered', array( 'form_id' => $id ) );
			}
		}
		update_option( self::OPTION, $next, false );
		return $n;
	}
}
