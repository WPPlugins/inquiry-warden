<?php
namespace InquiryWarden\Testing;

defined( 'ABSPATH' ) || exit;

/**
 * Basic (HTML-only) form check for one page address.
 *
 * Fetches the page from THIS website only (never off-site), follows at most 5
 * same-host redirects and inspects the HTML with DOMXPath. It can prove that
 * the form markup is present and complete; it cannot prove that the form is
 * visible, that JavaScript works, or that submission succeeds.
 *
 * Each check: array{key,status(pass|fail|warn|skip),title,message,evidence,duration_ms,location_url}.
 */
final class BasicChecker {

	public const TIMEOUT       = 15;
	public const FIRST_TIMEOUT = 6;
	public const MAX_BYTES     = 2097152;
	public const MAX_REDIRECTS = 5;

	/**
	 * @param string                         $url      Page address to test.
	 * @param array<string,mixed>            $markers  Adapter markers: form_xpath.
	 * @param array<int,array<string,mixed>> $fields   Expected fields (key, type, required) from the stored snapshot.
	 * @return array<int,array<string,mixed>>
	 */
	public static function check_location( string $url, array $markers, array $fields ): array {
		$checks = array();
		$add    = static function ( string $key, string $status, string $title, string $message, array $evidence = array(), int $ms = 0 ) use ( &$checks, $url ): void {
			$checks[] = array(
				'key'          => $key,
				'status'       => $status,
				'title'        => $title,
				'message'      => mb_substr( $message, 0, 500 ),
				'evidence'     => $evidence,
				'duration_ms'  => $ms,
				'location_url' => $url,
			);
		};

		$title = __( 'Page can be reached', 'inquiry-warden' );
		if ( ! self::is_own_site( $url ) ) {
			$add( 'page_availability', 'skip', $title, __( 'This address is not on your own website, so it was not requested (off-site requests are never made).', 'inquiry-warden' ), array( 'category' => 'skipped' ) );
			return $checks;
		}

		$fetch = self::fetch( $url );
		if ( 'error' === $fetch['kind'] ) {
			$add( 'page_availability', 'fail', $title, $fetch['message'], array(
				'reason' => $fetch['reason'],
				'error' => $fetch['raw'] ?? '',
				'category' => Availability::classify_reason( (string) $fetch['reason'] ),
				'response_ms' => $fetch['ms'],
			), $fetch['ms'] );
			return $checks;
		}
		$code = (int) $fetch['code'];
		if ( $fetch['redirects'] > 0 ) {
			$off = ! empty( $fetch['left_site'] );
			$add(
				'redirects',
				$off ? 'fail' : 'warn',
				__( 'Redirects', 'inquiry-warden' ),
				$off
					? __( 'The page redirects to another website. The redirect was not followed.', 'inquiry-warden' )
					/* translators: %d: number of redirects */
					: sprintf( __( 'The page redirected %d time(s) before loading.', 'inquiry-warden' ), $fetch['redirects'] ),
				array(
					'redirects' => $fetch['redirects'],
					'final_path' => $fetch['final_path'],
					'category' => $off ? 'off_site_redirect' : 'redirected',
				)
			);
			if ( $off ) {
				$add( 'page_availability', 'fail', $title, __( 'The page did not load because it redirects away from this website.', 'inquiry-warden' ), array(
					'status_code' => $code,
					'category' => 'off_site_redirect',
					'response_ms' => $fetch['ms'],
				), $fetch['ms'] );
				return $checks;
			}
		}
		if ( false !== strpos( (string) $fetch['final_path'], 'wp-login.php' ) ) {
			$add( 'page_availability', 'fail', $title, __( 'The page requires a login, so visitors cannot reach the form.', 'inquiry-warden' ), array(
				'status_code' => $code,
				'category' => 'login_required',
				'response_ms' => $fetch['ms'],
			), $fetch['ms'] );
			return $checks;
		}
		if ( $code < 200 || $code >= 300 ) {
			/* translators: %d: HTTP status code */
			$add( 'page_availability', 'fail', $title, sprintf( __( 'The page answered with HTTP %d.', 'inquiry-warden' ), $code ), array(
				'status_code' => $code,
				'category' => Availability::classify_status( $code ),
				'response_ms' => $fetch['ms'],
			), $fetch['ms'] );
			return $checks;
		}
		if ( ! empty( $fetch['retried'] ) ) {
			$add( 'server_responsiveness', 'warn', __( 'Server answered slowly', 'inquiry-warden' ), __( 'The first request to this page timed out and the second one worked. This often means your server has very few PHP workers and cannot answer a request made to itself while it is busy. The real-browser test (a later feature) does not have this limit.', 'inquiry-warden' ), array( 'first_timeout_s' => self::FIRST_TIMEOUT ) );
		}
		/* translators: %d: HTTP status code */
		$add( 'page_availability', 'pass', $title, sprintf( __( 'The page loaded (HTTP %d).', 'inquiry-warden' ), $code ), array(
			'status_code' => $code,
			'bytes' => strlen( (string) $fetch['body'] ),
			'category' => $fetch['redirects'] > 0 ? 'redirected' : 'ok',
			'response_ms' => $fetch['ms'],
		), $fetch['ms'] );
		if ( $fetch['ms'] >= Availability::SLOW_MS ) {
			/* translators: %d: milliseconds */
			$add( 'page_speed', 'warn', __( 'Page speed', 'inquiry-warden' ), sprintf( __( 'The page took %d ms to answer (slow).', 'inquiry-warden' ), $fetch['ms'] ), array(
				'response_ms' => $fetch['ms'],
				'threshold_ms' => Availability::SLOW_MS,
			), $fetch['ms'] );
		}

		// ---- HTML inspection
		$t0  = microtime( true );
		$dom = new \DOMDocument();
		$prev = libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8" ?>' . (string) $fetch['body'], LIBXML_NOWARNING | LIBXML_NOERROR );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		$xp   = new \DOMXPath( $dom );
		$ms   = (int) round( ( microtime( true ) - $t0 ) * 1000 );
		$form = null;
		if ( ! empty( $markers['form_xpath'] ) ) {
			$nodes = @$xp->query( (string) $markers['form_xpath'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- adapter-supplied XPath; failure is handled below.
			$form  = ( $nodes && $nodes->length > 0 ) ? $nodes->item( 0 ) : null;
		}
		$present_title = __( 'Form is in the page', 'inquiry-warden' );
		if ( ! $form ) {
			$add( 'form_present', 'fail', $present_title, __( 'The form was not found in the page HTML. It may have been removed, or it is drawn only by JavaScript.', 'inquiry-warden' ), array(), $ms );
			$add( 'fields_present', 'skip', __( 'Fields are in the form', 'inquiry-warden' ), __( 'Skipped because the form was not found.', 'inquiry-warden' ) );
			$add( 'submit_present', 'skip', __( 'Submit button is in the form', 'inquiry-warden' ), __( 'Skipped because the form was not found.', 'inquiry-warden' ) );
			return $checks;
		}
		$add( 'form_present', 'pass', $present_title, __( 'The form markup was found in the page.', 'inquiry-warden' ), array(), $ms );

		if ( ! empty( $markers['js_rendered'] ) ) {
			// The builder draws its fields with JavaScript: the page HTML only holds the container.
			$add( 'fields_present', 'skip', __( 'Fields are in the form', 'inquiry-warden' ), __( 'The fields are drawn by JavaScript, so they cannot be checked in the page HTML. The real-browser test can check them.', 'inquiry-warden' ) );
			$add( 'submit_present', 'skip', __( 'Submit button is in the form', 'inquiry-warden' ), __( 'The submit button is drawn by JavaScript, so it cannot be checked in the page HTML.', 'inquiry-warden' ) );
		} else {
			$missing = array();
			$names   = array();
			foreach ( $fields as $f ) {
				$key = (string) ( $f['key'] ?? '' );
				if ( '' === $key || ! preg_match( '/^[A-Za-z0-9_\-.:]{1,100}$/', $key ) ) {
					continue;
				}
				$names[] = $key;
				// A builder whose input names differ from its field key gives the input name (for example wpforms[fields][1]);
				// composite fields (a name, an address) add "[part]" after it, so it is matched as a prefix.
				$input = (string) ( $f['input_name'] ?? '' );
				if ( '' !== $input && preg_match( '/^[A-Za-z0-9_\-.:\[\]]{1,120}$/', $input ) ) {
					$found = $xp->query( './/*[starts-with(@name, "' . $input . '")]', $form );
				} else {
					$found = $xp->query( './/*[@name="' . $key . '" or @name="' . $key . '[]"]', $form );
				}
				if ( ! $found || 0 === $found->length ) {
					$missing[] = $key;
				}
			}
			$ftitle = __( 'Fields are in the form', 'inquiry-warden' );
			if ( ! $names ) {
				$add( 'fields_present', 'skip', $ftitle, __( 'The form builder did not report any fields to compare.', 'inquiry-warden' ) );
			} elseif ( $missing ) {
				/* translators: %s: comma separated field names */
				$add( 'fields_present', 'fail', $ftitle, sprintf( __( 'These fields are missing from the page: %s', 'inquiry-warden' ), implode( ', ', array_slice( $missing, 0, 10 ) ) ), array(
					'missing' => $missing,
					'expected' => count( $names ),
				) );
			} else {
				/* translators: %d: number of fields */
				$add( 'fields_present', 'pass', $ftitle, sprintf( __( 'All %d fields reported by the form builder are in the page.', 'inquiry-warden' ), count( $names ) ), array( 'expected' => count( $names ) ) );
			}

			$submit = $xp->query( './/input[@type="submit"] | .//button[not(@type) or @type="submit"]', $form );
			$stitle = __( 'Submit button is in the form', 'inquiry-warden' );
			if ( $submit && $submit->length > 0 ) {
				$add( 'submit_present', 'pass', $stitle, __( 'A submit button was found.', 'inquiry-warden' ) );
			} else {
				$add( 'submit_present', 'fail', $stitle, __( 'No submit button was found in the form.', 'inquiry-warden' ) );
			}

		}

		// ---- spam protection (Feature 25)
		$seen       = Protection::detect_dom( $xp );
		$configured = Protection::sanitize_types( $markers['protections'] ?? array() );
		$absent     = array_values( array_diff( $configured, $seen ) );
		$ptitle     = __( 'Spam protection', 'inquiry-warden' );
		$labels     = static fn( array $t ): string => implode( ', ', array_map( array( Protection::class, 'label' ), $t ) );
		if ( $absent ) {
			/* translators: %s: protections */
			$add( 'anti_spam', 'warn', $ptitle, sprintf( __( 'Configured but not found in the page HTML: %s. It may be added by JavaScript; the real-browser test can confirm.', 'inquiry-warden' ), $labels( $absent ) ), array(
				'types' => $seen,
				'configured' => $configured,
				'missing' => $absent,
			) );
		} elseif ( $seen ) {
			/* translators: %s: protections */
			$add( 'anti_spam', 'pass', $ptitle, sprintf( __( 'Found in the page: %s. Whether it loads and works is checked by the real-browser test.', 'inquiry-warden' ), $labels( $seen ) ), array(
				'types' => $seen,
				'configured' => $configured,
			) );
		} else {
			$add( 'anti_spam', 'pass', $ptitle, __( 'No CAPTCHA or visible anti-spam field was found. The server may still filter spam.', 'inquiry-warden' ), array(
				'types' => array(),
				'configured' => $configured,
			) );
		}
		// ---- form security review (Feature 89): static, from the HTML already fetched.
		try {
			$sec = Security::summarise( Security::inspect( $xp, $form, $url ) );
			$add( 'form_security', $sec['status'], __( 'Form security', 'inquiry-warden' ), $sec['message'], $sec['evidence'] );
		} catch ( \Throwable $e ) {
			unset( $e );
		}

		// ---- custom checks of other plugins (Feature 81): contained, never able to stop the built-in checks.
		try {
			$form_html = (string) $dom->saveHTML( $form );
			foreach ( \InquiryWarden\Sdk::run_checks( array(
				'url' => $url,
				'html' => mb_substr( (string) $fetch['body'], 0, 500000 ),
				'form_html' => mb_substr( $form_html, 0, 200000 ),
				'markers' => $markers,
				'fields' => $fields,
			) ) as $c ) {
				$checks[] = $c;
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return $checks;
	}

	/** True when the URL's host equals this site's host (case-insensitive) and the scheme is http(s). */
	public static function is_own_site( string $url ): bool {
		$p    = wp_parse_url( $url );
		$home = wp_parse_url( home_url() );
		if ( empty( $p['host'] ) || empty( $p['scheme'] ) || ! in_array( strtolower( $p['scheme'] ), array( 'http', 'https' ), true ) || isset( $p['user'] ) || isset( $p['pass'] ) ) {
			return false;
		}
		return ! empty( $home['host'] ) && 0 === strcasecmp( $p['host'], $home['host'] );
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function fetch( string $url ): array {
		$start     = microtime( true );
		$redirects = 0;
		$retried   = false;
		$current   = $url;
		for ( $i = 0; $i <= self::MAX_REDIRECTS; $i++ ) {
			$resp = self::request( $current, self::FIRST_TIMEOUT );
			if ( is_wp_error( $resp ) && 'timeout' === self::classify_error( $resp->get_error_message() ) ) {
				// Servers with a very small PHP worker pool can stall one request made to themselves
				// while another is being processed. Retry once with the full timeout and report it.
				$retried = true;
				$resp    = self::request( $current, self::TIMEOUT );
			}
			$ms = (int) round( ( microtime( true ) - $start ) * 1000 );
			if ( is_wp_error( $resp ) ) {
				return array(
					'kind' => 'error',
					'ms' => $ms,
					'reason' => self::classify_error( $resp->get_error_message() ),
					'message' => self::describe_error( $resp->get_error_message() ),
					'raw' => mb_substr( $resp->get_error_message(), 0, 200 ),
				);
			}
			$code = (int) wp_remote_retrieve_response_code( $resp );
			if ( $code >= 300 && $code < 400 && wp_remote_retrieve_header( $resp, 'location' ) ) {
				$next = wp_remote_retrieve_header( $resp, 'location' );
				$next = ( 0 === strpos( (string) $next, '/' ) ) ? home_url( (string) $next ) : (string) $next;
				++$redirects;
				if ( ! self::is_own_site( $next ) ) {
					return array(
						'kind' => 'ok',
						'code' => $code,
						'body' => '',
						'redirects' => $redirects,
						'left_site' => true,
						'final_path' => (string) wp_parse_url( $current, PHP_URL_PATH ),
						'ms' => $ms,
					);
				}
				$current = $next;
				continue;
			}
			return array(
				'kind' => 'ok',
				'code' => $code,
				'body' => (string) wp_remote_retrieve_body( $resp ),
				'redirects' => $redirects,
				'left_site' => false,
				'final_path' => (string) wp_parse_url( $current, PHP_URL_PATH ),
				'ms' => $ms,
				'retried' => $retried,
			);
		}
		return array(
			'kind' => 'error',
			'ms' => (int) round( ( microtime( true ) - $start ) * 1000 ),
			'reason' => 'redirect_loop',
			'message' => __( 'Too many redirects (more than 5).', 'inquiry-warden' ),
		);
	}

	/** @return array<string,mixed>|\WP_Error */
	private static function request( string $url, int $timeout ) {
		return wp_remote_get(
			$url,
			array(
				'timeout'             => $timeout,
				'redirection'         => 0,
				'limit_response_size' => self::MAX_BYTES,
				'sslverify'           => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter.
				'headers'             => array(
					'User-Agent' => 'InquiryWarden-BasicCheck/' . INQW_VERSION,
					'Accept' => 'text/html',
				),
				'cookies'             => array(),
			)
		);
	}
	private static function classify_error( string $msg ): string {
		$m = strtolower( $msg );
		if ( false !== strpos( $m, 'timed out' ) || false !== strpos( $m, 'timeout' ) ) {
			return 'timeout';
		}
		if ( false !== strpos( $m, 'ssl' ) || false !== strpos( $m, 'certificate' ) ) {
			return 'tls';
		}
		if ( false !== strpos( $m, 'resolve' ) || false !== strpos( $m, 'getaddrinfo' ) ) {
			return 'dns';
		}
		return 'network';
	}

	private static function describe_error( string $msg ): string {
		switch ( self::classify_error( $msg ) ) {
			case 'timeout':
				return __( 'The page did not answer within 15 seconds.', 'inquiry-warden' );
			case 'tls':
				return __( 'A secure connection (HTTPS/SSL) problem prevented loading the page.', 'inquiry-warden' );
			case 'dns':
				return __( 'The website address could not be found (DNS problem).', 'inquiry-warden' );
		}
		return __( 'The page could not be requested because of a network problem.', 'inquiry-warden' );
	}
}
