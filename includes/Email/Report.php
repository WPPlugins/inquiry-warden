<?php
namespace InquiryWarden\Email;

use InquiryWarden\Database\Db;
use InquiryWarden\Permissions\Caps;
use InquiryWarden\Submissions\Export;
use InquiryWarden\Support\Request;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 40: email delivery report over 7/30/90 days, with an authenticated CSV download.
 */
final class Report implements \InquiryWarden\Core\Bootable {

	public const ACTION  = 'inqw_email_report';
	public const PERIODS = array( 7, 30, 90 );
	public const MAX_ROWS = 200;

	public static function init(): void {
		$handler = new self();
		add_action( 'admin_post_' . self::ACTION, array( $handler, 'download' ) );
	}

	public static function csv_url( int $days ): string {
		return add_query_arg( array( 'action' => self::ACTION, 'days' => $days, '_wpnonce' => wp_create_nonce( self::ACTION ) ), admin_url( 'admin-post.php' ) );
	}

	/** @return array<string,mixed> */
	public static function build( int $days ): array {
		$now   = time();
		$from  = gmdate( 'Y-m-d H:i:s', $now - $days * DAY_IN_SECONDS );

		$sub_counts = array();
		foreach ( (array) Db::results( 'SELECT form_id, COUNT(*) AS n FROM {submissions} WHERE submitted_at >= %s AND is_synthetic = 0 GROUP BY form_id', array( $from ) ) as $r ) {
			$sub_counts[ (int) $r->form_id ] = (int) $r->n;
		}
		$ev_counts = array();
		foreach ( (array) Db::results( 'SELECT form_id, status, COUNT(*) AS n FROM {mail_events} WHERE created_at >= %s GROUP BY form_id, status', array( $from ) ) as $r ) {
			$ev_counts[ (int) $r->form_id ][ (string) $r->status ] = (int) $r->n;
		}
		$ids  = array_unique( array_merge( array_keys( $sub_counts ), array_keys( $ev_counts ) ) );
		$rows = Db::results( "SELECT id, name, builder, external_id FROM {forms} WHERE status = 'active' ORDER BY name ASC, id ASC LIMIT %d", array( (int) self::MAX_ROWS ) );
		// Forms that were removed during the period still count under their stored name. Both lists are capped.
		$others = array_values( array_diff( $ids, array_map( static fn( $r ) => (int) $r->id, $rows ) ) );
		if ( $others ) {
			$rows = array_merge( $rows, Db::results( "SELECT id, name, builder, external_id FROM {forms} WHERE id IN ([d]) AND name <> '' ORDER BY name ASC, id ASC LIMIT %d", array( $others, (int) self::MAX_ROWS ) ) );
		}
		$statuses = FailureDetector::statuses( $rows );
		$missing  = FailureDetector::missing_counts( array_map( static fn( $r ) => (int) $r->id, $rows ), $now - $days * DAY_IN_SECONDS );
		$forms    = array();
		$totals   = array(
			'submissions' => 0,
			'handed_off'  => 0,
			'failed'      => 0,
			'missing'     => 0,
		);
		foreach ( $rows as $r ) {
			$id      = (int) $r->id;
			$status  = $statuses[ $id ] ?? 'unknown';
			$forms[] = array(
				'form_id'     => $id,
				'name'        => (string) $r->name,
				'submissions' => $sub_counts[ $id ] ?? 0,
				'handed_off'  => $ev_counts[ $id ]['handed_off'] ?? 0,
				'failed'      => $ev_counts[ $id ]['failed'] ?? 0,
				'missing'     => 'mail_off' === $status ? 0 : ( $missing[ $id ] ?? 0 ),
				'status'      => $status,
			);
		}
		foreach ( $forms as $row ) {
			foreach ( array( 'submissions', 'handed_off', 'failed', 'missing' ) as $k ) {
				$totals[ $k ] += $row[ $k ];
			}
		}
		$reasons = array();
		foreach ( (array) Db::results( "SELECT category, COUNT(*) AS n FROM {mail_events} WHERE status = 'failed' AND created_at >= %s GROUP BY category ORDER BY n DESC", array( $from ) ) as $r ) {
			$reasons[] = array( 'category' => (string) $r->category, 'label' => self::label( (string) $r->category ), 'count' => (int) $r->n );
		}
		$t = Db::row( "SELECT COUNT(*) AS n, SUM(status = 'accepted') AS ok, SUM(confirmed_at IS NOT NULL) AS conf FROM {mail_tests} WHERE created_at >= %s", array( $from ) );
		$totals['mail_tests']           = (int) ( $t->n ?? 0 );
		$totals['mail_tests_accepted']  = (int) ( $t->ok ?? 0 );
		$totals['mail_tests_confirmed'] = (int) ( $t->conf ?? 0 );
		return array(
			'days'         => $days,
			'from'         => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $from . ' UTC' ) ),
			'to'           => gmdate( 'Y-m-d\TH:i:s\Z', $now ),
			'totals'       => $totals,
			'forms'        => $forms,
			'reasons'      => $reasons,
			'generated_at' => gmdate( 'Y-m-d\TH:i:s\Z', $now ),
		);
	}

	public static function label( string $category ): string {
		$map = array(
			'no_mail_function' => __( 'Server cannot send mail', 'inquiry-warden' ),
			'smtp_connect'     => __( 'Mail server unreachable', 'inquiry-warden' ),
			'smtp_auth'        => __( 'Mail login refused', 'inquiry-warden' ),
			'invalid_address'  => __( 'Invalid address', 'inquiry-warden' ),
			'unknown'          => __( 'Unidentified reason', 'inquiry-warden' ),
		);
		return $map[ $category ] ?? $category;
	}

	/** @return string CSV text */
	public static function to_csv( array $report ): string {
		$out  = Export::csv_line( array( 'form', 'submissions', 'notification_handed_over', 'notification_failed', 'notification_missing', 'status', 'period_days', 'from_utc', 'to_utc' ) );
		foreach ( $report['forms'] as $r ) {
			$out .= Export::csv_line( array( $r['name'], $r['submissions'], $r['handed_off'], $r['failed'], $r['missing'], $r['status'], $report['days'], $report['from'], $report['to'] ) );
		}
		$t    = $report['totals'];
		$out .= Export::csv_line( array( 'TOTAL', $t['submissions'], $t['handed_off'], $t['failed'], $t['missing'], '', $report['days'], $report['from'], $report['to'] ) );
		return $out;
	}

	public function download(): void {
		if ( ! Caps::can( Caps::VIEW_MONITORING ) ) {
			wp_die( esc_html__( 'You are not allowed to download this report.', 'inquiry-warden' ), 403 );
		}
		check_admin_referer( self::ACTION );
		$days = Request::query()->absint( 'days', 30 );
		if ( ! in_array( $days, self::PERIODS, true ) ) {
			wp_die( esc_html__( 'Invalid period.', 'inquiry-warden' ), 400 );
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="email-delivery-' . $days . 'd-' . gmdate( 'Ymd' ) . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo "\xEF\xBB\xBF" . self::to_csv( self::build( $days ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV text, cells quoted and formula-protected.
		exit;
	}
}
