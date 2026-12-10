<?php
namespace InquiryWarden\Testing;

use InquiryWarden\Database\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 21: single place that turns an HTTP status or transport failure into a
 * page-availability category with plain-language advice, and reads the latest
 * availability of each page of a form from stored test runs.
 */
final class Availability {

	public const SLOW_MS = 3000;

	public const CATEGORIES = array(
		'ok',
		'redirected',
		'slow',
		'not_found',
		'gone',
		'forbidden',
		'login_required',
		'rate_limited',
		'maintenance',
		'server_error',
		'client_error',
		'off_site_redirect',
		'redirect_loop',
		'timeout',
		'dns',
		'tls',
		'network',
		'unknown',
		'skipped',
	);

	/** Category for a finished HTTP exchange. */
	public static function classify_status( int $code, bool $login_redirect = false ): string {
		if ( $login_redirect || 401 === $code ) {
			return 'login_required';
		}
		if ( $code >= 200 && $code < 300 ) {
			return 'ok';
		}
		if ( $code >= 300 && $code < 400 ) {
			return 'redirected';
		}
		$map = array(
			404 => 'not_found',
			410 => 'gone',
			403 => 'forbidden',
			429 => 'rate_limited',
			503 => 'maintenance',
		);
		if ( isset( $map[ $code ] ) ) {
			return $map[ $code ];
		}
		if ( $code >= 500 ) {
			return 'server_error';
		}
		return $code >= 400 ? 'client_error' : 'unknown';
	}

	/** Category for a transport error reason from BasicChecker (timeout, tls, dns, network, redirect_loop). */
	public static function classify_reason( string $reason ): string {
		return in_array( $reason, array( 'timeout', 'tls', 'dns', 'network', 'redirect_loop' ), true ) ? $reason : 'unknown';
	}

	public static function speed( int $ms ): string {
		return $ms >= self::SLOW_MS ? 'slow' : 'fast';
	}

	public static function sanitize_category( $c ): string {
		return in_array( $c, self::CATEGORIES, true ) ? (string) $c : 'unknown';
	}

	/** What the owner can do about it (static text). */
	public static function advice( string $category ): string {
		switch ( $category ) {
			case 'ok':
				return __( 'Nothing to do.', 'inquiry-warden' );
			case 'redirected':
				return __( 'The page redirects before loading. Make sure the address used on your site points straight to the final page.', 'inquiry-warden' );
			case 'slow':
				return __( 'The page loads, but slowly. Visitors may leave before the form appears; check caching, hosting speed and heavy plugins.', 'inquiry-warden' );
			case 'not_found':
				return __( 'The page does not exist (404). It may be unpublished, deleted or have a changed address. Republish it or update links.', 'inquiry-warden' );
			case 'gone':
				return __( 'The page was removed on purpose (410). Restore it or remove the form from your navigation.', 'inquiry-warden' );
			case 'forbidden':
				return __( 'Access is refused (403). A security plugin, firewall or server rule may be blocking visitors.', 'inquiry-warden' );
			case 'login_required':
				return __( 'Visitors are asked to log in. Make the page public or move the form to a public page.', 'inquiry-warden' );
			case 'rate_limited':
				return __( 'The server is limiting requests (429). A firewall or hosting limit may also block real visitors.', 'inquiry-warden' );
			case 'maintenance':
				return __( 'The site answered "service unavailable" (503). It may be in maintenance mode or overloaded.', 'inquiry-warden' );
			case 'server_error':
				return __( 'The server failed while building the page (5xx). Check your PHP error log and recently changed plugins or themes.', 'inquiry-warden' );
			case 'client_error':
				return __( 'The server refused the request. Check the page address and any access rules.', 'inquiry-warden' );
			case 'off_site_redirect':
				return __( 'The page sends visitors to another website. Check redirect rules and the page settings.', 'inquiry-warden' );
			case 'redirect_loop':
				return __( 'The page redirects in a circle. Check redirect plugins, HTTPS/www rules and the permalink settings.', 'inquiry-warden' );
			case 'timeout':
				return __( 'The page did not answer in time. The server may be overloaded or stuck.', 'inquiry-warden' );
			case 'dns':
				return __( 'The website address could not be found. Check the domain and DNS settings.', 'inquiry-warden' );
			case 'tls':
				return __( 'The secure connection (HTTPS certificate) has a problem. Renew or fix the certificate.', 'inquiry-warden' );
			case 'network':
				return __( 'The page could not be requested because of a network problem.', 'inquiry-warden' );
			case 'skipped':
				return __( 'This address is not on your own website, so it is never requested.', 'inquiry-warden' );
		}
		return __( 'The result could not be classified.', 'inquiry-warden' );
	}

	/**
	 * Newest finished run's availability per page of a form.
	 *
	 * @return array<string,mixed>
	 */
	public static function for_form( int $form_id ): array {
		$run = Db::row( "SELECT id, engine, finished_at FROM {test_runs} WHERE form_id = %d AND status IN ('passed','warning','failed') ORDER BY id DESC LIMIT 1", array( $form_id ) );
		$out = array(
			'form_id' => $form_id,
			'run_id' => null,
			'engine' => null,
			'checked_at' => null,
			'pages' => array(),
		);
		if ( ! $run ) {
			return $out;
		}
		$out['run_id']     = (int) $run->id;
		$out['engine']     = (string) $run->engine;
		$out['checked_at'] = $run->finished_at ? gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $run->finished_at . ' UTC' ) ) : null;
		$rows = Db::results( "SELECT check_key, location_url, status, duration_ms, evidence_json FROM {test_checks} WHERE run_id = %d AND check_key IN ('page_availability','browser_page_load','page_speed') ORDER BY id ASC", array( (int) $run->id ) );
		$pages = array();
		foreach ( (array) $rows as $r ) {
			$url = (string) $r->location_url;
			$ev  = $r->evidence_json ? (array) json_decode( $r->evidence_json, true ) : array();
			if ( 'page_speed' === $r->check_key ) {
				if ( isset( $pages[ $url ] ) && 'warn' === $r->status && 'ok' === $pages[ $url ]['category'] ) {
					$pages[ $url ]['category'] = 'slow';
					$pages[ $url ]['advice']   = self::advice( 'slow' );
					$pages[ $url ]['speed']    = 'slow';
				}
				continue;
			}
			$cat = isset( $ev['category'] ) ? self::sanitize_category( $ev['category'] ) : ( 'pass' === $r->status ? 'ok' : ( 'skip' === $r->status ? 'skipped' : 'unknown' ) );
			$ms  = isset( $ev['response_ms'] ) ? (int) $ev['response_ms'] : (int) $r->duration_ms;
			if ( 'ok' === $cat && $ms >= self::SLOW_MS ) {
				$cat = 'slow';
			}
			$pages[ $url ] = array(
				'url'         => $url,
				'category'    => $cat,
				'status'      => (string) $r->status,
				'http_status' => isset( $ev['status_code'] ) ? (int) $ev['status_code'] : ( isset( $ev['http_status'] ) ? (int) $ev['http_status'] : null ),
				'response_ms' => $ms,
				'speed'       => self::speed( $ms ),
				'advice'      => self::advice( $cat ),
			);
		}
		$out['pages'] = array_values( $pages );
		return $out;
	}
}
