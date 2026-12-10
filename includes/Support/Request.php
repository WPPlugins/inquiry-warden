<?php
namespace InquiryWarden\Support;

defined( 'ABSPATH' ) || exit;

/**
 * The only place in the plugin that reads PHP's request superglobals.
 *
 * Every other class asks this one for a value by name and gets it back already unslashed, cleaned and typed, so a
 * request value can never reach the rest of the code unsanitized. There is deliberately no method that returns a
 * raw value.
 *
 *     $query = Request::query();
 *     $id    = $query->absint( 'id' );
 *     $fmt   = $query->enum( 'format', array( 'md', 'json' ), 'md' );
 *
 * Reading a value never proves that a request is genuine. Handlers that change data or reveal private data still
 * check a nonce (or another credential) and a capability first; a bag only reports whether a nonce passed when it
 * was given an action name.
 */
final class Request {

	/** Longest value any accessor returns unless the caller asks for a different limit. */
	public const DEFAULT_MAX = 5000;

	/** Methods the plugin knows about. Anything else is reported as GET. */
	public const METHODS = array( 'GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS' );

	/** @var array<string,self> Bags already built for this request, by source. */
	private static array $bags = array();

	/** @var array<string,mixed> Values of this bag, with NUL bytes and invalid UTF-8 already removed. */
	private array $data;

	/** Whether the nonce passed when the bag was built. */
	private bool $verified;

	/**
	 * Use the static factories.
	 *
	 * @param array<string,mixed> $data Scrubbed values.
	 */
	private function __construct( array $data, bool $verified ) {
		$this->data     = $data;
		$this->verified = $verified;
	}

	/**
	 * The values of the query string.
	 *
	 * @param string $action Nonce action to check against the "_wpnonce" parameter, empty to skip the check.
	 * @param string $field  Name of the parameter that holds the nonce.
	 */
	public static function query( string $action = '', string $field = '_wpnonce' ): self {
		$cache = 'get|' . $action . '|' . $field;
		if ( isset( self::$bags[ $cache ] ) ) {
			return self::$bags[ $cache ];
		}
		$verified = '' !== $action && isset( $_GET[ $field ] ) && false !== wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET[ $field ] ) ), $action );

		self::$bags[ $cache ] = new self( self::scrub_all( wp_unslash( $_GET ) ), $verified );
		return self::$bags[ $cache ];
	}

	/**
	 * The values of the form body.
	 *
	 * @param string $action Nonce action to check against the "_wpnonce" field, empty to skip the check.
	 * @param string $field  Name of the field that holds the nonce.
	 */
	public static function post( string $action = '', string $field = '_wpnonce' ): self {
		$cache = 'post|' . $action . '|' . $field;
		if ( isset( self::$bags[ $cache ] ) ) {
			return self::$bags[ $cache ];
		}
		$verified = '' !== $action && isset( $_POST[ $field ] ) && false !== wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ $field ] ) ), $action );

		self::$bags[ $cache ] = new self( self::scrub_all( wp_unslash( $_POST ) ), $verified );
		return self::$bags[ $cache ];
	}

	/**
	 * Build a bag from values that are not a superglobal, for callers that already hold a request array.
	 *
	 * @param array<string,mixed> $values   Key and value pairs.
	 * @param bool                $verified Whether to report the bag as verified.
	 */
	public static function from_array( array $values, bool $verified = false ): self {
		return new self( self::scrub_all( $values ), $verified );
	}

	/** Forget the bags built so far (the tests change the superglobals between cases). */
	public static function reset(): void {
		self::$bags = array();
	}

	/** Whether the nonce passed when the bag was built. */
	public function verified(): bool {
		return $this->verified;
	}

	/** Whether a value was sent under this name. */
	public function has( string $key ): bool {
		return isset( $this->data[ $key ] );
	}

	/** Whether nothing, or null, was sent under this name. */
	public function isnull( string $key ): bool {
		return ! isset( $this->data[ $key ] );
	}

	/** Whether the value is missing, an empty string or an empty list. The string "0" is not empty. */
	public function isempty( string $key ): bool {
		return ! isset( $this->data[ $key ] ) || '' === $this->data[ $key ] || array() === $this->data[ $key ];
	}

	/** A single line of plain text: tags removed, whitespace collapsed. Longer than $max, a list or missing gives $fallback. */
	public function string( string $key, string $fallback = '', int $max = self::DEFAULT_MAX ): string {
		$value = $this->scalar( $key, $max );
		return null === $value ? $fallback : sanitize_text_field( $value );
	}

	/** Plain text that may run over several lines. Tags are removed, line breaks stay. */
	public function textarea( string $key, string $fallback = '', int $max = self::DEFAULT_MAX ): string {
		$value = $this->scalar( $key, $max );
		return null === $value ? $fallback : sanitize_textarea_field( $value );
	}

	/** Lower-case letters, digits, dashes and underscores. */
	public function key( string $key, string $fallback = '' ): string {
		$value = $this->scalar( $key, 200 );
		return null === $value ? $fallback : sanitize_key( $value );
	}

	/** A slug, as used in a URL. */
	public function slug( string $key, string $fallback = '' ): string {
		$value = $this->scalar( $key, 200 );
		return null === $value ? $fallback : sanitize_title( $value );
	}

	/** Text that may carry the markup WordPress allows in a post. */
	public function content( string $key, string $fallback = '', int $max = self::DEFAULT_MAX ): string {
		$value = $this->scalar( $key, $max );
		return null === $value ? $fallback : wp_kses_post( $value );
	}

	/** An email address, or $fallback when the value is not one. */
	public function email( string $key, string $fallback = '' ): string {
		$value = $this->scalar( $key, 254 );
		$email = null === $value ? '' : sanitize_email( $value );
		return is_email( $email ) ? $email : $fallback;
	}

	/** A web address, ready to be stored or redirected to. */
	public function url( string $key, string $fallback = '' ): string {
		$value = $this->scalar( $key, 2048 );
		$url   = null === $value ? '' : esc_url_raw( $value );
		return '' === $url ? $fallback : $url;
	}

	/** A whole number, zero or above. */
	public function absint( string $key, int $fallback = 0 ): int {
		$value = $this->scalar( $key, 40 );
		return null !== $value && is_numeric( $value ) ? absint( $value ) : $fallback;
	}

	/** A whole number, positive or negative. */
	public function integer( string $key, int $fallback = 0 ): int {
		$value = $this->scalar( $key, 40 );
		return null !== $value && is_numeric( $value ) ? (int) $value : $fallback;
	}

	/** A number with decimals. */
	public function float( string $key, float $fallback = 0.0 ): float {
		$value = $this->scalar( $key, 40 );
		return null !== $value && is_numeric( $value ) ? (float) $value : $fallback;
	}

	/**
	 * A number: an int when it has no decimals, a float otherwise.
	 *
	 * @param int|float $fallback Returned when the value is missing or is not a number.
	 * @return int|float
	 */
	public function number( string $key, $fallback = 0 ) {
		$value = $this->scalar( $key, 40 );
		return null !== $value && is_numeric( $value ) ? $value + 0 : $fallback;
	}

	/** A yes or no. 1, true, on and yes are true; 0, false, off, no and an empty string are false. */
	public function bool( string $key, bool $fallback = false ): bool {
		$value = $this->scalar( $key, 10 );
		if ( null === $value ) {
			return $fallback;
		}
		if ( '' === $value ) {
			return false;
		}
		$answer = filter_var( $value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
		return $answer ?? $fallback;
	}

	/**
	 * One of a fixed set of values. Compared as strings, exactly.
	 *
	 * @param array<int,string|int> $allowed Accepted values.
	 */
	public function enum( string $key, array $allowed, string $fallback = '' ): string {
		$value = $this->scalar( $key, 200 );
		return null !== $value && in_array( $value, array_map( 'strval', $allowed ), true ) ? $value : $fallback;
	}

	/**
	 * A list of whole numbers above zero, without repeats.
	 *
	 * @return array<int,int>
	 */
	public function ids( string $key, int $max = 500 ): array {
		if ( ! isset( $this->data[ $key ] ) || ! is_array( $this->data[ $key ] ) ) {
			return array();
		}
		$ids = array();
		foreach ( array_slice( $this->data[ $key ], 0, max( 1, $max ) ) as $value ) {
			if ( is_scalar( $value ) && is_numeric( $value ) && absint( $value ) > 0 ) {
				$ids[] = absint( $value );
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * A list of lines of plain text.
	 *
	 * @return array<int,string>
	 */
	public function strings( string $key, int $max = 500 ): array {
		if ( ! isset( $this->data[ $key ] ) || ! is_array( $this->data[ $key ] ) ) {
			return array();
		}
		$values = array();
		foreach ( array_slice( $this->data[ $key ], 0, max( 1, $max ) ) as $value ) {
			if ( is_string( $value ) && strlen( $value ) <= self::DEFAULT_MAX ) {
				$values[] = sanitize_text_field( $value );
			}
		}
		return $values;
	}

	/**
	 * The named values that were sent as single lines of plain text, for code that takes a filter array.
	 * Names that are missing, or hold a list, are left out.
	 *
	 * @param array<int,string> $keys Names to read.
	 * @return array<string,string>
	 */
	public function only( array $keys ): array {
		$out = array();
		foreach ( $keys as $key ) {
			if ( null !== $this->scalar( $key, self::DEFAULT_MAX ) ) {
				$out[ $key ] = $this->string( $key );
			}
		}
		return $out;
	}

	/** A cookie, as a single line of plain text. */
	public static function cookie( string $name, string $fallback = '' ): string {
		if ( ! isset( $_COOKIE[ $name ] ) || ! is_string( $_COOKIE[ $name ] ) ) {
			return $fallback;
		}
		return sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) );
	}

	/** Whether a cookie was sent. */
	public static function has_cookie( string $name ): bool {
		return isset( $_COOKIE[ $name ] );
	}

	/** A value PHP or the web server provides, such as SERVER_SOFTWARE, as a single line of plain text. */
	public static function server( string $name, string $fallback = '' ): string {
		if ( ! isset( $_SERVER[ $name ] ) || ! is_string( $_SERVER[ $name ] ) ) {
			return $fallback;
		}
		return sanitize_text_field( wp_unslash( $_SERVER[ $name ] ) );
	}

	/** A request header, as a single line of plain text. Header is given as sent, for example Accept-Language. */
	public static function header( string $name, string $fallback = '' ): string {
		return self::server( 'HTTP_' . strtoupper( str_replace( '-', '_', $name ) ), $fallback );
	}

	/** The address the request came from, or an empty string when it is missing or is not an IP address. */
	public static function ip(): string {
		$ip = self::server( 'REMOTE_ADDR' );
		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/** The HTTP method, in capitals. A method that is missing or unknown counts as GET. */
	public static function method(): string {
		$method = strtoupper( self::server( 'REQUEST_METHOD', 'GET' ) );
		return in_array( $method, self::METHODS, true ) ? $method : 'GET';
	}

	/**
	 * Whether the request used one of the given methods.
	 *
	 * @param string|array<int,string> $methods One method or several, in any case.
	 */
	public static function is_method( $methods ): bool {
		return in_array( self::method(), array_map( 'strtoupper', (array) $methods ), true );
	}

	public static function is_get(): bool {
		return 'GET' === self::method();
	}

	public static function is_post(): bool {
		return 'POST' === self::method();
	}

	public static function is_put(): bool {
		return 'PUT' === self::method();
	}

	public static function is_patch(): bool {
		return 'PATCH' === self::method();
	}

	public static function is_delete(): bool {
		return 'DELETE' === self::method();
	}

	public static function is_head(): bool {
		return 'HEAD' === self::method();
	}

	public static function is_options(): bool {
		return 'OPTIONS' === self::method();
	}

	/** Whether the method only reads (GET, HEAD or OPTIONS) and so must not change anything. */
	public static function is_safe(): bool {
		return self::is_method( array( 'GET', 'HEAD', 'OPTIONS' ) );
	}

	/** Whether this is an admin-ajax request. */
	public static function is_ajax(): bool {
		return wp_doing_ajax();
	}

	/** Whether this is a REST API request. */
	public static function is_rest(): bool {
		return defined( 'REST_REQUEST' ) && REST_REQUEST;
	}

	/** Whether this runs from WP-CLI. */
	public static function is_cli(): bool {
		return defined( 'WP_CLI' ) && WP_CLI;
	}

	/** A value as a string, or null when it is missing, is a list or is longer than the limit. */
	private function scalar( string $key, int $max ): ?string {
		if ( ! isset( $this->data[ $key ] ) || ! is_string( $this->data[ $key ] ) ) {
			return null;
		}
		$value = $this->data[ $key ];
		if ( $max > 0 && mb_strlen( $value, 'UTF-8' ) > $max ) {
			return null;
		}
		return $value;
	}

	/**
	 * Clean every value of an array: no NUL bytes, no invalid UTF-8, strings only.
	 *
	 * @param mixed $values Values, at any depth.
	 * @return array<string,mixed>
	 */
	private static function scrub_all( $values ): array {
		return is_array( $values ) ? map_deep( $values, array( __CLASS__, 'scrub' ) ) : array();
	}

	/**
	 * Clean one value.
	 *
	 * @param mixed $value Value.
	 */
	public static function scrub( $value ): string {
		return is_scalar( $value ) ? wp_kses_no_null( wp_check_invalid_utf8( (string) $value ) ) : '';
	}
}
