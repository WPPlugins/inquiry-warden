<?php
namespace InquiryWarden\Tracking;

use InquiryWarden\Database\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 59: loads the tiny view beacon, only when tracking is on and only on pages that contain a monitored form.
 */
final class Beacon implements \InquiryWarden\Core\Bootable {

	public static function init(): void {
		add_action( 'wp_enqueue_scripts', array( self::class, 'maybe_enqueue' ) );
	}

	/** @return int[] active form ids located on the given post */
	public static function forms_on( int $post_id ): array {
		if ( $post_id < 1 ) {
			return array();
		}
		return array_map( 'intval', (array) Db::col( "SELECT DISTINCT l.form_id FROM {form_locations} l INNER JOIN {forms} f ON f.id = l.form_id WHERE l.post_id = %d AND f.status = 'active' LIMIT 10", array( $post_id ) ) );
	}

	public static function maybe_enqueue(): void {
		if ( ! Views::enabled() || is_admin() || ! is_singular() ) {
			return;
		}
		$forms = self::forms_on( (int) get_queried_object_id() );
		if ( ! $forms ) {
			return;
		}
		wp_enqueue_script( 'inqw-beacon', INQW_URL . 'assets/js/beacon.js', array(), INQW_VERSION, array(
			'in_footer' => true,
			'strategy' => 'defer',
		) );
		wp_add_inline_script( 'inqw-beacon', 'window.INQW_BEACON = ' . wp_json_encode( array(
			'url' => esc_url_raw( rest_url( 'inquiry-warden/v1/track/view' ) ),
			'forms' => $forms,
		) ) . ';', 'before' );
	}
}
