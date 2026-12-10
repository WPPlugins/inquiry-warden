<?php
namespace InquiryWarden\Database;

defined( 'ABSPATH' ) || exit;

/**
 * The only class in the plugin that talks to $wpdb.
 *
 * Every query is a literal SQL string written in the source, with three kinds of marker instead of any
 * interpolation:
 *
 *  - {forms}, {submissions}, ...  one of the plugin's own tables (see Schema::KEYS), or {wp:posts} for a core table.
 *  - %s %d %f %i                  one value, as in $wpdb->prepare().
 *  - [d] [s] [f]                  a list of values, written inside IN ( ). Pass the list as one argument.
 *
 * Nothing a visitor or an administrator typed ever becomes part of the SQL text: values travel as arguments and
 * are bound by $wpdb->prepare(); table names come from a fixed list; column names in the write helpers are checked
 * against a strict pattern. The SQL text itself is also screened for statement separators and comments.
 *
 *     Db::var( 'SELECT id FROM {forms} WHERE builder = %s AND external_id = %s', array( $builder, $id ) );
 *     Db::col( 'SELECT id FROM {forms} WHERE id IN ([d])', array( $ids ) );
 *     Db::from( 'logs', 'l' )->where( 'l.level = %s', 'error' )->limit( 20 )->results();
 *
 * See QueryBuilder for the fluent form. tests/cli/test_db_literals.php checks that no call passes anything but a
 * literal as SQL text.
 */
final class Db {

	/** Core tables that may be named in a query, as {wp:name}. */
	private const CORE_TABLES = array( 'posts', 'postmeta', 'users', 'usermeta', 'options' );

	/** Pattern a column name must match in the write helpers. */
	private const COLUMN = '/^[A-Za-z_][A-Za-z0-9_]*$/';

	/** Start a query on one of the plugin's tables. */
	public static function from( string $table, string $alias = '' ): QueryBuilder {
		return new QueryBuilder( $table, $alias );
	}

	/** Full name of one of the plugin's tables, or '' when the name is not in the list. */
	public static function table( string $key ): string {
		return in_array( $key, Schema::KEYS, true ) ? Schema::table( $key ) : '';
	}

	/**
	 * Turn literal SQL with markers into a prepared statement.
	 *
	 * @param string           $sql  SQL text written in the source.
	 * @param array<int,mixed> $args Values, in the order of the %-markers and [lists].
	 * @return string The prepared statement, or '' when the markers and the arguments do not agree.
	 */
	public static function prepare( string $sql, array $args = array() ): string {
		global $wpdb;
		$expanded = self::expand( $sql, array_values( $args ) );
		if ( null === $expanded ) {
			return '';
		}
		list( $text, $values ) = $expanded;
		if ( array() === $values ) {
			return str_replace( '%%', '%', $text );
		}
		// The text is made only of the caller's literal SQL, plugin table names and bare %-markers; every value is bound here.
		return (string) $wpdb->prepare( $text, $values ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- see above.
	}

	/**
	 * Rows of a SELECT.
	 *
	 * @param array<int,mixed> $args Values.
	 * @return array<int,object|array<string,mixed>>
	 */
	public static function results( string $sql, array $args = array(), string $output = OBJECT ): array {
		global $wpdb;
		$query = self::prepare( $sql, $args );
		if ( '' === $query ) {
			return array();
		}
		$rows = $wpdb->get_results( $query, $output ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the plugin's own tables; the text was prepared by prepare() above.
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The first row of a SELECT.
	 *
	 * @param array<int,mixed> $args Values.
	 * @return object|array<string,mixed>|null
	 */
	public static function row( string $sql, array $args = array(), string $output = OBJECT ) {
		global $wpdb;
		$query = self::prepare( $sql, $args );
		if ( '' === $query ) {
			return null;
		}
		return $wpdb->get_row( $query, $output ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the plugin's own tables; the text was prepared by prepare() above.
	}

	/**
	 * The first value of the first row, or null when there is none.
	 *
	 * @param array<int,mixed> $args Values.
	 */
	public static function var( string $sql, array $args = array() ): ?string {
		global $wpdb;
		$query = self::prepare( $sql, $args );
		if ( '' === $query ) {
			return null;
		}
		return $wpdb->get_var( $query ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the plugin's own tables; the text was prepared by prepare() above.
	}

	/**
	 * The first column of every row.
	 *
	 * @param array<int,mixed> $args Values.
	 * @return array<int,string>
	 */
	public static function col( string $sql, array $args = array() ): array {
		global $wpdb;
		$query = self::prepare( $sql, $args );
		if ( '' === $query ) {
			return array();
		}
		$values = $wpdb->get_col( $query ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the plugin's own tables; the text was prepared by prepare() above.
		return is_array( $values ) ? $values : array();
	}

	/**
	 * Run a statement that changes data (UPDATE, DELETE, INSERT ... SELECT, OPTIMIZE).
	 *
	 * @param array<int,mixed> $args Values.
	 * @return int|false Rows affected, or false on an error.
	 */
	public static function run( string $sql, array $args = array() ) {
		global $wpdb;
		$query = self::prepare( $sql, $args );
		if ( '' === $query ) {
			return false;
		}
		return $wpdb->query( $query ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the plugin's own tables; the text was prepared by prepare() above.
	}

	/**
	 * Insert one row.
	 *
	 * @param array<string,mixed>    $data    Column => value.
	 * @param array<int,string>|null $formats %s, %d or %f for each column, null to bind everything as text.
	 * @return int|false Rows inserted, or false on an error.
	 */
	public static function insert( string $table, array $data, ?array $formats = null ) {
		global $wpdb;
		$name = self::table( $table );
		if ( '' === $name || ! self::columns_ok( $data ) ) {
			return false;
		}
		return $wpdb->insert( $name, $data, $formats ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own table, a fixed name; values are bound by wpdb.
	}

	/**
	 * Replace one row (insert, or overwrite the row with the same key).
	 *
	 * @param array<string,mixed>    $data    Column => value.
	 * @param array<int,string>|null $formats %s, %d or %f for each column.
	 * @return int|false
	 */
	public static function replace( string $table, array $data, ?array $formats = null ) {
		global $wpdb;
		$name = self::table( $table );
		if ( '' === $name || ! self::columns_ok( $data ) ) {
			return false;
		}
		return $wpdb->replace( $name, $data, $formats ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a fixed name; values are bound by wpdb.
	}

	/**
	 * Update rows. $where is column => value, all of which must match.
	 *
	 * @param array<string,mixed>    $data          Column => new value.
	 * @param array<string,mixed>    $where         Column => value to match.
	 * @param array<int,string>|null $formats       Formats for $data.
	 * @param array<int,string>|null $where_formats Formats for $where.
	 * @return int|false Rows changed, or false on an error.
	 */
	public static function update( string $table, array $data, array $where, ?array $formats = null, ?array $where_formats = null ) {
		global $wpdb;
		$name = self::table( $table );
		if ( '' === $name || array() === $where || ! self::columns_ok( $data ) || ! self::columns_ok( $where ) ) {
			return false;
		}
		return $wpdb->update( $name, $data, $where, $formats, $where_formats ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a fixed name; values are bound by wpdb.
	}

	/**
	 * Delete rows. $where is column => value, all of which must match. An empty $where deletes nothing.
	 *
	 * @param array<string,mixed>    $where         Column => value to match.
	 * @param array<int,string>|null $where_formats Formats for $where.
	 * @return int|false Rows deleted, or false on an error.
	 */
	public static function delete( string $table, array $where, ?array $where_formats = null ) {
		global $wpdb;
		$name = self::table( $table );
		if ( '' === $name || array() === $where || ! self::columns_ok( $where ) ) {
			return false;
		}
		return $wpdb->delete( $name, $where, $where_formats ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a fixed name; values are bound by wpdb.
	}

	/** Id given to the last inserted row. */
	public static function insert_id(): int {
		global $wpdb;
		return (int) $wpdb->insert_id;
	}

	/** Rows changed by the last statement. */
	public static function affected(): int {
		global $wpdb;
		return (int) $wpdb->rows_affected;
	}

	/** Text of the last database error, empty when there was none. */
	public static function last_error(): string {
		global $wpdb;
		return (string) $wpdb->last_error;
	}

	/** The table prefix of this site (wp_, for example). */
	public static function prefix(): string {
		global $wpdb;
		return (string) $wpdb->prefix;
	}

	/** The CHARACTER SET and COLLATE clause to end a CREATE TABLE statement with. */
	public static function charset_collate(): string {
		global $wpdb;
		return (string) $wpdb->get_charset_collate();
	}

	/** Escape text so it can be used inside a LIKE value (the % and _ of the text lose their meaning). */
	public static function like( string $text ): string {
		global $wpdb;
		return $wpdb->esc_like( $text );
	}

	/**
	 * Names of the plugin's tables that exist in the database.
	 *
	 * @return array<int,string>
	 */
	public static function existing_tables(): array {
		return self::col( 'SHOW TABLES LIKE %s', array( self::like( Schema::table( '' ) ) . '%' ) );
	}

	/**
	 * Replace the markers of a statement and gather the values in the order the markers appear.
	 *
	 * @param array<int,mixed> $args Values given by the caller.
	 * @return array{0:string,1:array<int,mixed>}|null Text and values, or null when they do not fit together.
	 */
	private static function expand( string $sql, array $args ): ?array {
		if ( ! self::sql_ok( $sql ) ) {
			return null;
		}
		$values = array();
		$next   = 0;
		$bad    = false;
		$text   = preg_replace_callback(
			'/\{([a-z_]+|wp:[a-z]+)\}|\[([dsf])\]|%(%|[sdfi])|%[0-9]*\$?[a-zA-Z]/',
			static function ( array $m ) use ( &$values, &$next, &$bad, $args ): string {
				if ( isset( $m[1] ) && '' !== $m[1] ) {
					$name = self::resolve_table( $m[1] );
					if ( '' === $name ) {
						$bad = true;
						return '';
					}
					$values[] = $name;
					return '%i';
				}
				if ( isset( $m[2] ) && '' !== $m[2] ) {
					if ( ! array_key_exists( $next, $args ) || ! is_array( $args[ $next ] ) ) {
						$bad = true;
						return '';
					}
					$list = array_values( $args[ $next ] );
					++$next;
					if ( array() === $list ) {
						return 'NULL';
					}
					foreach ( $list as $item ) {
						$values[] = $item;
					}
					return implode( ',', array_fill( 0, count( $list ), '%' . $m[2] ) );
				}
				if ( isset( $m[3] ) && '%' === $m[3] ) {
					return '%%';
				}
				if ( ! isset( $m[3] ) || '' === $m[3] || ! array_key_exists( $next, $args ) || is_array( $args[ $next ] ) ) {
					$bad = true;
					return '';
				}
				$values[] = $args[ $next ];
				++$next;
				return $m[0];
			},
			$sql
		);
		if ( $bad || null === $text || false !== strpbrk( $text, '{}' ) || count( $args ) !== $next ) {
			_doing_it_wrong( __METHOD__, 'The SQL markers and the arguments do not match.', '1.0.0' );
			return null;
		}
		return array( $text, $values );
	}

	/** Full name for a {table} marker, or '' when it is not allowed. */
	private static function resolve_table( string $marker ): string {
		global $wpdb;
		if ( 0 === strpos( $marker, 'wp:' ) ) {
			$core = substr( $marker, 3 );
			return in_array( $core, self::CORE_TABLES, true ) ? (string) $wpdb->$core : '';
		}
		return self::table( $marker );
	}

	/** Whether the SQL text is free of statement separators and comments. */
	public static function sql_ok( string $sql ): bool {
		return '' !== trim( $sql ) && ! preg_match( '/;|\/\*|\*\/|--|#|\\\\|\x00/', $sql );
	}

	/**
	 * Whether every key of an array is a plain column name.
	 *
	 * @param array<string,mixed> $columns Column => value.
	 */
	private static function columns_ok( array $columns ): bool {
		foreach ( array_keys( $columns ) as $column ) {
			if ( ! is_string( $column ) || 1 !== preg_match( self::COLUMN, $column ) ) {
				return false;
			}
		}
		return true;
	}
}
