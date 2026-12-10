<?php
namespace InquiryWarden\Logging;

use InquiryWarden\Database\Db;
use InquiryWarden\Permissions\Caps;
use InquiryWarden\Submissions\Export;
use InquiryWarden\Support\Request;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 49: read side of the plugin log. One filtered query feeds the list, the CSV and the facet counts.
 */
final class Viewer implements \InquiryWarden\Core\Bootable {

	public const EXPORT_LIMIT = 5000;

	public static function init(): void {
		$handler = new self();
		add_action( 'admin_post_inqw_logs_export', array( $handler, 'download' ) );
	}

	/**
	 * Validate raw filter input.
	 *
	 * @param array<string,mixed> $in
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function filters( array $in ) {
		$f = array();
		if ( isset( $in['level'] ) && '' !== $in['level'] ) {
			if ( ! in_array( $in['level'], Logger::LEVELS, true ) ) {
				return new \WP_Error( 'inqw_bad_level', __( 'Unknown level.', 'inquiry-warden' ), array( 'status' => 400 ) );
			}
			$f['level'] = $in['level'];
		}
		foreach ( array( 'category', 'source' ) as $k ) {
			if ( ! empty( $in[ $k ] ) ) {
				$f[ $k ] = substr( sanitize_key( (string) $in[ $k ] ), 0, 60 );
			}
		}
		if ( isset( $in['form_id'] ) && '' !== $in['form_id'] ) {
			if ( (int) $in['form_id'] < 1 ) {
				return new \WP_Error( 'inqw_bad_form', __( 'Invalid form.', 'inquiry-warden' ), array( 'status' => 400 ) );
			}
			$f['form_id'] = (int) $in['form_id'];
		}
		foreach ( array( 'from', 'to' ) as $k ) {
			if ( isset( $in[ $k ] ) && '' !== $in[ $k ] ) {
				$d = \DateTime::createFromFormat( '!Y-m-d', (string) $in[ $k ] );
				if ( ! $d || $d->format( 'Y-m-d' ) !== $in[ $k ] ) {
					return new \WP_Error( 'inqw_bad_date', __( 'Use dates like 2026-01-31.', 'inquiry-warden' ), array( 'status' => 400 ) );
				}
				$f[ $k ] = (string) $in[ $k ];
			}
		}
		if ( isset( $f['from'], $f['to'] ) && $f['from'] > $f['to'] ) {
			return new \WP_Error( 'inqw_bad_range', __( 'The start date is after the end date.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		if ( ! empty( $in['search'] ) ) {
			$s = sanitize_text_field( (string) $in['search'] );
			if ( mb_strlen( $s ) > 200 ) {
				return new \WP_Error( 'inqw_bad_search', __( 'The search text is too long.', 'inquiry-warden' ), array( 'status' => 400 ) );
			}
			$f['search'] = $s;
		}
		return $f;
	}

	/**
	 * The log table narrowed by the validated filters.
	 *
	 * @param array<string,mixed> $f validated filters
	 */
	private static function scope( array $f ): \InquiryWarden\Database\QueryBuilder {
		$query = Db::from( 'logs', 'l' );
		foreach ( array( 'level', 'category', 'source' ) as $k ) {
			if ( isset( $f[ $k ] ) ) {
				$query->where_eq( 'l.' . $k, (string) $f[ $k ] );
			}
		}
		if ( isset( $f['form_id'] ) ) {
			$query->where_eq( 'l.form_id', (int) $f['form_id'] );
		}
		if ( isset( $f['from'] ) ) {
			$query->where( 'l.created_at >= %s', $f['from'] . ' 00:00:00' );
		}
		if ( isset( $f['to'] ) ) {
			$query->where( 'l.created_at <= %s', $f['to'] . ' 23:59:59' );
		}
		if ( isset( $f['search'] ) ) {
			$query->where_like( 'l.message', (string) $f['search'] );
		}
		return $query;
	}

	/**
	 * @param array<string,mixed> $f
	 * @return array{items:array<int,array<string,mixed>>,total:int}
	 */
	public static function query( array $f, int $page, int $per_page ): array {
		$per_page = min( 100, max( 1, $per_page ) );
		$page     = max( 1, $page );
		$total    = self::scope( $f )->count();
		$rows     = self::scope( $f )
			->select( 'l.id', 'l.level', 'l.category', 'l.source', 'l.message', 'l.context_json', 'l.form_id', 'l.created_at', 'f.name AS form_name' )
			->join( 'LEFT', 'forms', 'f', 'f.id = l.form_id' )
			->order_by( 'l.id', 'DESC' )
			->limit( $per_page )
			->offset( ( $page - 1 ) * $per_page )
			->results();
		return array(
			'items' => array_map( array( self::class, 'present' ), $rows ),
			'total' => $total,
		);
	}

	/** @return array<string,mixed> */
	public static function present( object $r ): array {
		$ctx = null;
		if ( ! empty( $r->context_json ) ) {
			$d   = json_decode( (string) $r->context_json, true );
			$ctx = is_array( $d ) ? Logger::redact( $d ) : null; // Redacted again on the way out.
		}
		return array(
			'id'         => (int) $r->id,
			'level'      => $r->level,
			'category'   => $r->category,
			'category_label' => \InquiryWarden\Diagnostics\Categorizer::label( (string) $r->category ),
			'source'     => $r->source,
			'message'    => $r->message,
			'context'    => $ctx,
			'form_id'    => null === $r->form_id ? null : (int) $r->form_id,
			'form_name'  => isset( $r->form_name ) ? (string) $r->form_name : '',
			'created_at' => $r->created_at,
		);
	}

	/** @return array{levels:array<string,int>,categories:array<int,string>,sources:array<int,string>} */
	public static function facets(): array {
		$levels = array_fill_keys( Logger::LEVELS, 0 );
		foreach ( (array) Db::results( 'SELECT level, COUNT(*) AS n FROM {logs} GROUP BY level' ) as $r ) {
			$levels[ $r->level ] = (int) $r->n;
		}
		return array(
			'levels'     => $levels,
			'categories' => array_map( 'strval', (array) Db::col( 'SELECT DISTINCT category FROM {logs} ORDER BY category LIMIT 100' ) ),
			'sources'    => array_map( 'strval', (array) Db::col( "SELECT DISTINCT source FROM {logs} WHERE source <> '' ORDER BY source LIMIT 100" ) ),
		);
	}

	/**
	 * Problems (warning, error, critical) per category over the last N days, with labels, most frequent first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function category_summary( int $days ): array {
		$days = min( 365, max( 1, $days ) );
		$rows = (array) Db::results( "SELECT category, COUNT(*) AS n, MAX(created_at) AS last_at FROM {logs} WHERE level IN ('warning','error','critical') AND created_at >= %s GROUP BY category ORDER BY n DESC, category ASC", array( gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );
		$out  = array();
		foreach ( $rows as $r ) {
			$out[] = array(
				'category' => $r->category,
				'label' => \InquiryWarden\Diagnostics\Categorizer::label( (string) $r->category ),
				'count' => (int) $r->n,
				'last_at' => $r->last_at,
			);
		}
		return $out;
	}

	/** @return int rows deleted (0 days = everything) */
	public static function clear( int $older_than_days ): int {
		if ( $older_than_days <= 0 ) {
			$n = (int) Db::run( 'DELETE FROM {logs}' );
		} else {
			$n = (int) Db::run( 'DELETE FROM {logs} WHERE created_at < %s', array( gmdate( 'Y-m-d H:i:s', time() - $older_than_days * DAY_IN_SECONDS ) ) );
		}
		Logger::info( sprintf( 'Logs cleared (%s): %d rows removed.', $older_than_days > 0 ? "older than {$older_than_days} days" : 'all', $n ), array(), 'integration', 'logs' );
		return $n;
	}

	/** @param array<string,mixed> $f */
	public static function to_csv( array $f ): string {
		$out = Export::csv_line( array( 'id', 'time_utc', 'level', 'category', 'source', 'form', 'message', 'context' ) );
		$r   = self::query( $f, 1, 100 );
		$pages = min( (int) ceil( self::EXPORT_LIMIT / 100 ), (int) ceil( $r['total'] / 100 ) );
		for ( $page = 1; $page <= max( 1, $pages ); $page++ ) {
			$set = 1 === $page ? $r : self::query( $f, $page, 100 );
			foreach ( $set['items'] as $i ) {
				$out .= Export::csv_line( array( $i['id'], $i['created_at'], $i['level'], $i['category'], $i['source'], $i['form_name'], $i['message'], $i['context'] ? wp_json_encode( $i['context'] ) : '' ) );
			}
		}
		return $out;
	}

	/** @param array<string,mixed> $f */
	public static function csv_url( array $f = array() ): string {
		return add_query_arg( array_merge( array(
			'action' => 'inqw_logs_export',
			'_wpnonce' => wp_create_nonce( 'inqw_logs_export' ),
		), $f ), admin_url( 'admin-post.php' ) );
	}

	public function download(): void {
		if ( ! Caps::can( Caps::VIEW_LOGS ) ) {
			wp_die( esc_html__( 'You are not allowed to download this.', 'inquiry-warden' ), 403 );
		}
		check_admin_referer( 'inqw_logs_export' );
		$in = Request::query()->only( array( 'level', 'category', 'source', 'form_id', 'from', 'to', 'search' ) );
		$f = self::filters( $in );
		if ( is_wp_error( $f ) ) {
			wp_die( esc_html( $f->get_error_message() ), 400 );
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="inquiry-warden-logs-' . gmdate( 'Ymd-His' ) . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo "\xEF\xBB\xBF" . self::to_csv( $f ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV, sent as a download.
		exit;
	}
}
