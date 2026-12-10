<?php
namespace InquiryWarden\Conflicts;

use InquiryWarden\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 79: a short journal of site changes seen through WordPress hooks (read-only, never breaks an update).
 */
final class Journal implements \InquiryWarden\Core\Bootable {

	public const OPT  = 'inqw_change_journal';
	public const KEEP = 200;

	public static function init(): void {
		add_action( 'upgrader_process_complete', array( self::class, 'on_upgrade' ), 30, 2 );
		add_action( 'activated_plugin', static fn( $p ) => self::record( 'plugin_activated', (string) $p ), 30 );
		add_action( 'deactivated_plugin', static fn( $p ) => self::record( 'plugin_deactivated', (string) $p ), 30 );
		add_action( 'switch_theme', static fn( $name ) => self::record( 'theme_switched', (string) $name ), 30 );
		add_action( 'init', array( self::class, 'check_core' ), 45 );
	}

	/** @param mixed $upgrader @param array<string,mixed> $data */
	public static function on_upgrade( $upgrader, $data ): void {
		try {
			$type   = (string) ( $data['type'] ?? '' );
			$action = (string) ( $data['action'] ?? '' );
			if ( ! in_array( $action, array( 'update', 'install' ), true ) ) {
				return;
			}
			if ( 'plugin' === $type ) {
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
			Logger::error( 'Change journal hook failed: ' . $e->getMessage(), array(), 'integration', 'conflicts' );
		}
	}

	/** A changed WordPress version is noticed on load; the first load only stores the baseline. */
	public static function check_core(): void {
		$v    = (string) get_bloginfo( 'version' );
		$seen = get_option( 'inqw_wp_version_seen', null );
		if ( null === $seen ) {
			update_option( 'inqw_wp_version_seen', $v, false );
			return;
		}
		if ( $seen !== $v ) {
			update_option( 'inqw_wp_version_seen', $v, false );
			self::record( 'core_update', 'WordPress', $v );
		}
	}

	public static function record( string $kind, string $subject, string $version = '', ?int $at = null ): void {
		try {
			// Inquiry Warden and its add-on are never the reason a form stopped working; blaming them only misleads.
			if ( 0 === strpos( $kind, 'plugin_' ) && 0 === strpos( $subject, 'inquiry-warden' ) ) {
				return;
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
				} else {
					$name = (string) strtok( $subject, '/' );
				}
			} elseif ( 0 === strpos( $kind, 'theme_' ) && 'theme_switched' !== $kind ) {
				$t = wp_get_theme( $subject );
				if ( $t->exists() ) {
					$name    = (string) $t->get( 'Name' );
					$version = (string) $t->get( 'Version' );
				}
			}
			$at      = $at ?? time();
			$journal = (array) get_option( self::OPT, array() );
			foreach ( array_slice( $journal, 0, 20 ) as $j ) { // Duplicate hook calls within a minute collapse.
				if ( ( $j['kind'] ?? '' ) === $kind && ( $j['subject'] ?? '' ) === $subject && abs( (int) strtotime( (string) $j['at'] ) - $at ) < 60 ) {
					return;
				}
			}
			array_unshift( $journal, array(
				'kind' => $kind,
				'subject' => mb_substr( sanitize_text_field( $subject ), 0, 160 ),
				'name' => mb_substr( sanitize_text_field( $name ), 0, 120 ),
				'version' => mb_substr( sanitize_text_field( $version ), 0, 40 ),
				'at' => gmdate( 'Y-m-d\TH:i:s\Z', $at ),
			) );
			usort( $journal, static fn( $a, $b ) => strcmp( (string) $b['at'], (string) $a['at'] ) );
			update_option( self::OPT, array_slice( $journal, 0, self::KEEP ), false );
		} catch ( \Throwable $e ) {
			Logger::error( 'Change journal write failed: ' . $e->getMessage(), array( 'kind' => $kind ), 'integration', 'conflicts' );
		}
	}

	/** @return array<int,array<string,string>> newest first */
	public static function all( int $limit = self::KEEP ): array {
		return array_slice( array_values( array_filter( (array) get_option( self::OPT, array() ), 'is_array' ) ), 0, max( 1, $limit ) );
	}

	public static function label( string $kind ): string {
		return array(
			'core_update'        => __( 'WordPress updated', 'inquiry-warden' ),
			'plugin_update'      => __( 'Plugin updated', 'inquiry-warden' ),
			'plugin_install'     => __( 'Plugin installed', 'inquiry-warden' ),
			'plugin_activated'   => __( 'Plugin activated', 'inquiry-warden' ),
			'plugin_deactivated' => __( 'Plugin deactivated', 'inquiry-warden' ),
			'theme_update'       => __( 'Theme updated', 'inquiry-warden' ),
			'theme_install'      => __( 'Theme installed', 'inquiry-warden' ),
			'theme_switched'     => __( 'Theme switched', 'inquiry-warden' ),
		)[ $kind ] ?? __( 'Change', 'inquiry-warden' );
	}
}
