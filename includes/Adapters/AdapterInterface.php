<?php
namespace InquiryWarden\Adapters;

defined( 'ABSPATH' ) || exit;

/**
 * Contract every form-builder adapter implements (Feature 2 / SDK Feature 81).
 *
 * Form descriptor (array returned by discover_forms / get_form):
 *   external_id string  required  builder's own form id
 *   name        string  required
 *   status      string  active|draft|trashed
 *   fields      array   list of [ key, label, type, required(bool) ] (may be empty if builder does not expose them)
 *   locations   array   list of [ post_id(int|null), url(string), source(string) ] (may be empty)
 *   settings    array   non-sensitive settings used only for change hashing
 *
 * Normalized submission (array passed to the recorder):
 *   builder, external_form_id, external_submission_id(?string),
 *   fields: list of [ key, label, type, value ]  (value string|array)
 *   submitted_at (UTC mysql datetime), source_url(?string),
 *   meta (array: ip, user_agent, ... only if privacy settings allow),
 *   attachments: list of [ name, path(?string), mime(?string), size(int) ]
 *   is_synthetic bool
 */
interface AdapterInterface {

	/** Stable machine slug, e.g. "cf7". */
	public function slug(): string;

	public function label(): string;

	/** Official plugin source URL (wordpress.org or vendor). */
	public function official_source(): string;

	/** Is the underlying form-builder plugin active and usable? */
	public function is_available(): bool;

	/** Installed version of the form-builder plugin, if known. */
	public function version(): ?string;

	/**
	 * Capability flags honestly describing what this adapter can do.
	 * Allowed: discover, fields, locations, capture, attachments, errors, test_submit, notification_settings.
	 *
	 * @return string[]
	 */
	public function capabilities(): array;

	/** @return array<int,array<string,mixed>> form descriptors */
	public function discover_forms(): array;

	/** @return array<string,mixed>|null form descriptor */
	public function get_form( string $external_id ): ?array;

	/**
	 * Attach to the builder's official hooks. $recorder receives a normalized submission array.
	 *
	 * @param callable $recorder function( array $normalized_submission ): void
	 */
	public function register_capture_hooks( callable $recorder ): void;

	/**
	 * Attach to the builder's official hooks that signal form changes
	 * (saved/deleted) so discovery can re-run. $on_change receives builder slug.
	 *
	 * @param callable $on_change function( string $slug ): void
	 */
	public function register_change_hooks( callable $on_change ): void;
}
