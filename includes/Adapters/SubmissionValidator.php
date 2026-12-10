<?php
namespace InquiryWarden\Adapters;

defined( 'ABSPATH' ) || exit;

/**
 * Validates the normalized submission contract (see AdapterInterface docblock).
 */
final class SubmissionValidator {

	/**
	 * @param array<string,mixed> $s
	 * @return true|\WP_Error
	 */
	public static function validate( array $s ) {
		foreach ( array( 'builder', 'external_form_id' ) as $required ) {
			if ( ! isset( $s[ $required ] ) || '' === trim( (string) $s[ $required ] ) ) {
				return new \WP_Error( 'inqw_invalid_submission', 'Missing ' . $required );
			}
		}
		if ( ! isset( $s['fields'] ) || ! is_array( $s['fields'] ) ) {
			return new \WP_Error( 'inqw_invalid_submission', 'fields must be an array' );
		}
		foreach ( $s['fields'] as $f ) {
			if ( ! is_array( $f ) || ! isset( $f['key'] ) || '' === (string) $f['key'] || ! array_key_exists( 'value', $f ) ) {
				return new \WP_Error( 'inqw_invalid_submission', 'Each field needs key and value' );
			}
			if ( ! is_scalar( $f['value'] ) && ! is_array( $f['value'] ) ) {
				return new \WP_Error( 'inqw_invalid_submission', 'Field value must be scalar or array' );
			}
		}
		if ( isset( $s['submitted_at'] ) && ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $s['submitted_at'] ) ) {
			return new \WP_Error( 'inqw_invalid_submission', 'submitted_at must be a UTC MySQL datetime' );
		}
		return true;
	}
}
