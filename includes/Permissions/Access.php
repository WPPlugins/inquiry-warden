<?php
namespace InquiryWarden\Permissions;

use InquiryWarden\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 67: which WordPress role may use which part of the plugin. Only plugin capabilities are ever touched.
 */
final class Access {

	public const OPT_LOG = 'inqw_access_log';

	/** @return array<string,array{label:string,description:string,sensitive:bool,requires:string[]}> */
	public static function capabilities(): array {
		return array(
			Caps::VIEW_SUBMISSIONS    => array(
				'label' => __( 'View submissions', 'inquiry-warden' ),
				'description' => __( 'Read the inbox and the analytics of submissions.', 'inquiry-warden' ),
				'sensitive' => false,
				'requires' => array(),
			),
			Caps::MANAGE_SUBMISSIONS  => array(
				'label' => __( 'Manage submissions', 'inquiry-warden' ),
				'description' => __( 'Change status, star, archive, resend and recover submissions.', 'inquiry-warden' ),
				'sensitive' => false,
				'requires' => array( Caps::VIEW_SUBMISSIONS ),
			),
			Caps::ADD_NOTES           => array(
				'label' => __( 'Add notes', 'inquiry-warden' ),
				'description' => __( 'Write internal notes on submissions.', 'inquiry-warden' ),
				'sensitive' => false,
				'requires' => array( Caps::VIEW_SUBMISSIONS ),
			),
			Caps::EXPORT              => array(
				'label' => __( 'Export data', 'inquiry-warden' ),
				'description' => __( 'Download submissions as files.', 'inquiry-warden' ),
				'sensitive' => true,
				'requires' => array( Caps::VIEW_SUBMISSIONS ),
			),
			Caps::IMPORT              => array(
				'label' => __( 'Import data', 'inquiry-warden' ),
				'description' => __( 'Load submissions from a file.', 'inquiry-warden' ),
				'sensitive' => true,
				'requires' => array( Caps::MANAGE_SUBMISSIONS ),
			),
			Caps::DELETE_DATA         => array(
				'label' => __( 'Delete data', 'inquiry-warden' ),
				'description' => __( 'Permanently delete submissions and attachments.', 'inquiry-warden' ),
				'sensitive' => true,
				'requires' => array( Caps::MANAGE_SUBMISSIONS ),
			),
			Caps::VIEW_PRIVATE_FIELDS => array(
				'label' => __( 'See private fields', 'inquiry-warden' ),
				'description' => __( 'See fields classified as private (passwords, ID numbers) and download attachments.', 'inquiry-warden' ),
				'sensitive' => true,
				'requires' => array( Caps::VIEW_SUBMISSIONS ),
			),
			Caps::VIEW_MONITORING     => array(
				'label' => __( 'View monitoring', 'inquiry-warden' ),
				'description' => __( 'See forms, tests, alerts, analytics, reports and the troubleshooting guide.', 'inquiry-warden' ),
				'sensitive' => false,
				'requires' => array(),
			),
			Caps::MANAGE_MONITORING   => array(
				'label' => __( 'Manage monitoring', 'inquiry-warden' ),
				'description' => __( 'Run tests, acknowledge and assign alerts, change form monitoring.', 'inquiry-warden' ),
				'sensitive' => false,
				'requires' => array( Caps::VIEW_MONITORING ),
			),
			Caps::VIEW_LOGS           => array(
				'label' => __( 'View logs', 'inquiry-warden' ),
				'description' => __( 'Read the plugin log and download diagnostic reports.', 'inquiry-warden' ),
				'sensitive' => false,
				'requires' => array(),
			),
			Caps::MANAGE_SETTINGS     => array(
				'label' => __( 'Manage settings', 'inquiry-warden' ),
				'description' => __( 'Change every plugin setting, including who has access.', 'inquiry-warden' ),
				'sensitive' => true,
				'requires' => array(),
			),
		);
	}

	/** @return string[] defaults of a role */
	public static function defaults( string $role ): array {
		return array_values( array_intersect( Caps::all(), (array) ( Caps::default_role_caps()[ $role ] ?? array() ) ) );
	}

	/** @return string[] */
	public static function granted( \WP_Role $role ): array {
		return array_values( array_filter( Caps::all(), static fn( $c ) => $role->has_cap( $c ) ) );
	}

	/** @return array<string,mixed> */
	public static function overview(): array {
		$caps  = array();
		foreach ( self::capabilities() as $key => $m ) {
			$caps[] = array( 'key' => $key ) + $m;
		}
		$roles = array();
		foreach ( wp_roles()->role_objects as $slug => $role ) {
			$g       = self::granted( $role );
			$d       = self::defaults( (string) $slug );
			$roles[] = array(
				'role'         => (string) $slug,
				'name'         => translate_user_role( (string) wp_roles()->role_names[ $slug ] ),
				'capabilities' => 'administrator' === $slug ? Caps::all() : $g,
				'is_admin'     => 'administrator' === $slug,
				'is_default'   => 'administrator' === $slug || ( array() === array_merge( array_diff( $g, $d ), array_diff( $d, $g ) ) ),
			);
		}
		usort( $roles, static fn( $a, $b ) => ( $b['is_admin'] <=> $a['is_admin'] ) ?: strcmp( $a['name'], $b['name'] ) );
		return array(
			'capabilities' => $caps,
			'roles' => $roles,
			'log' => array_values( (array) get_option( self::OPT_LOG, array() ) ),
		);
	}

	/**
	 * @param mixed $caps requested capability list
	 * @return string[]|\WP_Error normalised, valid list
	 */
	public static function validate( $caps ) {
		if ( ! is_array( $caps ) ) {
			return new \WP_Error( 'inqw_bad_caps', __( 'Send a list of capabilities.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		$known = self::capabilities();
		$set   = array();
		foreach ( $caps as $c ) {
			if ( ! is_string( $c ) || ! isset( $known[ $c ] ) ) {
				return new \WP_Error( 'inqw_unknown_cap', __( 'Unknown capability.', 'inquiry-warden' ), array( 'status' => 400 ) );
			}
			$set[ $c ] = true;
		}
		foreach ( array_keys( $set ) as $c ) {
			foreach ( $known[ $c ]['requires'] as $need ) {
				if ( ! isset( $set[ $need ] ) ) {
					return new \WP_Error( 'inqw_missing_requirement', sprintf( /* translators: 1: capability, 2: required capability */ __( '"%1$s" also needs "%2$s".', 'inquiry-warden' ), $known[ $c ]['label'], $known[ $need ]['label'] ), array( 'status' => 400 ) );
				}
			}
		}
		return array_values( array_intersect( Caps::all(), array_keys( $set ) ) );
	}

	/**
	 * @param mixed $caps
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function save( string $role_name, $caps, int $actor_id ) {
		$role = get_role( $role_name );
		if ( ! $role ) {
			return new \WP_Error( 'inqw_not_found', __( 'Role not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		if ( 'administrator' === $role_name ) {
			return new \WP_Error( 'inqw_admin_fixed', __( 'The administrator role always has full access and cannot be changed.', 'inquiry-warden' ), array( 'status' => 403 ) );
		}
		$new = self::validate( $caps );
		if ( is_wp_error( $new ) ) {
			return $new;
		}
		$actor = get_userdata( $actor_id );
		if ( $actor && in_array( $role_name, (array) $actor->roles, true ) && ! in_array( Caps::MANAGE_SETTINGS, $new, true ) && ! in_array( 'administrator', (array) $actor->roles, true ) ) {
			return new \WP_Error( 'inqw_self_lockout', __( 'You belong to this role; removing "Manage settings" would lock you out.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		$old     = self::granted( $role );
		$added   = array_values( array_diff( $new, $old ) );
		$removed = array_values( array_diff( $old, $new ) );
		foreach ( $removed as $c ) {
			$role->remove_cap( $c );
		}
		foreach ( $added as $c ) {
			$role->add_cap( $c );
		}
		if ( $added || $removed ) {
			self::log( $actor_id, $role_name, $added, $removed );
		}
		return self::overview();
	}

	/** @return array<string,mixed>|\WP_Error */
	public static function reset( string $role_name, int $actor_id ) {
		if ( ! get_role( $role_name ) ) {
			return new \WP_Error( 'inqw_not_found', __( 'Role not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		return self::save( $role_name, self::defaults( $role_name ), $actor_id );
	}

	/** @param string[] $added @param string[] $removed */
	private static function log( int $actor_id, string $role, array $added, array $removed ): void {
		$u   = get_userdata( $actor_id );
		$log = (array) get_option( self::OPT_LOG, array() );
		array_unshift( $log, array(
			'at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'user' => $u ? $u->display_name : '',
			'role' => $role,
			'added' => $added,
			'removed' => $removed,
		) );
		update_option( self::OPT_LOG, array_slice( $log, 0, 20 ), false );
		Logger::info( sprintf( 'Access changed for role %s: +%d, -%d', $role, count( $added ), count( $removed ) ), array( 'role' => $role ), 'integration', 'access' );
	}
}
