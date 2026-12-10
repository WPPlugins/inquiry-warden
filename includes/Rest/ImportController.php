<?php
namespace InquiryWarden\Rest;

use InquiryWarden\Permissions\Caps;
use InquiryWarden\Submissions\Importer;

defined( 'ABSPATH' ) || exit;

/**
 * POST /import/preview  multipart upload field "file" -> summary + token (nothing is imported)
 * POST /import/commit   body {token} -> inserts the previewed valid rows
 */
final class ImportController extends BaseController {

	public function register_routes(): void {
		register_rest_route( self::NAMESPACE, '/import/preview', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'preview' ),
			'permission_callback' => array( $this, 'can_import' ),
		) );
		register_rest_route( self::NAMESPACE, '/import/commit', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'commit' ),
			'permission_callback' => array( $this, 'can_import' ),
			'args'                => array(
				'token' => array(
					'type' => 'string',
					'required' => true,
					'pattern' => '^[a-f0-9]{32}$',
				),
			),
		) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function preview( \WP_REST_Request $request ) {
		$limited = $this->rate_limit( 'import_preview', 10, 60 );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}
		$files = $request->get_file_params();
		if ( empty( $files['file'] ) ) {
			return new \WP_Error( 'inqw_import_missing', __( 'Choose a file to import.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		$result = Importer::preview( (array) $files['file'] );
		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function commit( \WP_REST_Request $request ) {
		$limited = $this->rate_limit( 'import_commit', 10, 60 );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}
		$result = Importer::commit( (string) $request['token'] );
		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}
}
