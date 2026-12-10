<?php
namespace InquiryWarden\Alerts;

use InquiryWarden\Permissions\Caps;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 45: default alert owner per form (form id => user id).
 */
final class Owners {

	public const OPTION = 'inqw_alert_owners';

	public static function for_form( int $form_id ): ?int {
		$map = (array) get_option( self::OPTION, array() );
		$uid = (int) ( $map[ $form_id ] ?? 0 );
		return ( $uid && get_userdata( $uid ) && Caps::can( Caps::VIEW_MONITORING, $uid ) ) ? $uid : null;
	}

	/** @return true|\WP_Error */
	public static function set( int $form_id, ?int $user_id ) {
		$map = (array) get_option( self::OPTION, array() );
		if ( null === $user_id ) {
			unset( $map[ $form_id ] );
		} else {
			if ( ! get_userdata( $user_id ) || ! Caps::can( Caps::VIEW_MONITORING, $user_id ) ) {
				return new \WP_Error( 'inqw_bad_user', __( 'Choose a user who is allowed to view monitoring.', 'inquiry-warden' ), array( 'status' => 400 ) );
			}
			$map[ $form_id ] = $user_id;
		}
		update_option( self::OPTION, $map, false );
		return true;
	}

	/** @return array<int,array{id:int,name:string}> */
	public static function assignees(): array {
		$out = array();
		foreach ( get_users( array(
			'number' => 200,
			'orderby' => 'display_name',
			'fields' => array( 'ID', 'display_name' ),
		) ) as $u ) {
			if ( Caps::can( Caps::VIEW_MONITORING, (int) $u->ID ) ) {
				$out[] = array(
					'id' => (int) $u->ID,
					'name' => (string) $u->display_name,
				);
			}
		}
		return $out;
	}
}
