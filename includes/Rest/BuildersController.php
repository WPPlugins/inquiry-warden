<?php
namespace InquiryWarden\Rest;

use InquiryWarden\Adapters\Registry;
use InquiryWarden\Database\Db;
use InquiryWarden\Permissions\Caps;
use InquiryWarden\Support\Catalogue;

defined( 'ABSPATH' ) || exit;

/**
 * GET /builders: supported builders (registered adapters) and detected-but-unsupported ones.
 */
final class BuildersController extends BaseController {

	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/builders',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_builders' ),
				'permission_callback' => array( $this, 'can_view_monitoring' ),
			)
		);
	}

	public function get_builders(): \WP_REST_Response {
		$supported = array();
		foreach ( Registry::all() as $slug => $adapter ) {
			$supported[] = array(
				'slug'         => $slug,
				'label'        => $adapter->label(),
				'available'    => $adapter->is_available(),
				'version'      => $adapter->version(),
				'capabilities' => $adapter->capabilities(),
				'source'       => $adapter->official_source(),
			);
		}

		$catalogue   = Catalogue::builders();
		$unsupported = array();
		foreach ( (array) Db::results( 'SELECT * FROM {unsupported_forms} ORDER BY builder ASC' ) as $r ) {
			$info          = $catalogue[ $r->builder ] ?? null;
			$unavailable   = json_decode( (string) $r->unavailable_json, true );
			$unsupported[] = array(
				'slug'                    => (string) $r->builder,
				'label'                   => $info ? $info['label'] : (string) $r->builder,
				'version'                 => $r->plugin_version,
				'reason'                  => (string) $r->reason,
				'unavailable_capabilities' => is_array( $unavailable ) ? $unavailable : array(),
				'manual_monitoring'       => (bool) $r->manual_monitoring,
				'integration_planned'     => (bool) $r->planned,
				'premium'                 => $info ? (bool) $info['premium'] : false,
				'detected_at'             => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $r->detected_at . ' UTC' ) ),
			);
		}
		return rest_ensure_response( array(
			'supported' => $supported,
			'unsupported' => $unsupported,
		) );
	}
}
