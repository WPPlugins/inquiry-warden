<?php
namespace InquiryWarden\Discovery;

use InquiryWarden\Adapters\Registry;
use InquiryWarden\Database\Db;
use InquiryWarden\Events\EventBus;
use InquiryWarden\Logging\Logger;
use InquiryWarden\Queue\Queue;

defined( 'ABSPATH' ) || exit;

/**
 * Form discovery (Feature 1): keeps {prefix}inqw_forms and form_locations in
 * sync with what the available adapters report.
 */
final class Discovery implements \InquiryWarden\Core\Bootable {

	public const JOB          = 'discover_forms';
	public const OPTION_LAST  = 'inqw_last_discovery';
	private const DAY_SECONDS = 86400;

	public static function init(): void {
		Queue::register_handler( self::JOB, array( self::class, 'run' ) );
		ChangeDetector::init();
		add_action( 'init', array( self::class, 'maybe_schedule_daily' ), 30 );
	}

	/** Queue a debounced discovery run (one per minute bucket). */
	public static function schedule(): void {
		Queue::enqueue( self::JOB, array(), 'discover_forms_' . (int) floor( time() / 60 ), 5, 3 );
	}

	public static function maybe_schedule_daily(): void {
		$last = (array) get_option( self::OPTION_LAST, array() );
		if ( empty( $last['at'] ) || ( time() - (int) $last['at'] ) > self::DAY_SECONDS ) {
			self::schedule();
		}
	}

	/**
	 * Run discovery now.
	 *
	 * @return array{scanned_builders:int,created:int,updated:int,deleted:int,failed_builders:string[],duration_ms:int}
	 */
	public static function run(): array {
		$start   = microtime( true );
		$now     = gmdate( 'Y-m-d H:i:s' );
		$stats   = array(
			'scanned_builders' => 0,
			'created'          => 0,
			'updated'          => 0,
			'deleted'          => 0,
			'failed_builders'  => array(),
			'duration_ms'      => 0,
		);

		foreach ( Registry::available() as $slug => $adapter ) {
			if ( ! in_array( 'discover', $adapter->capabilities(), true ) ) {
				continue;
			}
			try {
				$found = $adapter->discover_forms();
			} catch ( \Throwable $e ) {
				Logger::error( 'Discovery failed: ' . $e->getMessage(), array( 'builder' => $slug ), 'integration', 'discovery' );
				$stats['failed_builders'][] = $slug;
				continue;
			}
			++$stats['scanned_builders'];

			$seen = array();
			foreach ( $found as $form ) {
				$external_id = (string) ( $form['external_id'] ?? '' );
				if ( '' === $external_id ) {
					Logger::warning( 'Discovery skipped a form without external_id', array( 'builder' => $slug ), 'integration', 'discovery' );
					continue;
				}
				$seen[] = $external_id;

				$fields      = (array) ( $form['fields'] ?? array() );
				$fields_json = wp_json_encode( $fields );
				$fields_hash = self::fields_hash( $fields );
				$settings_h  = sha1( (string) wp_json_encode( $form['settings'] ?? array() ) );
				$status      = in_array( $form['status'] ?? 'active', array( 'active', 'draft', 'trashed' ), true ) ? $form['status'] : 'active';

				$existing = Db::row( 'SELECT * FROM {forms} WHERE builder = %s AND external_id = %s', array( $slug, $external_id ) );
				$new_locs = self::clean_locations( (array) ( $form['locations'] ?? array() ) );

				if ( ! $existing ) {
					Db::insert( 'forms', array(
						'builder'       => $slug,
						'external_id'   => $external_id,
						'name'          => substr( (string) ( $form['name'] ?? '' ), 0, 255 ),
						'status'        => $status,
						'fields_json'   => $fields_json,
						'fields_hash'   => $fields_hash,
						'settings_hash' => $settings_h,
						'first_seen_at' => $now,
						'last_seen_at'  => $now,
					) );
					$form_id = (int) Db::insert_id();
					self::replace_locations( $form_id, $new_locs, $now );
					++$stats['created'];
					EventBus::emit( 'form.discovered', array(
						'form_id' => $form_id,
						'builder' => $slug,
						'external_id' => $external_id,
					) );
					continue;
				}

				$form_id  = (int) $existing->id;
				$old_locs = self::stored_locations( $form_id );
				$before   = array(
					'name'          => $existing->name,
					'status'        => $existing->status,
					'fields'        => json_decode( (string) $existing->fields_json, true ),
					'fields_valid'  => null !== json_decode( (string) $existing->fields_json, true ),
					'settings_hash' => $existing->settings_hash,
					'locations'     => $old_locs,
				);
				$after    = array(
					'name'          => substr( (string) ( $form['name'] ?? '' ), 0, 255 ),
					'status'        => $status,
					'fields'        => $fields,
					'settings_hash' => $settings_h,
					'locations'     => $new_locs,
				);

				Db::update( 'forms', array(
					'name'          => $after['name'],
					'status'        => $status,
					'fields_json'   => $fields_json,
					'fields_hash'   => $fields_hash,
					'settings_hash' => $settings_h,
					'last_seen_at'  => $now,
					'deleted_at'    => null,
				), array( 'id' => $form_id ) );
				self::replace_locations( $form_id, $new_locs, $now );

				if ( self::differs( $before, $after, (string) $existing->status ) ) {
					++$stats['updated'];
				}
				// Always emit so the change detector (Feature 4) can compare snapshots.
				EventBus::emit( 'form.updated', array(
					'form_id' => $form_id,
					'builder' => $slug,
					'external_id' => $external_id,
					'before' => $before,
					'after' => $after,
				) );
			}

			// Forms of this builder no longer reported by the (successfully scanned) adapter.
			$stored = Db::results( "SELECT id, external_id, status FROM {forms} WHERE builder = %s AND status <> 'deleted'", array( $slug ) );
			foreach ( $stored as $row ) {
				if ( in_array( (string) $row->external_id, $seen, true ) ) {
					continue;
				}
				Db::update( 'forms', array(
					'status' => 'deleted',
					'deleted_at' => $now,
				), array( 'id' => (int) $row->id ) );
				Db::delete( 'form_locations', array( 'form_id' => (int) $row->id ), array( '%d' ) );
				++$stats['deleted'];
				EventBus::emit( 'form.deleted', array(
					'form_id' => (int) $row->id,
					'builder' => $slug,
					'external_id' => $row->external_id,
					'previous_status' => $row->status,
				) );
			}
		}

		UnsupportedDetector::run();

		$stats['duration_ms'] = (int) round( ( microtime( true ) - $start ) * 1000 );
		update_option( self::OPTION_LAST, array_merge( $stats, array( 'at' => time() ) ), false );
		return $stats;
	}

	/**
	 * Order-insensitive hash of field structure (reordering is not a change).
	 *
	 * @param array<int,array<string,mixed>> $fields
	 */
	public static function fields_hash( array $fields ): string {
		$norm = array();
		foreach ( $fields as $f ) {
			$norm[ (string) ( $f['key'] ?? '' ) ] = array( (string) ( $f['type'] ?? '' ), ! empty( $f['required'] ) );
		}
		ksort( $norm );
		return sha1( (string) wp_json_encode( $norm ) );
	}

	/**
	 * @param array<int,array<string,mixed>> $locations
	 * @return array<int,array{post_id:?int,url:string,source:string}>
	 */
	private static function clean_locations( array $locations ): array {
		$out = array();
		foreach ( $locations as $l ) {
			$url = esc_url_raw( (string) ( $l['url'] ?? '' ) );
			if ( '' === $url ) {
				continue;
			}
			$out[ $url ] = array(
				'post_id' => isset( $l['post_id'] ) ? (int) $l['post_id'] : null,
				'url'     => $url,
				'source'  => substr( sanitize_key( (string) ( $l['source'] ?? 'content' ) ), 0, 40 ),
			);
		}
		ksort( $out );
		return array_values( $out );
	}

	/** @return array<int,array{post_id:?int,url:string,source:string}> */
	public static function stored_locations( int $form_id ): array {
		$rows = Db::results( 'SELECT post_id, url, source FROM {form_locations} WHERE form_id = %d ORDER BY url ASC', array( $form_id ) );
		return array_map(
			static fn( $r ) => array(
				'post_id' => null === $r->post_id ? null : (int) $r->post_id,
				'url' => $r->url,
				'source' => $r->source,
			),
			$rows
		);
	}

	/**
	 * @param array<int,array<string,mixed>> $locations
	 */
	private static function replace_locations( int $form_id, array $locations, string $now ): void {
		Db::delete( 'form_locations', array( 'form_id' => $form_id ), array( '%d' ) );
		foreach ( $locations as $l ) {
			Db::insert( 'form_locations', array(
				'form_id'     => $form_id,
				'post_id'     => $l['post_id'],
				'url'         => $l['url'],
				'source'      => $l['source'],
				'detected_at' => $now,
			) );
		}
	}

	/**
	 * @param array<string,mixed> $before
	 * @param array<string,mixed> $after
	 */
	private static function differs( array $before, array $after, string $old_status ): bool {
		return $before['name'] !== $after['name']
			|| $old_status !== $after['status']
			|| $before['settings_hash'] !== $after['settings_hash']
			|| self::fields_hash( (array) $before['fields'] ) !== self::fields_hash( (array) $after['fields'] )
			|| $before['locations'] !== $after['locations'];
	}
}
