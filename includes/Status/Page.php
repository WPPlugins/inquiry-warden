<?php
namespace InquiryWarden\Status;

use InquiryWarden\Analytics\Failures;
use InquiryWarden\Database\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 75: optional public status page (shortcode + JSON). Only states, optional names and times are public.
 */
final class Page implements \InquiryWarden\Core\Bootable {

	public const OPT   = 'inqw_status_page';
	public const CACHE = 'inqw_status_cache';
	public const RANK  = array(
		'operational' => 1,
		'degraded' => 2,
		'outage' => 3,
	);

	public static function init(): void {
		add_shortcode( 'inquiry_warden_status', array( self::class, 'shortcode' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'maybe_style' ) );
	}

	public static function maybe_style(): void {
		if ( self::settings()['enabled'] && is_singular() && has_shortcode( (string) get_post_field( 'post_content', get_queried_object_id() ), 'inquiry_warden_status' ) ) {
			wp_enqueue_style( 'inqw-status', INQW_URL . 'assets/css/status.css', array(), INQW_VERSION );
		}
	}

	/** @return array{enabled:bool,title:string,show_names:bool} */
	public static function settings(): array {
		$o = (array) get_option( self::OPT, array() );
		$t = isset( $o['title'] ) && '' !== trim( (string) $o['title'] ) ? mb_substr( sanitize_text_field( (string) $o['title'] ), 0, 80 ) : __( 'Form status', 'inquiry-warden' );
		return array(
			'enabled' => ! empty( $o['enabled'] ),
			'title' => $t,
			'show_names' => ! empty( $o['show_names'] ),
		);
	}

	/**
	 * @param array<string,mixed> $in
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function save( array $in ) {
		$cur = self::settings();
		$new = array(
			'enabled'    => array_key_exists( 'enabled', $in ) ? $in['enabled'] : $cur['enabled'],
			'title'      => array_key_exists( 'title', $in ) ? $in['title'] : $cur['title'],
			'show_names' => array_key_exists( 'show_names', $in ) ? $in['show_names'] : $cur['show_names'],
		);
		foreach ( array( 'enabled', 'show_names' ) as $b ) {
			if ( ! is_bool( $new[ $b ] ) ) {
				return new \WP_Error( 'inqw_bad_' . $b, __( 'This setting must be true or false.', 'inquiry-warden' ), array( 'status' => 400 ) );
			}
		}
		if ( ! is_string( $new['title'] ) || '' === trim( $new['title'] ) || mb_strlen( trim( $new['title'] ) ) > 80 ) {
			return new \WP_Error( 'inqw_bad_title', __( 'The title needs 1 to 80 characters.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		$new['title'] = sanitize_text_field( $new['title'] );
		update_option( self::OPT, $new, false );
		delete_transient( self::CACHE );
		return self::settings();
	}

	/** @return array<string,mixed> */
	public static function data(): array {
		$c = get_transient( self::CACHE );
		if ( is_array( $c ) ) {
			return $c;
		}
		$s      = self::settings();
		$list   = array();
		$newest = null;
		$rows   = (array) Db::results( "SELECT f.id, f.name, ( SELECT r.status FROM {test_runs} r WHERE r.form_id = f.id AND r.status IN ('passed','warning','failed') ORDER BY r.id DESC LIMIT 1 ) AS st, ( SELECT r.finished_at FROM {test_runs} r WHERE r.form_id = f.id AND r.status IN ('passed','warning','failed') ORDER BY r.id DESC LIMIT 1 ) AS fin FROM {forms} f WHERE f.status = 'active' ORDER BY f.id ASC LIMIT 100" );
		$worst  = 0;
		$known  = 0;
		foreach ( $rows as $i => $r ) {
			$state = array(
				'passed' => 'operational',
				'warning' => 'degraded',
				'failed' => 'outage',
			)[ (string) $r->st ] ?? 'unknown';
			if ( 'unknown' !== $state ) {
				++$known;
				$worst = max( $worst, self::RANK[ $state ] );
			}
			if ( $r->fin && ( null === $newest || $r->fin > $newest ) ) {
				$newest = $r->fin;
			}
			$list[] = array(
				'name' => $s['show_names'] ? (string) $r->name : sprintf( /* translators: %d: number */ __( 'Form %d', 'inquiry-warden' ), $i + 1 ),
				'state' => $state,
			);
		}
		$overall   = $known ? array_search( $worst, self::RANK, true ) : 'unknown';
		$incidents = array();
		try {
			$f = Failures::build( 14 );
			foreach ( array_slice( (array) $f['outages']['list'], 0, 10 ) as $o ) {
				$idx         = array_search( (int) $o['form_id'], array_map( 'intval', array_column( $rows, 'id' ) ), true );
				$incidents[] = array(
					'form' => $s['show_names'] ? (string) $o['name'] : sprintf( /* translators: %d: number */ __( 'Form %d', 'inquiry-warden' ), false === $idx ? 0 : $idx + 1 ),
					'started_at' => $o['started_at'],
					'ended_at' => $o['ended_at'],
					'duration_seconds' => (int) $o['duration_seconds'],
				);
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		$data = array(
			'title' => $s['title'],
			'overall' => $overall,
			'checked_at' => $newest ? gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $newest . ' UTC' ) ) : null,
			'forms' => $list,
			'incidents' => $incidents,
			'generated_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
		);
		set_transient( self::CACHE, $data, 60 );
		return $data;
	}

	/** @return array<string,string> */
	public static function labels(): array {
		return array(
			'operational' => __( 'Operational', 'inquiry-warden' ),
			'degraded' => __( 'Degraded', 'inquiry-warden' ),
			'outage' => __( 'Not working', 'inquiry-warden' ),
			'unknown' => __( 'No data yet', 'inquiry-warden' ),
		);
	}

	public static function shortcode(): string {
		if ( ! self::settings()['enabled'] ) {
			return '';
		}
		$d = self::data();
		$l = self::labels();
		$h = '<section class="inqw-status inqw-status--' . esc_attr( $d['overall'] ) . '" aria-label="' . esc_attr( $d['title'] ) . '"><h2 class="inqw-status__title">' . esc_html( $d['title'] ) . '</h2>';
		$h .= '<p class="inqw-status__banner" role="status">' . esc_html( $l[ $d['overall'] ] ) . '</p>';
		if ( $d['forms'] ) {
			$h .= '<ul class="inqw-status__list">';
			foreach ( $d['forms'] as $f ) {
				$h .= '<li class="inqw-status__item inqw-status__item--' . esc_attr( $f['state'] ) . '"><span class="inqw-status__name">' . esc_html( $f['name'] ) . '</span> <span class="inqw-status__state">' . esc_html( $l[ $f['state'] ] ) . '</span></li>';
			}
			$h .= '</ul>';
		}
		if ( $d['checked_at'] ) {
			$h .= '<p class="inqw-status__meta">' . esc_html( sprintf( /* translators: %s: date and time */ __( 'Last checked: %s', 'inquiry-warden' ), wp_date( 'M j, Y H:i', (int) strtotime( $d['checked_at'] ) ) ) ) . '</p>';
		}
		if ( $d['incidents'] ) {
			$h .= '<h3 class="inqw-status__subtitle">' . esc_html__( 'Recent incidents', 'inquiry-warden' ) . '</h3><ul class="inqw-status__incidents">';
			foreach ( $d['incidents'] as $i ) {
				$h .= '<li>' . esc_html( sprintf( /* translators: 1: form, 2: start, 3: end or "ongoing" */ __( '%1$s: %2$s - %3$s', 'inquiry-warden' ), $i['form'], wp_date( 'M j H:i', (int) strtotime( $i['started_at'] ) ), $i['ended_at'] ? wp_date( 'M j H:i', (int) strtotime( $i['ended_at'] ) ) : __( 'ongoing', 'inquiry-warden' ) ) ) . '</li>';
			}
			$h .= '</ul>';
		}
		return $h . '</section>';
	}
}
