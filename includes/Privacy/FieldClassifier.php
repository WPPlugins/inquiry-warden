<?php
namespace InquiryWarden\Privacy;

defined( 'ABSPATH' ) || exit;

/**
 * Classifies submitted fields so the capture layer can decide what to store.
 *
 * Classes:
 *  - never_store : secrets and payment card data. Value is dropped, only a marker remains.
 *  - private     : personal data, visible only with the inqw_view_private_fields capability when masking is on.
 *  - normal      : everything else.
 */
final class FieldClassifier {

	public const NEVER   = 'never_store';
	public const PRIVATE = 'private';
	public const NORMAL  = 'normal';

	private const NEVER_PATTERN   = '/pass(word)?|passwd|card[_ -]?(number|no|num)|cc[_ -]?(num|number)|cvv|cvc|security[_ -]?code|iban|\bssn\b|secret|api[_ -]?key|\btoken\b/i';
	private const PRIVATE_PATTERN = '/e-?mail|phone|mobile|tel\b|address|birth|dob|name/i';

	/**
	 * @param string $key   Field key/name.
	 * @param string $label Field label (optional).
	 * @param string $type  Field type (optional), e.g. "password", "email".
	 */
	public static function classify( string $key, string $label = '', string $type = '' ): string {
		$haystack = $key . ' ' . $label;
		if ( 'password' === strtolower( $type ) || preg_match( self::NEVER_PATTERN, $haystack ) ) {
			return self::NEVER;
		}
		if ( in_array( strtolower( $type ), array( 'email', 'tel', 'phone' ), true ) || preg_match( self::PRIVATE_PATTERN, $haystack ) ) {
			return self::PRIVATE;
		}
		return self::NORMAL;
	}

	/**
	 * Drop values of never-store fields. Returns the cleaned list; a dropped field keeps key/label with a marker.
	 *
	 * @param array<int,array<string,mixed>> $fields list of [key,label,type,value].
	 * @return array<int,array<string,mixed>>
	 */
	public static function sanitize_fields( array $fields ): array {
		foreach ( $fields as $i => $f ) {
			$class = self::classify( (string) ( $f['key'] ?? '' ), (string) ( $f['label'] ?? '' ), (string) ( $f['type'] ?? '' ) );
			if ( self::NEVER === $class ) {
				$fields[ $i ]['value']     = '[not stored]';
				$fields[ $i ]['not_stored'] = true;
			}
			$fields[ $i ]['class'] = $class;
		}
		return $fields;
	}
}
