<?php
namespace InquiryWarden\Cloud;

use InquiryWarden\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Verifies the HMAC signature headers of a request that comes from the paired
 * cloud service or worker (see Signature). Used by routes that are public in
 * the WordPress sense but authenticated by the signature.
 */
final class RequestAuth {

	/** @return true|\WP_Error */
	public static function check( \WP_REST_Request $request ) {
		$deny = new \WP_Error( 'inqw_bad_signature', __( 'Signature check failed.', 'inquiry-warden' ), array( 'status' => 401 ) );
		if ( ! Connection::is_connected() ) {
			return $deny;
		}
		$site = (string) $request->get_header( 'x-inqw-site' );
		if ( ! hash_equals( Connection::site_id(), $site ) ) {
			return $deny;
		}
		$result = Signature::verify(
			(string) Connection::token(),
			$request->get_method(),
			'/wp-json' . $request->get_route(),
			(string) $request->get_body(),
			(int) $request->get_header( 'x-inqw-timestamp' ),
			(string) $request->get_header( 'x-inqw-nonce' ),
			(string) $request->get_header( 'x-inqw-signature' )
		);
		if ( true !== $result ) {
			Logger::warning( 'Signed request rejected: ' . $result, array( 'route' => $request->get_route() ), 'cloud', 'request_auth' );
			return $deny;
		}
		return true;
	}
}
