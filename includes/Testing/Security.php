<?php
namespace InquiryWarden\Testing;

use InquiryWarden\Diagnostics\Facts;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 89: static security review of a form and its page (HTML already fetched; no extra requests).
 */
final class Security {

	private const SENSITIVE_NAME = '/card|cvv|cvc|iban|ssn|passw/i';

	/** @return array<string,string> code => text */
	public static function texts(): array {
		return array(
			'page_http'          => __( 'The page is served over http, not https.', 'inquiry-warden' ),
			'action_http'        => __( 'The form sends its data over plain http from a secure page.', 'inquiry-warden' ),
			'action_offsite'     => __( 'The form sends its data to another website.', 'inquiry-warden' ),
			'action_script'      => __( 'The form action is a script address (javascript:).', 'inquiry-warden' ),
			'sensitive_insecure' => __( 'Password or card-like fields are on a page that is not secure.', 'inquiry-warden' ),
			'mixed_content'      => __( 'The secure page loads parts over plain http (mixed content).', 'inquiry-warden' ),
			'method_get'         => __( 'The form uses GET, so what visitors type ends up in the address and in server logs.', 'inquiry-warden' ),
		);
	}

	/**
	 * @return array<int,array{code:string,severity:string,detail:string}>
	 */
	public static function inspect( \DOMXPath $xp, \DOMNode $form, string $url, ?bool $local = null ): array {
		$local = $local ?? (bool) Facts::collect()['local_site'];
		$page  = wp_parse_url( $url ) ?: array();
		$https = 'https' === strtolower( (string) ( $page['scheme'] ?? '' ) );
		$host  = strtolower( (string) ( $page['host'] ?? '' ) );
		$out   = array();
		$add   = static function ( string $code, string $sev, string $detail = '' ) use ( &$out ): void {
			$out[] = array(
				'code' => $code,
				'severity' => $sev,
				'detail' => $detail,
			);
		};
		if ( ! $https && ! $local ) {
			$add( 'page_http', 'warn' );
		}
		/** @var \DOMElement $form */
		$action = trim( (string) $form->getAttribute( 'action' ) );
		if ( '' !== $action ) {
			if ( 0 === stripos( $action, 'javascript:' ) ) {
				$add( 'action_script', 'warn' );
			} else {
				$abs = 0 === strpos( $action, '//' ) ? ( $https ? 'https:' : 'http:' ) . $action : $action;
				$a   = wp_parse_url( $abs ) ?: array();
				if ( ! empty( $a['host'] ) ) {
					$ah = strtolower( (string) $a['host'] );
					if ( $https && 'http' === strtolower( (string) ( $a['scheme'] ?? '' ) ) && ! $local ) {
						$add( 'action_http', 'fail' );
					}
					if ( $ah !== $host && $ah !== 'www.' . $host && $host !== 'www.' . $ah ) {
						$add( 'action_offsite', 'warn', $ah );
					}
				}
			}
		}
		$sensitive = $xp->query( './/input[@type="password"] | .//input[@name]', $form );
		$has_sens  = false;
		if ( $sensitive ) {
			foreach ( $sensitive as $n ) {
				/** @var \DOMElement $n */
				if ( 'password' === strtolower( (string) $n->getAttribute( 'type' ) ) || preg_match( self::SENSITIVE_NAME, (string) $n->getAttribute( 'name' ) ) ) {
					$has_sens = true;
					break;
				}
			}
		}
		if ( $has_sens && ! $https && ! $local ) {
			$add( 'sensitive_insecure', 'fail' );
		}
		if ( $https ) {
			$n = 0;
			foreach ( array(
				'//script[@src]' => 'src',
				'//img[@src]' => 'src',
				'//iframe[@src]' => 'src',
				'//link[@rel="stylesheet"][@href]' => 'href',
			) as $q => $attr ) {
				$nodes = $xp->query( $q );
				if ( $nodes ) {
					foreach ( $nodes as $el ) {
						/** @var \DOMElement $el */
						if ( 0 === stripos( trim( (string) $el->getAttribute( $attr ) ), 'http://' ) ) {
							++$n;
						}
					}
				}
			}
			if ( $n > 0 ) {
				$add( 'mixed_content', 'warn', (string) min( 99, $n ) );
			}
		}
		if ( 'get' === strtolower( trim( (string) $form->getAttribute( 'method' ) ) ) ) {
			$text = $xp->query( './/input[not(@type) or @type="text" or @type="email" or @type="tel" or @type="search" or @type="url"] | .//textarea', $form );
			if ( $text && $text->length > 0 ) {
				$add( 'method_get', 'warn' );
			}
		}
		return $out;
	}

	/** Parse HTML and inspect its first form (used by tests and tools). @return array<int,array<string,string>> */
	public static function from_html( string $html, string $url, ?bool $local = null ): array {
		$dom  = new \DOMDocument();
		$prev = libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NOWARNING | LIBXML_NOERROR );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		$xp   = new \DOMXPath( $dom );
		$form = $xp->query( '//form' );
		return ( $form && $form->length ) ? self::inspect( $xp, $form->item( 0 ), $url, $local ) : array();
	}

	/** @param array<int,array<string,string>> $findings @return array{status:string,message:string,evidence:array<string,string>} */
	public static function summarise( array $findings ): array {
		if ( ! $findings ) {
			return array(
				'status' => 'pass',
				'message' => __( 'No security problem was found in the form and its page (checked in the page HTML).', 'inquiry-warden' ),
				'evidence' => array( 'findings' => '' ),
			);
		}
		$t     = self::texts();
		$parts = array();
		foreach ( $findings as $f ) {
			$extra   = 'action_offsite' === $f['code'] && '' !== $f['detail'] ? ' (' . $f['detail'] . ')' : ( 'mixed_content' === $f['code'] ? ' (' . $f['detail'] . ')' : '' );
			$parts[] = $t[ $f['code'] ] . $extra;
		}
		$fail = (bool) array_filter( $findings, static fn( $f ) => 'fail' === $f['severity'] );
		$ev   = array( 'findings' => implode( ',', array_column( $findings, 'code' ) ) );
		foreach ( $findings as $f ) {
			if ( 'action_offsite' === $f['code'] ) {
				$ev['foreign_host'] = mb_substr( $f['detail'], 0, 100 );
			}
		}
		return array(
			'status' => $fail ? 'fail' : 'warn',
			'message' => implode( ' ', $parts ),
			'evidence' => $ev,
		);
	}
}
