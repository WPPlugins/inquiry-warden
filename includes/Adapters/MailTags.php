<?php
namespace InquiryWarden\Adapters;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a form builder's own merge/smart tags into the bracket tags the email settings check understands:
 * a field becomes [key], the site admin address becomes [_site_admin_email], the site title [_site_title].
 * "All fields" tags become every field, so a message that lists all answers is recognised as such.
 * Any other tag (page title, user IP, date ...) is left as it is, in braces, so it is never reported as a missing field.
 */
final class MailTags {

	public const WPFORMS = 'wpforms';
	public const FLUENT  = 'fluent';
	public const NINJA   = 'ninja';
	public const FORMINATOR = 'forminator';
	public const GRAVITY    = 'gravity';

	/**
	 * @param string[] $field_keys keys of the form's fields, as used in the normalized submission
	 */
	public static function convert( string $text, string $style, array $field_keys ): string {
		$all = static fn(): string => implode( '', array_map( static fn( $k ) => '[' . $k . ']', $field_keys ) );
		return (string) preg_replace_callback(
			'/\{([^{}]+)\}/',
			static function ( array $m ) use ( $style, $all ): string {
				$tag = trim( $m[1] );
				switch ( $style ) {
					case self::WPFORMS:
						if ( 'admin_email' === $tag ) {
							return '[_site_admin_email]';
						}
						if ( 'site_name' === $tag ) {
							return '[_site_title]';
						}
						if ( 'all_fields' === $tag ) {
							return $all();
						}
						if ( preg_match( '/^field_id="?(\d+)"?/', $tag, $f ) ) {
							return '[field_' . $f[1] . ']';
						}
						return $m[0];
					case self::FLUENT:
						if ( 'wp.admin_email' === $tag ) {
							return '[_site_admin_email]';
						}
						if ( 'wp.site_title' === $tag ) {
							return '[_site_title]';
						}
						if ( 'all_data' === $tag || 0 === strpos( $tag, 'all_data.' ) ) {
							return $all();
						}
						if ( preg_match( '/^inputs\.([A-Za-z0-9_\-]+)/', $tag, $f ) ) {
							return '[' . $f[1] . ']';
						}
						return $m[0];
					case self::FORMINATOR:
						if ( 'admin_email' === $tag ) {
							return '[_site_admin_email]';
						}
						if ( in_array( $tag, array( 'site_title', 'site_name' ), true ) ) {
							return '[_site_title]';
						}
						if ( 'all_fields' === $tag ) {
							return $all();
						}
						// A field is its slug (email-1); a part of a composite field is slug-part (name-1-first-name).
						if ( preg_match( '/^([a-z]+(?:-[a-z]+)*-\d+)(?:-[a-z0-9_-]+)?$/', $tag, $f ) ) {
							return '[' . $f[1] . ']';
						}
						return $m[0];
					case self::GRAVITY:
						if ( 'admin_email' === $tag ) {
							return '[_site_admin_email]';
						}
						if ( in_array( $tag, array( 'blog_name', 'site_title' ), true ) ) {
							return '[_site_title]';
						}
						if ( 'all_fields' === $tag || 0 === strpos( $tag, 'all_fields:' ) ) {
							return $all();
						}
						// {Label:3} or {Label (Part):3.2}: the number after the last colon is the field id.
						if ( preg_match( '/:(\d+)(?:\.\d+)?(?::[a-z_,]+)?$/i', $tag, $f ) ) {
							return '[field_' . $f[1] . ']';
						}
						return $m[0];
					case self::NINJA:
						if ( in_array( $tag, array( 'system:admin_email', 'wp:admin_email', 'wp:site_email' ), true ) ) {
							return '[_site_admin_email]';
						}
						if ( in_array( $tag, array( 'system:site_title', 'wp:site_title' ), true ) ) {
							return '[_site_title]';
						}
						if ( in_array( $tag, array( 'all_fields', 'fields_table', 'all_fields_table' ), true ) ) {
							return $all();
						}
						if ( preg_match( '/^field:([A-Za-z0-9_\-]+)/', $tag, $f ) ) {
							return '[' . $f[1] . ']';
						}
						return $m[0];
				}
				return $m[0];
			},
			$text
		);
	}
}
