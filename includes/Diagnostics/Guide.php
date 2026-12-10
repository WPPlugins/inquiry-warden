<?php
namespace InquiryWarden\Diagnostics;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 53: step-by-step troubleshooting guides (one per category) with per-user checklist progress.
 */
final class Guide {

	public const META = 'inqw_guide_progress';
	private const MAX_KEYS = 200;

	/** @return array<int,array<string,mixed>> */
	public static function all(): array {
		$out = array();
		foreach ( array_keys( Categorizer::all() ) as $cat ) {
			$g     = self::get( $cat );
			$out[] = array(
				'category' => $cat,
				'label' => $g['label'],
				'description' => $g['description'],
				'causes' => count( $g['causes'] ),
				'steps' => count( self::keys( $g ) ),
			);
		}
		return $out;
	}

	/** @return array<string,mixed>|null */
	public static function get( string $category ): ?array {
		$defs = Categorizer::all();
		$kb   = RootCause::knowledge();
		if ( ! isset( $defs[ $category ], $kb[ $category ] ) ) {
			return null;
		}
		$list = $kb[ $category ];
		usort( $list, static fn( $a, $b ) => $b['b'] <=> $a['b'] ); // Stable for equal weights: most common first.
		$causes = array();
		foreach ( $list as $c ) {
			$steps = array();
			foreach ( array_values( $c['s'] ) as $i => $text ) {
				$steps[] = array(
					'key' => $c['id'] . ':' . ( $i + 1 ),
					'text' => $text,
				);
			}
			$causes[] = array(
				'id' => $c['id'],
				'title' => $c['t'],
				'steps' => $steps,
			);
		}
		return array(
			'category' => $category,
			'label' => $defs[ $category ]['label'],
			'description' => $defs[ $category ]['description'],
			'causes' => $causes,
		);
	}

	/** @param array<string,mixed> $guide @return string[] */
	private static function keys( array $guide ): array {
		$k = array();
		foreach ( $guide['causes'] as $c ) {
			foreach ( $c['steps'] as $s ) {
				$k[] = $s['key'];
			}
		}
		return $k;
	}

	/** @return string[] step keys the user ticked (only keys that still exist in the guide) */
	public static function done( int $user_id, string $category ): array {
		$g = self::get( $category );
		if ( ! $g ) {
			return array();
		}
		$all = (array) get_user_meta( $user_id, self::META, true );
		$d   = array_map( 'strval', (array) ( $all[ $category ] ?? array() ) );
		return array_values( array_intersect( self::keys( $g ), $d ) );
	}

	/** @return array{done:string[],total:int} */
	public static function progress( int $user_id, string $category ): array {
		$g = self::get( $category );
		return array(
			'done' => self::done( $user_id, $category ),
			'total' => $g ? count( self::keys( $g ) ) : 0,
		);
	}

	/**
	 * @param mixed $keys
	 * @return array{done:string[],total:int}|\WP_Error
	 */
	public static function save( int $user_id, string $category, $keys ) {
		$g = self::get( $category );
		if ( ! $g ) {
			return new \WP_Error( 'inqw_not_found', __( 'Guide not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		if ( ! is_array( $keys ) || count( $keys ) > self::MAX_KEYS ) {
			return new \WP_Error( 'inqw_bad_progress', __( 'The progress list is invalid.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		$clean = array_values( array_intersect( self::keys( $g ), array_map( 'strval', $keys ) ) ); // Unknown keys are dropped, duplicates collapse.
		$all   = (array) get_user_meta( $user_id, self::META, true );
		if ( $clean ) {
			$all[ $category ] = $clean;
		} else {
			unset( $all[ $category ] );
		}
		$all ? update_user_meta( $user_id, self::META, $all ) : delete_user_meta( $user_id, self::META );
		return self::progress( $user_id, $category );
	}
}
