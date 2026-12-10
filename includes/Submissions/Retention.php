<?php
namespace InquiryWarden\Submissions;

use InquiryWarden\Database\Db;
use InquiryWarden\Logging\Logger;
use InquiryWarden\Privacy\Eraser;
use InquiryWarden\Privacy\Settings;
use InquiryWarden\Queue\Queue;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 14: age-based cleanup of stored submissions.
 *
 * Rule: delete submissions whose submitted_at is older than N days
 * (N = privacy setting retention_days, 0 disables). Starred submissions are
 * kept unless the setting says otherwise. Deletion goes through
 * Privacy\Eraser so dependent rows and stored files are removed too.
 */
final class Retention implements \InquiryWarden\Core\Bootable {

	public const JOB       = 'retention_cleanup';
	public const BATCH     = 500;
	public const MAX_RUN   = 5000;

	public static function init(): void {
		Queue::register_handler( self::JOB, array( self::class, 'run' ) );
		add_action( 'init', array( self::class, 'maybe_schedule' ), 40 );
	}

	/** Queue one cleanup per day (idempotent key), only when retention is enabled. */
	public static function maybe_schedule(): void {
		if ( (int) Settings::get()['retention_days'] > 0 ) {
			Queue::enqueue( self::JOB, array(), 'retention_' . gmdate( 'Ymd' ), 0, 3 );
		}
	}

	/** @return string UTC cutoff datetime for the given number of days. */
	public static function cutoff( int $days ): string {
		return gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
	}

	/**
	 * What would be deleted right now.
	 *
	 * @return array<string,mixed>
	 */
	public static function preview( ?int $days = null, ?bool $keep_starred = null ): array {
		$settings     = Settings::get();
		$days         = null === $days ? (int) $settings['retention_days'] : max( 0, min( 36500, $days ) );
		$keep_starred = null === $keep_starred ? (bool) $settings['retention_keep_starred'] : $keep_starred;
		$out          = array(
			'enabled'      => $days > 0,
			'days'         => $days,
			'keep_starred' => $keep_starred,
			'cutoff'       => $days > 0 ? gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( self::cutoff( $days ) . ' UTC' ) ) : null,
			'count'        => 0,
			'oldest'       => null,
			'newest'       => null,
			'kept_starred' => 0,
		);
		if ( $days < 1 ) {
			return $out;
		}
		$cutoff = self::cutoff( $days );
		$query  = Db::from( 'submissions' )->select( 'COUNT(*) AS c', 'MIN(submitted_at) AS oldest', 'MAX(submitted_at) AS newest' )->where( 'submitted_at < %s', $cutoff );
		if ( $keep_starred ) {
			$query->where( 'is_starred = 0' );
		}
		$row    = $query->row();
		$out['count']  = (int) $row->c;
		$out['oldest'] = $row->oldest ? gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $row->oldest . ' UTC' ) ) : null;
		$out['newest'] = $row->newest ? gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $row->newest . ' UTC' ) ) : null;
		if ( $keep_starred ) {
			$out['kept_starred'] = (int) Db::var( 'SELECT COUNT(*) FROM {submissions} WHERE submitted_at < %s AND is_starred = 1', array( $cutoff ) );
		}
		return $out;
	}

	/**
	 * Delete eligible submissions (at most MAX_RUN per call; the rest is queued).
	 *
	 * @return int number deleted.
	 */
	public static function run(): int {
		$settings = Settings::get();
		$days     = (int) $settings['retention_days'];
		if ( $days < 1 ) {
			return 0;
		}
		$cutoff  = self::cutoff( $days );
		$deleted = 0;
		while ( $deleted < self::MAX_RUN ) {
			$query = Db::from( 'submissions' )->select( 'id' )->where( 'submitted_at < %s', $cutoff );
			if ( $settings['retention_keep_starred'] ) {
				$query->where( 'is_starred = 0' );
			}
			$ids = $query->order_by( 'id', 'ASC' )->limit( self::BATCH )->col();
			if ( ! $ids ) {
				break;
			}
			foreach ( $ids as $id ) {
				if ( Eraser::delete_submission( (int) $id ) ) {
					++$deleted;
				}
			}
		}
		if ( $deleted ) {
			Logger::info( 'Retention cleanup deleted submissions', array(
				'deleted' => $deleted,
				'days' => $days,
				'keep_starred' => (bool) $settings['retention_keep_starred'],
			), 'integration', 'retention' );
		}
		if ( $deleted >= self::MAX_RUN ) {
			Queue::enqueue( self::JOB, array(), 'retention_more_' . time(), 30, 3 );
		}
		return $deleted;
	}
}
