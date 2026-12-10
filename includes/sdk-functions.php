<?php
/**
 * Feature 81: public procedural helpers of the Inquiry Warden SDK (version 1.0).
 *
 * @package InquiryWarden
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'inqw_register_check' ) ) {
	/**
	 * Register a custom check that runs in the form test of every page where the form was found.
	 * Call it from an action hooked to `inqw_register_checks`.
	 *
	 * The callback receives array{url:string, html:string, form_html:string, markers:array, fields:array} and returns
	 * array{status:'pass'|'warn'|'fail', message:string, title?:string, evidence?:array<string,scalar>}.
	 *
	 * @param string   $key   2-30 characters: a-z, 0-9, underscore. Stored as "custom_<key>".
	 * @param string   $title Short name shown in test results.
	 * @param callable $cb    The check.
	 * @return bool True when registered.
	 */
	function inqw_register_check( string $key, string $title, callable $cb ): bool {
		return \InquiryWarden\Sdk::register_check( $key, $title, $cb );
	}
}

if ( ! function_exists( 'inqw_sdk_version' ) ) {
	/** @return string The SDK version (major.minor). */
	function inqw_sdk_version(): string {
		return \InquiryWarden\Sdk::VERSION;
	}
}
