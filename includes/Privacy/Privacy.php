<?php
namespace InquiryWarden\Privacy;

use InquiryWarden\Database\Db;
defined( 'ABSPATH' ) || exit;

/**
 * Privacy layer entry point: applies settings to captured visitor metadata,
 * masks private values on read, and plugs into the WordPress personal-data
 * exporter / eraser tools.
 */
final class Privacy implements \InquiryWarden\Core\Bootable {

	public static function init(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'register_eraser' ) );
		add_action( 'admin_init', array( self::class, 'add_policy_text' ) );
	}

	/**
	 * Reduce raw visitor metadata to what settings allow.
	 *
	 * @param array<string,string> $raw keys: ip, user_agent.
	 * @return array<string,string>
	 */
	public static function filter_meta( array $raw ): array {
		$s   = Settings::get();
		$out = array();
		$ip  = (string) ( $raw['ip'] ?? '' );
		if ( '' !== $ip && 'off' !== $s['ip_mode'] && false !== filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			$out['ip'] = 'anonymized' === $s['ip_mode'] ? wp_privacy_anonymize_ip( $ip ) : $ip;
		}
		if ( $s['store_user_agent'] && ! empty( $raw['user_agent'] ) ) {
			$out['user_agent'] = substr( sanitize_text_field( $raw['user_agent'] ), 0, 255 );
		}
		return $out;
	}

	/**
	 * Mask a private value for display, unless viewer may see private fields.
	 */
	public static function display_value( string $class, $value, ?int $user_id = null ) {
		if ( FieldClassifier::PRIVATE !== $class || ! Settings::get()['mask_private'] ) {
			return $value;
		}
		if ( \InquiryWarden\Permissions\Caps::can( \InquiryWarden\Permissions\Caps::VIEW_PRIVATE_FIELDS, $user_id ) ) {
			return $value;
		}
		return is_scalar( $value ) ? self::mask( (string) $value ) : '[hidden]';
	}

	public static function mask( string $v ): string {
		$len = mb_strlen( $v );
		if ( $len <= 2 ) {
			return str_repeat( '•', $len );
		}
		if ( false !== strpos( $v, '@' ) ) {
			list( $local, $domain ) = explode( '@', $v, 2 );
			return mb_substr( $local, 0, 1 ) . str_repeat( '•', max( 1, mb_strlen( $local ) - 1 ) ) . '@' . $domain;
		}
		return mb_substr( $v, 0, 1 ) . str_repeat( '•', $len - 2 ) . mb_substr( $v, -1 );
	}

	/** @param array<string,mixed> $exporters */
	public static function register_exporter( array $exporters ): array {
		$exporters['inquiry-warden'] = array(
			'exporter_friendly_name' => __( 'Inquiry Warden submissions', 'inquiry-warden' ),
			'callback'               => array( self::class, 'export_personal_data' ),
		);
		return $exporters;
	}

	/** @param array<string,mixed> $erasers */
	public static function register_eraser( array $erasers ): array {
		$erasers['inquiry-warden'] = array(
			'eraser_friendly_name' => __( 'Inquiry Warden submissions', 'inquiry-warden' ),
			'callback'             => array( self::class, 'erase_personal_data' ),
		);
		return $erasers;
	}

	private const PAGE = 50;

	/**
	 * @return array{data: array<int,array<string,mixed>>, done: bool}
	 */
	public static function export_personal_data( string $email, int $page = 1 ): array {
		$offset = ( max( 1, $page ) - 1 ) * self::PAGE;

		$rows = Db::results( 'SELECT s.id, s.builder, s.fields_json, s.submitted_at FROM {submissions} s INNER JOIN {submission_search} x ON x.submission_id = s.id WHERE x.email = %s ORDER BY s.id ASC LIMIT %d OFFSET %d', array( $email, self::PAGE, $offset ) );

		$data = array();
		foreach ( $rows as $row ) {
			$items = array(
				array(
					'name' => __( 'Form builder', 'inquiry-warden' ),
					'value' => $row->builder,
				),
				array(
					'name' => __( 'Submitted at (UTC)', 'inquiry-warden' ),
					'value' => $row->submitted_at,
				),
			);
			foreach ( (array) json_decode( (string) $row->fields_json, true ) as $f ) {
				$items[] = array(
					'name'  => (string) ( $f['label'] ?? $f['key'] ?? '' ),
					'value' => is_array( $f['value'] ?? null ) ? implode( ', ', $f['value'] ) : (string) ( $f['value'] ?? '' ),
				);
			}
			$data[] = array(
				'group_id'    => 'inquiry-warden-submissions',
				'group_label' => __( 'Form submissions', 'inquiry-warden' ),
				'item_id'     => 'inqw-submission-' . (int) $row->id,
				'data'        => $items,
			);
		}
		return array(
			'data' => $data,
			'done' => count( $rows ) < self::PAGE,
		);
	}

	/**
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public static function erase_personal_data( string $email, int $page = 1 ): array {
		$ids    = Db::col( 'SELECT submission_id FROM {submission_search} WHERE email = %s LIMIT %d', array( $email, self::PAGE ) );
		foreach ( $ids as $id ) {
			\InquiryWarden\Privacy\Eraser::delete_submission( (int) $id );
		}
		return array(
			'items_removed'  => ! empty( $ids ),
			'items_retained' => false,
			'messages'       => array(),
			'done'           => count( $ids ) < self::PAGE,
		);
	}

	public static function add_policy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text  = '<h2>' . esc_html__( 'Inquiry Warden', 'inquiry-warden' ) . '</h2>';
		$text .= '<p>' . esc_html__( 'This site stores a local copy of form submissions in its own database so that inquiries are not lost. Visitor IP address and browser details are not stored unless the site administrator enables it. No data is sent to an external service unless the administrator connects the optional cloud service and enables data sync.', 'inquiry-warden' ) . '</p>';
		$text .= '<p>' . esc_html__( 'If the administrator turns on conversion tracking, pages that contain a monitored form count how often the form is shown. Only a number per form and day is stored in this site\'s own database. No cookie is set, and no IP address, browser details, page address or visitor identifier is stored; a short-lived one-way hash in a temporary cache prevents counting the same visitor repeatedly for 30 minutes. Browsers that send Do Not Track or Global Privacy Control are not counted. Nothing is sent to an external service.', 'inquiry-warden' ) . '</p>';
		wp_add_privacy_policy_content( 'Inquiry Warden', wp_kses_post( $text ) );
	}
}
