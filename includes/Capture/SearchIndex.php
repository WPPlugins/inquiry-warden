<?php
namespace InquiryWarden\Capture;

use InquiryWarden\Database\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Derives the indexed name / email / phone values for a submission (Feature 8 search).
 * Never-stored fields are skipped.
 */
final class SearchIndex {

	/**
	 * @param array<int,array<string,mixed>> $fields sanitized fields (with 'class').
	 */
	public static function index( int $submission_id, array $fields ): void {
		$name  = null;
		$email = null;
		$phone = null;
		foreach ( $fields as $f ) {
			if ( ! empty( $f['not_stored'] ) || ! is_string( $f['value'] ?? null ) || '' === trim( $f['value'] ) ) {
				continue;
			}
			$hay = strtolower( ( $f['key'] ?? '' ) . ' ' . ( $f['label'] ?? '' ) );
			$typ = strtolower( (string) ( $f['type'] ?? '' ) );
			$val = trim( $f['value'] );
			if ( null === $email && ( 'email' === $typ || false !== strpos( $hay, 'email' ) || false !== strpos( $hay, 'e-mail' ) ) && is_email( $val ) ) {
				$email = strtolower( $val );
			} elseif ( null === $phone && ( in_array( $typ, array( 'tel', 'phone' ), true ) || preg_match( '/phone|mobile|\btel\b/', $hay ) ) ) {
				$phone = $val;
			} elseif ( null === $name && preg_match( '/name/', $hay ) && ! preg_match( '/user(name)?|file|company/', $hay ) ) {
				$name = $val;
			}
		}
		Db::replace( 'submission_search', array(
			'submission_id' => $submission_id,
			'name'          => null === $name ? null : substr( $name, 0, 255 ),
			'email'         => null === $email ? null : substr( $email, 0, 255 ),
			'phone'         => null === $phone ? null : substr( $phone, 0, 60 ),
		) );
	}
}
