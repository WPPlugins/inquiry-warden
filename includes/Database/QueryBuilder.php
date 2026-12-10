<?php
namespace InquiryWarden\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Fluent query builder for the plugin's own tables. Built through Db::from().
 *
 * Every piece of SQL text given to it must be a literal written in the source, using the same markers as Db:
 * %s %d %f %i for one value, [d] [s] [f] for a list, {table} for a table. Values never become part of the text.
 * Column names given to the shortcut methods (where_eq, where_in, where_like, order_by, group_by) are checked
 * against a strict pattern, and directions and join types against a fixed list.
 *
 *     Db::from( 'submissions', 's' )
 *         ->select( 's.id', 'f.name AS form_name' )
 *         ->join( 'LEFT', 'forms', 'f', 'f.id = s.form_id' )
 *         ->where( 's.is_archived = 0' )
 *         ->where_eq( 's.form_id', $form_id )
 *         ->where_in( 's.id', $ids )
 *         ->order_by( 's.id', 'DESC' )
 *         ->limit( 20 )
 *         ->offset( 40 )
 *         ->results();
 */
final class QueryBuilder {

	/** Pattern a column (optionally qualified by an alias) must match. */
	private const COLUMN = '/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/';

	private string $table;
	private string $alias;

	/** @var array<int,array{0:string,1:array<int,mixed>}> */
	private array $columns = array();

	/** @var array<int,array{0:string,1:array<int,mixed>}> */
	private array $joins = array();

	/** @var array<int,array{0:string,1:array<int,mixed>}> */
	private array $wheres = array();

	/** @var array<int,string> */
	private array $groups = array();

	/** @var array<int,array{0:string,1:array<int,mixed>}> */
	private array $havings = array();

	/** @var array<int,string> */
	private array $orders = array();

	private ?int $limit  = null;
	private ?int $offset = null;

	/** Set by a call that was given something it refuses; the query then returns nothing and runs nothing. */
	private bool $invalid = false;

	public function __construct( string $table, string $alias = '' ) {
		$this->table = $table;
		$this->alias = $alias;
		if ( '' === Db::table( $table ) || ( '' !== $alias && ! self::is_name( $alias ) ) ) {
			$this->invalid = true;
		}
	}

	/** The columns to read. Each is a literal such as 'f.id', 'COUNT(*) AS n' or 'SUM(status = \'failed\') AS bad'. */
	public function select( string ...$columns ): self {
		foreach ( $columns as $column ) {
			$this->columns[] = array( $column, array() );
		}
		return $this;
	}

	/**
	 * A column expression that carries values, for example 'DATE_SUB( %s, INTERVAL %d DAY ) AS since'.
	 *
	 * @param mixed ...$args Values for the markers in $expression.
	 */
	public function select_raw( string $expression, ...$args ): self {
		$this->columns[] = array( $expression, $args );
		return $this;
	}

	/** Join another of the plugin's tables. $type is INNER, LEFT or RIGHT. $on is a literal condition. */
	public function join( string $type, string $table, string $alias, string $on, ...$args ): self {
		$type = strtoupper( $type );
		if ( ! in_array( $type, array( 'INNER', 'LEFT', 'RIGHT' ), true ) || '' === Db::table( $table ) || ! self::is_name( $alias ) ) {
			$this->invalid = true;
			return $this;
		}
		$this->joins[] = array( $type . ' JOIN {' . $table . '} ' . $alias . ' ON ' . $on, $args );
		return $this;
	}

	/**
	 * A condition, as a literal with markers, for example 's.submitted_at >= %s'. Conditions are joined with AND.
	 *
	 * @param mixed ...$args Values for the markers in $condition.
	 */
	public function where( string $condition, ...$args ): self {
		$this->wheres[] = array( '(' . $condition . ')', $args );
		return $this;
	}

	/** column = value. Whole numbers are bound as %d, decimals as %f, anything else as %s. null becomes IS NULL. */
	public function where_eq( string $column, $value ): self {
		if ( ! self::is_column( $column ) ) {
			$this->invalid = true;
			return $this;
		}
		if ( null === $value ) {
			return $this->where( $column . ' IS NULL' );
		}
		return $this->where( $column . ' = ' . self::marker( $value ), $value );
	}

	/** column <> value, with the same binding rules as where_eq(). */
	public function where_not( string $column, $value ): self {
		if ( ! self::is_column( $column ) ) {
			$this->invalid = true;
			return $this;
		}
		if ( null === $value ) {
			return $this->where( $column . ' IS NOT NULL' );
		}
		return $this->where( $column . ' <> ' . self::marker( $value ), $value );
	}

	/**
	 * column IN ( ... ). An empty list matches nothing.
	 *
	 * @param array<int,mixed> $values Values.
	 * @param string           $type   d for whole numbers, s for text, f for decimals.
	 */
	public function where_in( string $column, array $values, string $type = 'd' ): self {
		if ( ! self::is_column( $column ) || ! in_array( $type, array( 'd', 's', 'f' ), true ) ) {
			$this->invalid = true;
			return $this;
		}
		return $this->where( $column . ' IN ([' . $type . '])', $values );
	}

	/**
	 * column NOT IN ( ... ). An empty list matches everything.
	 *
	 * @param array<int,mixed> $values Values.
	 */
	public function where_not_in( string $column, array $values, string $type = 'd' ): self {
		if ( ! self::is_column( $column ) || ! in_array( $type, array( 'd', 's', 'f' ), true ) ) {
			$this->invalid = true;
			return $this;
		}
		return $this->where( $column . ' NOT IN ([' . $type . '])', $values );
	}

	/** column LIKE '%text%'. $mode is contains, starts or ends. The text's own % and _ are escaped. */
	public function where_like( string $column, string $text, string $mode = 'contains' ): self {
		if ( ! self::is_column( $column ) || ! in_array( $mode, array( 'contains', 'starts', 'ends' ), true ) ) {
			$this->invalid = true;
			return $this;
		}
		$like = Db::like( $text );
		$like = 'starts' === $mode ? $like . '%' : ( 'ends' === $mode ? '%' . $like : '%' . $like . '%' );
		return $this->where( $column . ' LIKE %s', $like );
	}

	/** column >= from AND column <= to, or only one side when the other is null. */
	public function where_between( string $column, $from, $to ): self {
		if ( ! self::is_column( $column ) ) {
			$this->invalid = true;
			return $this;
		}
		if ( null !== $from ) {
			$this->where( $column . ' >= ' . self::marker( $from ), $from );
		}
		if ( null !== $to ) {
			$this->where( $column . ' <= ' . self::marker( $to ), $to );
		}
		return $this;
	}

	/** GROUP BY one or more columns. */
	public function group_by( string ...$columns ): self {
		foreach ( $columns as $column ) {
			if ( ! self::is_column( $column ) ) {
				$this->invalid = true;
				return $this;
			}
			$this->groups[] = $column;
		}
		return $this;
	}

	/**
	 * A HAVING condition, as a literal with markers.
	 *
	 * @param mixed ...$args Values for the markers in $condition.
	 */
	public function having( string $condition, ...$args ): self {
		$this->havings[] = array( '(' . $condition . ')', $args );
		return $this;
	}

	/** GROUP BY an expression written as a literal, for example 'DATE(started_at)'. */
	public function group_by_raw( string $expression ): self {
		$this->groups[] = $expression;
		return $this;
	}

	/** ORDER BY a column. $direction is ASC or DESC. Call again for a second sort key. */
	public function order_by( string $column, string $direction = 'ASC' ): self {
		$direction = strtoupper( $direction );
		if ( ! self::is_column( $column ) || ! in_array( $direction, array( 'ASC', 'DESC' ), true ) ) {
			$this->invalid = true;
			return $this;
		}
		$this->orders[] = $column . ' ' . $direction;
		return $this;
	}

	/** ORDER BY an expression written as a literal, for example 'ABS(TIMESTAMPDIFF(SECOND, created_at, created_at)) ASC'. */
	public function order_by_raw( string $expression ): self {
		$this->orders[] = $expression;
		return $this;
	}

	/** At most $limit rows. */
	public function limit( int $limit ): self {
		$this->limit = max( 0, $limit );
		return $this;
	}

	/** Skip $offset rows. Only used together with limit(). */
	public function offset( int $offset ): self {
		$this->offset = max( 0, $offset );
		return $this;
	}

	/** The SELECT, prepared, or '' when the query is not valid. Handy in tests. */
	public function to_sql(): string {
		$built = $this->select_sql( false );
		return null === $built ? '' : Db::prepare( $built[0], $built[1] );
	}

	/**
	 * Every matching row.
	 *
	 * @return array<int,object|array<string,mixed>>
	 */
	public function results( string $output = OBJECT ): array {
		$built = $this->select_sql( false );
		return null === $built ? array() : Db::results( $built[0], $built[1], $output );
	}

	/**
	 * The first matching row.
	 *
	 * @return object|array<string,mixed>|null
	 */
	public function row( string $output = OBJECT ) {
		$built = $this->select_sql( false );
		return null === $built ? null : Db::row( $built[0], $built[1], $output );
	}

	/** The first value of the first row. */
	public function var(): ?string {
		$built = $this->select_sql( false );
		return null === $built ? null : Db::var( $built[0], $built[1] );
	}

	/**
	 * The first column of every row.
	 *
	 * @return array<int,string>
	 */
	public function col(): array {
		$built = $this->select_sql( false );
		return null === $built ? array() : Db::col( $built[0], $built[1] );
	}

	/** How many rows match, ignoring limit, offset and ordering. */
	public function count(): int {
		$built = $this->select_sql( true );
		return null === $built ? 0 : (int) Db::var( $built[0], $built[1] );
	}

	/** Whether at least one row matches. */
	public function exists(): bool {
		$clone          = clone $this;
		$clone->columns = array( array( '1', array() ) );
		$clone->limit   = 1;
		return null !== $clone->var();
	}

	/**
	 * Delete the matching rows. Refuses to run without a condition.
	 *
	 * @return int|false Rows deleted, or false when refused or on an error.
	 */
	public function delete() {
		if ( $this->invalid || array() === $this->wheres || array() !== $this->joins || '' !== $this->alias ) {
			return false;
		}
		list( $where, $args ) = $this->clause( $this->wheres, 'WHERE' );
		return Db::run( 'DELETE FROM {' . $this->table . '}' . $where, $args );
	}

	/**
	 * Update the matching rows. Refuses to run without a condition.
	 *
	 * @param array<string,mixed> $set     Column => new value (null is stored as NULL).
	 * @param array<int,string>   $raw_set Literal assignments such as 'occurrences = occurrences + 1'.
	 * @return int|false Rows changed, or false when refused or on an error.
	 */
	public function update( array $set, array $raw_set = array() ) {
		if ( $this->invalid || array() === $this->wheres || array() !== $this->joins || '' !== $this->alias || ( array() === $set && array() === $raw_set ) ) {
			return false;
		}
		$parts = array();
		$args  = array();
		foreach ( $set as $column => $value ) {
			if ( ! is_string( $column ) || 1 !== preg_match( '/^[A-Za-z_][A-Za-z0-9_]*$/', $column ) ) {
				return false;
			}
			if ( null === $value ) {
				$parts[] = $column . ' = NULL';
				continue;
			}
			$parts[] = $column . ' = ' . self::marker( $value );
			$args[]  = $value;
		}
		foreach ( $raw_set as $assignment ) {
			$parts[] = $assignment;
		}
		list( $where, $where_args ) = $this->clause( $this->wheres, 'WHERE' );
		return Db::run( 'UPDATE {' . $this->table . '} SET ' . implode( ', ', $parts ) . $where, array_merge( $args, $where_args ) );
	}

	/**
	 * Assemble the SELECT text and the values for its markers.
	 *
	 * @return array{0:string,1:array<int,mixed>}|null Null when a call was refused.
	 */
	private function select_sql( bool $count ): ?array {
		if ( $this->invalid ) {
			return null;
		}
		$args = array();
		$sql  = 'SELECT ';
		if ( $count ) {
			$sql .= 'COUNT(*)';
		} elseif ( array() === $this->columns ) {
			$sql .= '*';
		} else {
			$list = array();
			foreach ( $this->columns as $column ) {
				$list[] = $column[0];
				$args   = array_merge( $args, $column[1] );
			}
			$sql .= implode( ', ', $list );
		}
		$sql .= ' FROM {' . $this->table . '}' . ( '' !== $this->alias ? ' ' . $this->alias : '' );
		foreach ( $this->joins as $join ) {
			$sql .= ' ' . $join[0];
			$args = array_merge( $args, $join[1] );
		}
		list( $where, $where_args ) = $this->clause( $this->wheres, 'WHERE' );
		$sql                       .= $where;
		$args                       = array_merge( $args, $where_args );
		if ( array() !== $this->groups && ! $count ) {
			$sql .= ' GROUP BY ' . implode( ', ', $this->groups );
		}
		if ( ! $count ) {
			list( $having, $having_args ) = $this->clause( $this->havings, 'HAVING' );
			$sql                         .= $having;
			$args                         = array_merge( $args, $having_args );
			if ( array() !== $this->orders ) {
				$sql .= ' ORDER BY ' . implode( ', ', $this->orders );
			}
			if ( null !== $this->limit ) {
				$sql   .= ' LIMIT %d';
				$args[] = $this->limit;
				if ( null !== $this->offset ) {
					$sql   .= ' OFFSET %d';
					$args[] = $this->offset;
				}
			}
		}
		return array( $sql, $args );
	}

	/**
	 * Join conditions with AND under a keyword.
	 *
	 * @param array<int,array{0:string,1:array<int,mixed>}> $items Conditions and their values.
	 * @return array{0:string,1:array<int,mixed>}
	 */
	private function clause( array $items, string $keyword ): array {
		if ( array() === $items ) {
			return array( '', array() );
		}
		$parts = array();
		$args  = array();
		foreach ( $items as $item ) {
			$parts[] = $item[0];
			$args    = array_merge( $args, $item[1] );
		}
		return array( ' ' . $keyword . ' ' . implode( ' AND ', $parts ), $args );
	}

	/** The marker for a value: %d for whole numbers, %f for decimals, %s for the rest. */
	private static function marker( $value ): string {
		if ( is_int( $value ) || is_bool( $value ) ) {
			return '%d';
		}
		return is_float( $value ) ? '%f' : '%s';
	}

	private static function is_name( string $name ): bool {
		return 1 === preg_match( '/^[A-Za-z_][A-Za-z0-9_]*$/', $name );
	}

	private static function is_column( string $column ): bool {
		return 1 === preg_match( self::COLUMN, $column );
	}
}
