<?php
namespace InquiryWarden\Permissions;

defined( 'ABSPATH' ) || exit;

/**
 * Capability map (F5). Custom caps are granted to roles on activation.
 * Administrators get everything; other roles are opt-in via role editors
 * or the `inqw_role_caps` filter. Unknown capabilities are always denied.
 */
final class Caps {

	public const VIEW_SUBMISSIONS   = 'inqw_view_submissions';
	public const MANAGE_SUBMISSIONS = 'inqw_manage_submissions';
	public const ADD_NOTES          = 'inqw_add_notes';
	public const EXPORT             = 'inqw_export_data';
	public const IMPORT             = 'inqw_import_data';
	public const DELETE_DATA        = 'inqw_delete_data';
	public const VIEW_PRIVATE_FIELDS = 'inqw_view_private_fields';
	public const VIEW_MONITORING    = 'inqw_view_monitoring';
	public const MANAGE_MONITORING  = 'inqw_manage_monitoring';
	public const VIEW_LOGS          = 'inqw_view_logs';
	public const MANAGE_SETTINGS    = 'inqw_manage_settings';

	/** @return string[] */
	public static function all(): array {
		return array(
			self::VIEW_SUBMISSIONS,
			self::MANAGE_SUBMISSIONS,
			self::ADD_NOTES,
			self::EXPORT,
			self::IMPORT,
			self::DELETE_DATA,
			self::VIEW_PRIVATE_FIELDS,
			self::VIEW_MONITORING,
			self::MANAGE_MONITORING,
			self::VIEW_LOGS,
			self::MANAGE_SETTINGS,
		);
	}

	/**
	 * Default grants per role.
	 *
	 * @return array<string,string[]>
	 */
	public static function default_role_caps(): array {
		$map = array(
			'administrator' => self::all(),
			'editor'        => array( self::VIEW_SUBMISSIONS, self::ADD_NOTES, self::VIEW_MONITORING ),
		);
		return (array) apply_filters( 'inqw_role_caps', $map );
	}

	public static function install(): void {
		foreach ( self::default_role_caps() as $role_name => $caps ) {
			$role = get_role( $role_name );
			if ( ! $role ) {
				continue;
			}
			foreach ( $caps as $cap ) {
				if ( in_array( $cap, self::all(), true ) ) {
					$role->add_cap( $cap );
				}
			}
		}
	}

	/** Remove caps (used on uninstall only, never on deactivate). */
	public static function uninstall(): void {
		foreach ( wp_roles()->role_objects as $role ) {
			foreach ( self::all() as $cap ) {
				$role->remove_cap( $cap );
			}
		}
	}

	/**
	 * Deny-by-default check. Super admins on multisite always pass.
	 */
	public static function can( string $cap, ?int $user_id = null ): bool {
		if ( ! in_array( $cap, self::all(), true ) ) {
			return false;
		}
		return null === $user_id ? current_user_can( $cap ) : user_can( $user_id, $cap );
	}
}
