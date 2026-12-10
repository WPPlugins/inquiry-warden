<?php
namespace InquiryWarden\Submissions;

use InquiryWarden\Database\Db;
use InquiryWarden\Database\QueryBuilder;
defined( 'ABSPATH' ) || exit;

/**
 * Shared filter builder for the Inbox list (Features 7-8) and export (Feature 12).
 * Aliases used in the SQL: s = submissions, x = submission_search, f = forms.
 */
final class Query {

	/**
	 * The submissions list narrowed by the filters. Aliases: s = submissions, x = submission_search, f = forms.
	 *
	 * @param array<string,mixed> $a Filter arguments (tab, form_id, builder, status, date_from, date_to, search, field_key, field_value, ids).
	 * @param bool                $private Whether the user may search/filter on private values.
	 */
	public static function scope( array $a, bool $private ): QueryBuilder {
		$query = Db::from( 'submissions', 's' )
			->join( 'LEFT', 'submission_search', 'x', 'x.submission_id = s.id' )
			->join( 'LEFT', 'forms', 'f', 'f.id = s.form_id' );

		switch ( (string) ( $a['tab'] ?? 'inbox' ) ) {
			case 'starred':
				$query->where( 's.is_starred = 1 AND s.is_archived = 0' );
				break;
			case 'archived':
				$query->where( 's.is_archived = 1' );
				break;
			case 'all':
				break;
			default:
				$query->where( 's.is_archived = 0' );
		}
		if ( ! empty( $a['form_id'] ) ) {
			$query->where_eq( 's.form_id', (int) $a['form_id'] );
		}
		if ( '' !== (string) ( $a['builder'] ?? '' ) ) {
			$query->where_eq( 's.builder', (string) $a['builder'] );
		}
		if ( '' !== (string) ( $a['status'] ?? '' ) ) {
			$query->where_eq( 's.status', (string) $a['status'] );
		}
		if ( '' !== (string) ( $a['date_from'] ?? '' ) ) {
			$query->where( 's.submitted_at >= %s', self::local_day_to_utc( (string) $a['date_from'], false ) );
		}
		if ( '' !== (string) ( $a['date_to'] ?? '' ) ) {
			$query->where( 's.submitted_at < %s', self::local_day_to_utc( (string) $a['date_to'], true ) );
		}
		if ( in_array( (string) ( $a['duplicate'] ?? '' ), array( 'suspected', 'confirmed', 'not_duplicate' ), true ) ) {
			$query->where_eq( 's.duplicate_class', (string) $a['duplicate'] );
		}
		if ( ! empty( $a['ids'] ) && is_array( $a['ids'] ) ) {
			$ids = array_values( array_unique( array_filter( array_map( 'intval', $a['ids'] ) ) ) );
			if ( $ids ) {
				$query->where_in( 's.id', $ids );
			}
		}

		$term = trim( (string) ( $a['search'] ?? '' ) );
		if ( '' !== $term ) {
			$like = '%' . Db::like( $term ) . '%';
			if ( $private ) {
				$query->where( '( x.name LIKE %s OR x.email LIKE %s OR x.phone LIKE %s OR f.name LIKE %s OR s.source_url LIKE %s )', $like, $like, $like, $like, $like );
			} else {
				$query->where( '( f.name LIKE %s OR s.source_url LIKE %s )', $like, $like );
			}
		}
		if ( '' !== (string) ( $a['field_key'] ?? '' ) && '' !== (string) ( $a['field_value'] ?? '' ) && $private ) {
			$query->where(
				's.fields_json LIKE %s AND s.fields_json LIKE %s',
				'%' . Db::like( '"key":' . wp_json_encode( (string) $a['field_key'] ) ) . '%',
				'%' . Db::like( trim( (string) wp_json_encode( (string) $a['field_value'] ), '"' ) ) . '%'
			);
		}
		return $query;
	}

	/** Convert a site-local YYYY-MM-DD to a UTC datetime bound (start of day, or start of the next day). */
	public static function local_day_to_utc( string $ymd, bool $next_day ): string {
		$d = \DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd, wp_timezone() );
		if ( ! $d ) {
			return '1970-01-01 00:00:00';
		}
		if ( $next_day ) {
			$d = $d->modify( '+1 day' );
		}
		return $d->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}
}
