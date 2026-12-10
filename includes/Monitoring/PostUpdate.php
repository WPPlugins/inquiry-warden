<?php
namespace InquiryWarden\Monitoring;

use InquiryWarden\Database\Db;
use InquiryWarden\Logging\Logger;
use InquiryWarden\Queue\Queue;
use InquiryWarden\Testing\Runner;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 26: retest active forms after WordPress core, plugin or theme changes.
 * Hooks only read metadata and queue jobs; nothing here can break an update.
 */
final class PostUpdate implements \InquiryWarden\Core\Bootable {

	public const OPTION    = 'inqw_post_update_tests';
	public const JOB_EVENT = 'post_update_event';
	public const JOB_FORM  = 'post_update_form';
	public const MAX_FORMS = 50;
	public const STAGGER   = 20;
	public const WINDOW    = 600;

	public static function init(): void {
		add_action( 'upgrader_process_complete', array( self::class, 'on_upgrade' ), 20, 2 );
		add_action( 'activated_plugin', static fn( $p ) => self::record( 'plugin_activated', (string) $p ), 20 );
		add_action( 'deactivated_plugin', static fn( $p ) => self::record( 'plugin_deactivated', (string) $p ), 20 );
		add_action( 'switch_theme', static fn( $name ) => self::record( 'theme_switched', (string) $name ), 20 );
		Queue::register_handler( self::JOB_EVENT, array( self::class, 'handle_event' ) );
		Queue::register_handler( self::JOB_FORM, array( self::class, 'handle_form' ) );
	}

	public static function enabled(): bool {
		return (bool) apply_filters( 'inqw_post_update_tests_enabled', (bool) get_option( self::OPTION, 1 ) );
	}

	/**
	 * @param mixed               $upgrader
	 * @param array<string,mixed> $data
	 */
	public static function on_upgrade( $upgrader, $data ): void {
		try {
			$type   = (string) ( $data['type'] ?? '' );
			$action = (string) ( $data['action'] ?? '' );
			if ( ! in_array( $action, array( 'update', 'install' ), true ) ) {
				return;
			}
			if ( 'core' === $type ) {
				self::record( 'core_update', 'WordPress', (string) get_bloginfo( 'version' ) );
			} elseif ( 'plugin' === $type ) {
				$items = ! empty( $data['plugins'] ) ? (array) $data['plugins'] : ( ! empty( $data['plugin'] ) ? array( $data['plugin'] ) : array() );
				foreach ( $items as $p ) {
					self::record( 'plugin_' . $action, (string) $p );
				}
			} elseif ( 'theme' === $type ) {
				$items = ! empty( $data['themes'] ) ? (array) $data['themes'] : ( ! empty( $data['theme'] ) ? array( $data['theme'] ) : array() );
				foreach ( $items as $t ) {
					self::record( 'theme_' . $action, (string) $t );
				}
			}
		} catch ( \Throwable $e ) {
			Logger::error( 'Post-update hook failed: ' . $e->getMessage(), array(), 'integration', 'post_update' );
		}
	}

	/** Queue the follow-up for one change. Returns the job id (0 when disabled). */
	public static function record( string $kind, string $subject, string $version = '' ): int {
		try {
			if ( ! self::enabled() ) {
				return 0;
			}
			$name = $subject;
			if ( 0 === strpos( $kind, 'plugin_' ) ) {
				$file = WP_PLUGIN_DIR . '/' . $subject;
				if ( is_readable( $file ) ) {
					if ( ! function_exists( 'get_plugin_data' ) ) {
						require_once ABSPATH . 'wp-admin/includes/plugin.php';
					}
					$d       = get_plugin_data( $file, false, false );
					$name    = $d['Name'] ?: $subject;
					$version = $d['Version'] ?: $version;
				}
			} elseif ( 0 === strpos( $kind, 'theme_' ) && 'theme_switched' !== $kind ) {
				$t = wp_get_theme( $subject );
				if ( $t->exists() ) {
					$name    = (string) $t->get( 'Name' );
					$version = (string) $t->get( 'Version' );
				}
			}
			$trigger = array(
				'kind'    => $kind,
				'name'    => mb_substr( sanitize_text_field( $name ), 0, 120 ),
				'version' => mb_substr( sanitize_text_field( $version ), 0, 40 ),
				'at'      => gmdate( 'Y-m-d\TH:i:s\Z' ),
			);
			$key = 'pu_' . sha1( $kind . '|' . $subject . '|' . $version . '|' . (string) floor( time() / self::WINDOW ) );
			return Queue::enqueue( self::JOB_EVENT, array(
				'trigger' => $trigger,
				'key' => $key,
			), $key, 0, 3 );
		} catch ( \Throwable $e ) {
			Logger::error( 'Post-update record failed: ' . $e->getMessage(), array( 'kind' => $kind ), 'integration', 'post_update' );
			return 0;
		}
	}

	public static function label( array $t ): string {
		$names = array(
			'core_update'        => __( 'WordPress updated', 'inquiry-warden' ),
			'plugin_update'      => __( 'Plugin updated', 'inquiry-warden' ),
			'plugin_install'     => __( 'Plugin installed', 'inquiry-warden' ),
			'plugin_activated'   => __( 'Plugin activated', 'inquiry-warden' ),
			'plugin_deactivated' => __( 'Plugin deactivated', 'inquiry-warden' ),
			'theme_update'       => __( 'Theme updated', 'inquiry-warden' ),
			'theme_install'      => __( 'Theme installed', 'inquiry-warden' ),
			'theme_switched'     => __( 'Theme switched', 'inquiry-warden' ),
		);
		return trim( ( $names[ $t['kind'] ?? '' ] ?? __( 'Change', 'inquiry-warden' ) ) . ': ' . ( $t['name'] ?? '' ) . ' ' . ( $t['version'] ?? '' ) );
	}

	/** @param array<string,mixed> $payload */
	public static function handle_event( array $payload ): void {
		if ( ! self::enabled() ) {
			return;
		}
		$trigger = (array) ( $payload['trigger'] ?? array() );
		$key     = (string) ( $payload['key'] ?? '' );
		$ids     = Db::col( "SELECT id FROM {forms} WHERE status = 'active' ORDER BY id ASC LIMIT %d", array( (int) self::MAX_FORMS ) );
		foreach ( $ids as $i => $id ) {
			Queue::enqueue( self::JOB_FORM, array(
				'form_id' => (int) $id,
				'trigger' => $trigger,
			), $key . '_f' . (int) $id, $i * self::STAGGER, 3 );
		}
	}

	/** @param array<string,mixed> $payload */
	public static function handle_form( array $payload ): void {
		$id = (int) ( $payload['form_id'] ?? 0 );
		$t  = (array) ( $payload['trigger'] ?? array() );
		$t['label'] = self::label( $t );
		$run = Runner::run_basic( $id, 'post_update', null, null, $t );
		if ( is_wp_error( $run ) ) {
			Logger::warning( 'Post-update test could not run: ' . $run->get_error_message(), array( 'form_id' => $id ), 'integration', 'post_update', $id );
		}
	}
}
