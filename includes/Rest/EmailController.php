<?php
namespace InquiryWarden\Rest;

use InquiryWarden\Database\Db;
use InquiryWarden\Email\ConfigCheck;
use InquiryWarden\Permissions\Caps;

defined( 'ABSPATH' ) || exit;

/**
 * GET /forms/{id}/email-config: static check of the notification email settings (Feature 30).
 */
final class EmailController extends BaseController {

	public function register_routes(): void {
		register_rest_route( self::NAMESPACE, '/forms/(?P<id>\d+)/email-config', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'get' ),
			'permission_callback' => array( $this, 'can_view_monitoring' ),
		) );
		register_rest_route( self::NAMESPACE, '/forms/(?P<id>\d+)/mail-events', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'events' ),
			'permission_callback' => array( $this, 'can_view_monitoring' ),
			'args'                => array(
				'page'     => array(
					'type' => 'integer',
					'default' => 1,
					'minimum' => 1,
				),
				'per_page' => array(
					'type' => 'integer',
					'default' => 10,
					'minimum' => 1,
					'maximum' => 100,
				),
			),
		) );
		register_rest_route( self::NAMESPACE, '/forms/(?P<id>\d+)/mail-status', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'status' ),
			'permission_callback' => array( $this, 'can_view_monitoring' ),
		) );
		register_rest_route( self::NAMESPACE, '/submissions/(?P<id>\d+)/delivery-timeline', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => static function ( \WP_REST_Request $r ) {
				$t = \InquiryWarden\Email\Timeline::for_submission( (int) $r['id'] );
				return $t ? rest_ensure_response( $t ) : new \WP_Error( 'inqw_not_found', __( 'Submission not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
			},
			'permission_callback' => array( $this, 'can_view_submissions' ),
		) );
		register_rest_route( self::NAMESPACE, '/mail-dns', array(
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => static function ( \WP_REST_Request $r ) {
					$d   = (string) ( $r['domain'] ?? '' );
					$res = \InquiryWarden\Email\DnsCheck::run( '' === trim( $d ) ? \InquiryWarden\Email\DnsCheck::default_domain() : $d, get_current_user_id() );
					return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
				},
				'permission_callback' => array( $this, 'can_manage_monitoring' ),
				'args'                => array(
					'domain' => array(
						'type' => 'string',
						'maxLength' => 253,
					),
				),
			),
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => static fn() => rest_ensure_response( get_option( \InquiryWarden\Email\DnsCheck::OPTION, null ) ?: null ),
				'permission_callback' => array( $this, 'can_view_monitoring' ),
			),
		) );
		register_rest_route( self::NAMESPACE, '/reports/email', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => static fn( \WP_REST_Request $r ) => rest_ensure_response( array_merge( \InquiryWarden\Email\Report::build( (int) $r['days'] ), array( 'csv_url' => \InquiryWarden\Email\Report::csv_url( (int) $r['days'] ) ) ) ),
			'permission_callback' => array( $this, 'can_view_monitoring' ),
			'args'                => array(
				'days' => array(
					'type' => 'integer',
					'default' => 30,
					'enum' => \InquiryWarden\Email\Report::PERIODS,
				),
			),
		) );
		register_rest_route( self::NAMESPACE, '/mail-setup', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => static fn() => rest_ensure_response( \InquiryWarden\Email\SmtpCompat::report() ),
			'permission_callback' => array( $this, 'can_view_monitoring' ),
		) );
		register_rest_route( self::NAMESPACE, '/mail-test', array(
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'mail_send' ),
				'permission_callback' => array( $this, 'can_manage_monitoring' ),
				'args'                => array(
					'recipient' => array(
						'type' => 'string',
						'maxLength' => 190,
					),
				),
			),
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => static fn() => rest_ensure_response( \InquiryWarden\Email\MailTest::recent( 10 ) ),
				'permission_callback' => array( $this, 'can_view_monitoring' ),
			),
		) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function status( \WP_REST_Request $request ) {
		if ( ! Db::var( 'SELECT id FROM {forms} WHERE id = %d', array( (int) $request['id'] ) ) ) {
			return new \WP_Error( 'inqw_not_found', __( 'Form not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( \InquiryWarden\Email\FailureDetector::analyse( (int) $request['id'] ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function events( \WP_REST_Request $request ) {
		if ( ! Db::var( 'SELECT id FROM {forms} WHERE id = %d', array( (int) $request['id'] ) ) ) {
			return new \WP_Error( 'inqw_not_found', __( 'Form not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( \InquiryWarden\Email\Handoff::for_form( (int) $request['id'], (int) $request['page'], (int) $request['per_page'] ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function mail_send( \WP_REST_Request $request ) {
		$to  = (string) ( $request['recipient'] ?? '' );
		if ( '' === trim( $to ) ) {
			$user = wp_get_current_user();
			$to   = (string) $user->user_email;
		}
		$res = \InquiryWarden\Email\MailTest::send( $to, get_current_user_id() );
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function get( \WP_REST_Request $request ) {
		$res = ConfigCheck::run( (int) $request['id'] );
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}
}
