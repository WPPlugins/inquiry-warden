<?php
namespace InquiryWarden\Email;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 38: public DNS records that decide mail trust (SPF, DKIM, DMARC) and mail receiving (MX).
 * Runs only after an explicit click; asks the server's normal DNS resolver for the domain name only.
 */
final class DnsCheck {

	public const OPTION    = 'inqw_dns_check';
	public const LIMIT     = 10;
	public const WINDOW    = 600;
	public const SELECTORS = array( 'default', 'google', 'selector1', 'selector2', 'k1', 'k2', 'mail', 's1', 's2', 'dkim', 'smtp', 'mandrill', 'mxvault', 'zoho', 'everlytickey1' );
	private const BAD_SUFFIX = array( '.local', '.test', '.localhost', '.invalid', '.internal', '.example', '.lan', '.home', '.corp' );

	/** @return string normalised domain or empty when not acceptable */
	public static function sanitize_domain( string $d ): string {
		$d = strtolower( trim( $d ) );
		$d = rtrim( $d, '.' );
		if ( strlen( $d ) < 3 || strlen( $d ) > 253 || ! preg_match( '/^(?=.{3,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $d ) ) {
			return '';
		}
		foreach ( self::BAD_SUFFIX as $s ) {
			if ( str_ends_with( $d, $s ) ) {
				return '';
			}
		}
		return $d;
	}

	/** Default: domain of the site (without www). */
	public static function default_domain(): string {
		return self::sanitize_domain( (string) preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
	}

	/** @return array<string,mixed>|\WP_Error */
	public static function run( string $domain, int $user_id ) {
		$domain = self::sanitize_domain( $domain );
		if ( '' === $domain ) {
			return new \WP_Error( 'inqw_bad_domain', __( 'Enter a public domain name such as example.com (local and test domains cannot be checked).', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		$key   = 'inqw_dns_' . $user_id;
		$count = (int) get_transient( $key );
		if ( $count >= self::LIMIT ) {
			return new \WP_Error( 'inqw_rate_limited', __( 'Too many checks. Please wait a few minutes.', 'inquiry-warden' ), array( 'status' => 429 ) );
		}
		set_transient( $key, $count + 1, self::WINDOW );

		$rec = array(
			'mx' => array(),
			'spf' => array(),
			'dmarc' => array(),
			'dkim' => array(),
			'errors' => 0,
		);
		$mx  = self::query( $domain, DNS_MX );
		if ( null === $mx ) {
			++$rec['errors'];
		} else {
			foreach ( $mx as $r ) {
				$rec['mx'][] = array(
					'host' => (string) ( $r['target'] ?? '' ),
					'pri' => (int) ( $r['pri'] ?? 0 ),
				); }
		}
		$txt = self::query( $domain, DNS_TXT );
		if ( null === $txt ) {
			++$rec['errors'];
		} else {
			foreach ( $txt as $r ) {
				$v = (string) ( $r['txt'] ?? '' );
				if ( 0 === stripos( $v, 'v=spf1' ) ) {
					$rec['spf'][] = mb_substr( $v, 0, 500 ); }
			}
		}
		$dm = self::query( '_dmarc.' . $domain, DNS_TXT );
		if ( null === $dm ) {
			++$rec['errors'];
		} else {
			foreach ( $dm as $r ) {
				$v = (string) ( $r['txt'] ?? '' );
				if ( 0 === stripos( ltrim( $v ), 'v=dmarc1' ) ) {
					$rec['dmarc'][] = mb_substr( $v, 0, 500 ); }
			}
		}
		foreach ( self::SELECTORS as $sel ) {
			$host  = $sel . '._domainkey.' . $domain;
			$found = '';
			foreach ( (array) self::query( $host, DNS_TXT ) as $r ) {
				// A real key has a non-empty p= value; an empty p= means the key was revoked (and some domains publish that as a wildcard).
				if ( preg_match( '/v=dkim1/i', (string) ( $r['txt'] ?? '' ) ) && preg_match( '/p=\s*[A-Za-z0-9+\/=]{16,}/', (string) ( $r['txt'] ?? '' ) ) ) {
					$found = 'TXT';
					break;
				}
			}
			if ( '' === $found && self::query( $host, DNS_CNAME ) ) {
				$found = 'CNAME';
			}
			if ( '' !== $found ) {
				$rec['dkim'][] = array(
					'selector' => $sel,
					'type' => $found,
				);
			}
		}
		$result = array(
			'domain' => $domain,
			'checked_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'findings' => self::analyse( $rec ),
			'records' => array(
				'mx' => $rec['mx'],
				'spf' => $rec['spf'],
				'dmarc' => $rec['dmarc'],
				'dkim' => $rec['dkim'],
			),
		);
		update_option( self::OPTION, $result, false );
		return $result;
	}

	/** @return array<int,array<string,mixed>>|null null on resolver failure */
	private static function query( string $host, int $type ): ?array {
		$r = @dns_get_record( $host, $type ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- resolver failures are handled as "could not look up".
		return false === $r ? null : $r;
	}

	/**
	 * Pure interpretation of the raw records.
	 *
	 * @param array<string,mixed> $rec mx[], spf[], dmarc[], dkim[], errors.
	 * @return array<int,array<string,string>>
	 */
	public static function analyse( array $rec ): array {
		$f   = array();
		$add = static function ( string $key, string $status, string $title, string $msg ) use ( &$f ): void {
			$f[] = array(
				'key' => $key,
				'status' => $status,
				'title' => $title,
				'message' => $msg,
			);
		};
		if ( ! empty( $rec['errors'] ) && empty( $rec['mx'] ) && empty( $rec['spf'] ) && empty( $rec['dmarc'] ) ) {
			$add( 'lookup', 'warn', __( 'DNS lookup', 'inquiry-warden' ), __( 'The DNS records could not be looked up from this server. Try again later; the result below may be incomplete.', 'inquiry-warden' ) );
		}
		// MX
		$mx   = (array) ( $rec['mx'] ?? array() );
		$real = array_filter( $mx, static fn( $m ) => '' !== trim( (string) $m['host'], '. ' ) );
		if ( $real ) {
			/* translators: %d: number of mail servers */
			$add( 'mx', 'pass', __( 'Mail servers (MX)', 'inquiry-warden' ), sprintf( _n( 'The domain has %d mail server and can receive email.', 'The domain has %d mail servers and can receive email.', count( $real ), 'inquiry-warden' ), count( $real ) ) );
		} elseif ( $mx ) {
			$add( 'mx', 'fail', __( 'Mail servers (MX)', 'inquiry-warden' ), __( 'The domain declares that it does not receive email (null MX). Replies and bounces to addresses on this domain will fail.', 'inquiry-warden' ) );
		} else {
			$add( 'mx', 'fail', __( 'Mail servers (MX)', 'inquiry-warden' ), __( 'The domain has no mail server (MX record). It cannot receive email, so replies and bounces to it fail.', 'inquiry-warden' ) );
		}
		// SPF
		$spf = array_values( (array) ( $rec['spf'] ?? array() ) );
		$st  = __( 'SPF (who may send for the domain)', 'inquiry-warden' );
		if ( ! $spf ) {
			$add( 'spf', 'fail', $st, __( 'No SPF record was found. Receivers cannot tell that your server may send email for this domain, so it is more likely to be treated as spam.', 'inquiry-warden' ) );
		} elseif ( count( $spf ) > 1 ) {
			$add( 'spf', 'fail', $st, __( 'More than one SPF record exists. This is invalid and receivers may ignore all of them. Merge them into one record.', 'inquiry-warden' ) );
		} else {
			$r        = strtolower( $spf[0] );
			$lookups  = preg_match_all( '/(?:^|\s)[+\-~?]?(include:|a(?::|\/|\s|$)|mx(?::|\/|\s|$)|ptr|exists:)|redirect=/', $r );
			if ( $lookups > 10 ) {
				$add( 'spf', 'fail', $st, __( 'The SPF record needs more than 10 DNS lookups, which is not allowed. Receivers will treat it as broken. Remove unused services.', 'inquiry-warden' ) );
			} elseif ( preg_match( '/\s\+all\b/', $r ) || preg_match( '/\s\?all\b/', $r ) ) {
				$add( 'spf', 'warn', $st, __( 'The SPF record ends with a rule that allows everyone (or says nothing). Use "~all" or "-all" so spoofed email is not accepted.', 'inquiry-warden' ) );
			} elseif ( preg_match( '/\s-all\b/', $r ) || preg_match( '/\s~all\b/', $r ) || false !== strpos( $r, 'redirect=' ) ) {
				$add( 'spf', 'pass', $st, __( 'An SPF record exists with a strict ending.', 'inquiry-warden' ) );
			} else {
				$add( 'spf', 'warn', $st, __( 'The SPF record has no clear ending rule ("~all" or "-all").', 'inquiry-warden' ) );
			}
		}
		// DKIM
		$dkim = (array) ( $rec['dkim'] ?? array() );
		$kt   = __( 'DKIM (signature)', 'inquiry-warden' );
		if ( $dkim ) {
			/* translators: %s: selector names */
			$add( 'dkim', 'pass', $kt, sprintf( __( 'A DKIM key was found (selector: %s).', 'inquiry-warden' ), implode( ', ', array_unique( array_column( $dkim, 'selector' ) ) ) ) );
		} else {
			$add( 'dkim', 'warn', $kt, __( 'None of the common DKIM selectors was found. This is not conclusive: your mail provider may use another selector name. Check your mail provider\'s instructions.', 'inquiry-warden' ) );
		}
		// DMARC
		$dm = array_values( (array) ( $rec['dmarc'] ?? array() ) );
		$dt = __( 'DMARC (policy)', 'inquiry-warden' );
		if ( ! $dm ) {
			$add( 'dmarc', 'warn', $dt, __( 'No DMARC record was found. Large mail providers increasingly expect one. Start with a "none" policy that only reports.', 'inquiry-warden' ) );
		} else {
			$p = preg_match( '/(?:^|;)\s*p\s*=\s*([a-z]+)/i', $dm[0], $m ) ? strtolower( $m[1] ) : '';
			$rua = false !== stripos( $dm[0], 'rua=' );
			if ( in_array( $p, array( 'quarantine', 'reject' ), true ) ) {
				/* translators: %s: policy */
				$add( 'dmarc', 'pass', $dt, sprintf( __( 'A DMARC record exists with the "%s" policy.', 'inquiry-warden' ), $p ) . ( $rua ? '' : ' ' . __( 'No report address (rua) is set.', 'inquiry-warden' ) ) );
			} elseif ( 'none' === $p ) {
				$add( 'dmarc', 'warn', $dt, __( 'A DMARC record exists with the "none" policy: it only monitors and does not protect. Move to "quarantine" once reports look clean.', 'inquiry-warden' ) . ( $rua ? '' : ' ' . __( 'No report address (rua) is set.', 'inquiry-warden' ) ) );
			} else {
				$add( 'dmarc', 'fail', $dt, __( 'The DMARC record is not valid (no policy "p=" found).', 'inquiry-warden' ) );
			}
		}
		return $f;
	}
}
