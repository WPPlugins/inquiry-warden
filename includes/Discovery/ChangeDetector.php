<?php
namespace InquiryWarden\Discovery;

use InquiryWarden\Database\Db;
use InquiryWarden\Events\EventBus;
use InquiryWarden\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 4: compares the stored form snapshot with the freshly discovered one
 * and records each important change in {prefix}inqw_form_changes.
 *
 * - The first discovery of a form is a baseline: no change rows.
 * - Field order is not a change.
 * - Settings are compared by hash only (values are never stored), so the
 *   change row cannot say *which* setting changed.
 * - `affects_monitoring` = 1 means "may affect an existing monitoring test";
 *   it is a hint, never a claim that a test is broken.
 */
final class ChangeDetector {

	public static function init(): void {
		EventBus::listen( 'form.updated', array( self::class, 'on_updated' ) );
		EventBus::listen( 'form.deleted', array( self::class, 'on_deleted' ) );
	}

	/**
	 * @param array<string,mixed> $payload
	 */
	public static function on_updated( array $payload ): void {
		$form_id = (int) $payload['form_id'];
		$before  = (array) $payload['before'];
		$after   = (array) $payload['after'];

		// Status / lifecycle.
		if ( $before['status'] !== $after['status'] ) {
			if ( 'deleted' === $before['status'] ) {
				self::record( $form_id, 'form_restored', array( 'to' => $after['status'] ), true );
			} elseif ( 'trashed' === $after['status'] ) {
				self::record( $form_id, 'form_trashed', array( 'from' => $before['status'] ), true );
			} elseif ( 'trashed' === $before['status'] ) {
				self::record( $form_id, 'form_restored', array( 'to' => $after['status'] ), true );
			} else {
				self::record( $form_id, 'status_changed', array(
					'from' => $before['status'],
					'to' => $after['status'],
				), 'active' === $before['status'] || 'active' === $after['status'] );
			}
		}

		if ( $before['name'] !== $after['name'] ) {
			self::record( $form_id, 'form_renamed', array(
				'from' => $before['name'],
				'to' => $after['name'],
			), false );
		}

		// Fields.
		if ( ! empty( $before['fields_valid'] ) ) {
			$old = self::index_fields( (array) $before['fields'] );
			$new = self::index_fields( (array) $after['fields'] );
			foreach ( $new as $key => $f ) {
				if ( ! isset( $old[ $key ] ) ) {
					self::record( $form_id, 'field_added', array(
						'key' => $key,
						'type' => $f['type'],
						'required' => $f['required'],
					), true );
					continue;
				}
				if ( $old[ $key ]['type'] !== $f['type'] ) {
					self::record( $form_id, 'field_type_changed', array(
						'key' => $key,
						'from' => $old[ $key ]['type'],
						'to' => $f['type'],
					), true );
				}
				if ( $old[ $key ]['required'] !== $f['required'] ) {
					self::record( $form_id, 'required_changed', array(
						'key' => $key,
						'from' => $old[ $key ]['required'],
						'to' => $f['required'],
					), true );
				}
			}
			foreach ( $old as $key => $f ) {
				if ( ! isset( $new[ $key ] ) ) {
					self::record( $form_id, 'field_removed', array(
						'key' => $key,
						'type' => $f['type'],
					), true );
				}
			}
		} else {
			Logger::warning( 'Stored field snapshot unreadable; field changes skipped for this scan', array( 'form_id' => $form_id ), 'integration', 'change_detector', $form_id );
		}

		if ( (string) $before['settings_hash'] !== (string) $after['settings_hash'] && '' !== (string) $before['settings_hash'] ) {
			self::record( $form_id, 'settings_changed', array(), true );
		}

		// Locations (by URL).
		$old_urls = array_column( (array) $before['locations'], 'url' );
		$new_urls = array_column( (array) $after['locations'], 'url' );
		foreach ( array_diff( $new_urls, $old_urls ) as $url ) {
			self::record( $form_id, 'location_added', array( 'url' => $url ), true );
		}
		foreach ( array_diff( $old_urls, $new_urls ) as $url ) {
			self::record( $form_id, 'location_removed', array( 'url' => $url ), true );
		}
	}

	/**
	 * @param array<string,mixed> $payload
	 */
	public static function on_deleted( array $payload ): void {
		self::record( (int) $payload['form_id'], 'form_deleted', array( 'previous_status' => (string) ( $payload['previous_status'] ?? '' ) ), true );
	}

	/**
	 * @param array<int,array<string,mixed>> $fields
	 * @return array<string,array{type:string,required:bool}>
	 */
	private static function index_fields( array $fields ): array {
		$out = array();
		foreach ( $fields as $f ) {
			$out[ (string) ( $f['key'] ?? '' ) ] = array(
				'type'     => (string) ( $f['type'] ?? '' ),
				'required' => ! empty( $f['required'] ),
			);
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $detail
	 */
	private static function record( int $form_id, string $type, array $detail, bool $affects ): void {
		Db::insert( 'form_changes', array(
			'form_id'            => $form_id,
			'change_type'        => $type,
			'detail_json'        => $detail ? wp_json_encode( $detail ) : null,
			'affects_monitoring' => $affects ? 1 : 0,
			'created_at'         => gmdate( 'Y-m-d H:i:s' ),
		) );
		EventBus::emit( 'form.changed', array(
			'form_id' => $form_id,
			'type' => $type,
			'detail' => $detail,
			'affects_monitoring' => $affects,
		) );
	}

	/**
	 * Human-readable, translatable summary (plain text; never HTML).
	 *
	 * @param array<string,mixed> $d
	 */
	public static function describe( string $type, array $d ): string {
		$v = static fn( string $k ) => isset( $d[ $k ] ) ? (string) ( is_bool( $d[ $k ] ) ? ( $d[ $k ] ? 'yes' : 'no' ) : $d[ $k ] ) : '';
		switch ( $type ) {
			case 'form_renamed':
				/* translators: 1: old name, 2: new name */
				return sprintf( __( 'Form renamed from "%1$s" to "%2$s".', 'inquiry-warden' ), $v( 'from' ), $v( 'to' ) );
			case 'form_trashed':
				return __( 'Form moved to the trash.', 'inquiry-warden' );
			case 'form_restored':
				return __( 'Form restored.', 'inquiry-warden' );
			case 'form_deleted':
				return __( 'Form was deleted in the form builder.', 'inquiry-warden' );
			case 'status_changed':
				/* translators: 1: old status, 2: new status */
				return sprintf( __( 'Form status changed from %1$s to %2$s.', 'inquiry-warden' ), $v( 'from' ), $v( 'to' ) );
			case 'field_added':
				/* translators: 1: field key, 2: field type */
				return sprintf( __( 'Field "%1$s" (%2$s) was added.', 'inquiry-warden' ), $v( 'key' ), $v( 'type' ) );
			case 'field_removed':
				/* translators: 1: field key, 2: field type */
				return sprintf( __( 'Field "%1$s" (%2$s) was removed.', 'inquiry-warden' ), $v( 'key' ), $v( 'type' ) );
			case 'field_type_changed':
				/* translators: 1: field key, 2: old type, 3: new type */
				return sprintf( __( 'Field "%1$s" changed type from %2$s to %3$s.', 'inquiry-warden' ), $v( 'key' ), $v( 'from' ), $v( 'to' ) );
			case 'required_changed':
				/* translators: 1: field key, 2: yes/no old, 3: yes/no new */
				return sprintf( __( 'Field "%1$s" required changed from %2$s to %3$s.', 'inquiry-warden' ), $v( 'key' ), $v( 'from' ), $v( 'to' ) );
			case 'settings_changed':
				return __( 'Form settings changed (the specific setting is not tracked).', 'inquiry-warden' );
			case 'location_added':
				/* translators: %s: page address */
				return sprintf( __( 'Form now appears on %s.', 'inquiry-warden' ), $v( 'url' ) );
			case 'location_removed':
				/* translators: %s: page address */
				return sprintf( __( 'Form no longer appears on %s.', 'inquiry-warden' ), $v( 'url' ) );
		}
		return $type;
	}
}
