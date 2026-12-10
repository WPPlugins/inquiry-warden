<?php
namespace InquiryWarden\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Table definitions. Bump Migrator::SCHEMA_VERSION when changing anything here;
 * dbDelta is idempotent, so the full set is re-applied on upgrade.
 */
final class Schema {

	/** Names of the plugin's tables, as passed to table() and to Db. */
	public const KEYS = array(
		'forms',
		'form_locations',
		'form_changes',
		'submissions',
		'submission_search',
		'submission_notes',
		'submission_status_history',
		'submission_attachments',
		'jobs',
		'logs',
		'unsupported_forms',
		'test_runs',
		'test_checks',
		'mail_tests',
		'mail_events',
		'alerts',
		'alert_events',
		'form_views',
	);

	public static function table( string $name ): string {
		return Db::prefix() . 'inqw_' . $name;
	}

	/**
	 * @return string[] CREATE TABLE statements for dbDelta.
	 */
	public static function statements(): array {
		$c = Db::charset_collate();

		$forms    = self::table( 'forms' );
		$loc      = self::table( 'form_locations' );
		$changes  = self::table( 'form_changes' );
		$subs     = self::table( 'submissions' );
		$search   = self::table( 'submission_search' );
		$notes    = self::table( 'submission_notes' );
		$history  = self::table( 'submission_status_history' );
		$attach   = self::table( 'submission_attachments' );
		$jobs     = self::table( 'jobs' );
		$logs     = self::table( 'logs' );
		$unsup    = self::table( 'unsupported_forms' );
		$runs     = self::table( 'test_runs' );
		$checks   = self::table( 'test_checks' );
		$mailtests = self::table( 'mail_tests' );
		$mailevents = self::table( 'mail_events' );
		$alerts = self::table( 'alerts' );
		$alertev = self::table( 'alert_events' );
		$views   = self::table( 'form_views' );

		return array(
			"CREATE TABLE {$forms} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				builder VARCHAR(40) NOT NULL,
				external_id VARCHAR(100) NOT NULL,
				name VARCHAR(255) NOT NULL DEFAULT '',
				status VARCHAR(20) NOT NULL DEFAULT 'active',
				fields_json LONGTEXT NULL,
				fields_hash CHAR(40) NULL,
				settings_hash CHAR(40) NULL,
				monitoring_status VARCHAR(20) NOT NULL DEFAULT 'off',
				monitor_interval VARCHAR(20) NOT NULL DEFAULT 'daily',
				monitor_next_at DATETIME NULL,
				first_seen_at DATETIME NOT NULL,
				last_seen_at DATETIME NOT NULL,
				deleted_at DATETIME NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY builder_external (builder, external_id),
				KEY status (status),
				KEY monitor_due (monitoring_status, monitor_next_at)
			) {$c};",

			"CREATE TABLE {$loc} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				form_id BIGINT UNSIGNED NOT NULL,
				post_id BIGINT UNSIGNED NULL,
				url VARCHAR(2083) NOT NULL DEFAULT '',
				source VARCHAR(40) NOT NULL DEFAULT 'content',
				detected_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY form_id (form_id),
				KEY post_id (post_id)
			) {$c};",

			"CREATE TABLE {$changes} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				form_id BIGINT UNSIGNED NOT NULL,
				change_type VARCHAR(40) NOT NULL,
				detail_json LONGTEXT NULL,
				affects_monitoring TINYINT(1) NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY form_created (form_id, created_at)
			) {$c};",

			"CREATE TABLE {$unsup} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				builder VARCHAR(60) NOT NULL,
				plugin_version VARCHAR(40) NULL,
				reason VARCHAR(255) NOT NULL DEFAULT '',
				unavailable_json LONGTEXT NULL,
				manual_monitoring TINYINT(1) NOT NULL DEFAULT 0,
				planned TINYINT(1) NOT NULL DEFAULT 0,
				detected_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY builder (builder)
			) {$c};",

			"CREATE TABLE {$subs} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				form_id BIGINT UNSIGNED NOT NULL,
				builder VARCHAR(40) NOT NULL,
				external_submission_id VARCHAR(100) NULL,
				event_hash CHAR(64) NOT NULL,
				fields_json LONGTEXT NOT NULL,
				meta_json LONGTEXT NULL,
				source_url VARCHAR(2083) NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'unread',
				is_starred TINYINT(1) NOT NULL DEFAULT 0,
				is_archived TINYINT(1) NOT NULL DEFAULT 0,
				is_synthetic TINYINT(1) NOT NULL DEFAULT 0,
				duplicate_of BIGINT UNSIGNED NULL,
				duplicate_class VARCHAR(20) NULL,
				processing_status VARCHAR(30) NOT NULL DEFAULT 'captured',
				sync_status VARCHAR(20) NOT NULL DEFAULT 'local_only',
				submitted_at DATETIME NOT NULL,
				captured_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY event_hash (event_hash),
				KEY form_submitted (form_id, submitted_at),
				KEY submitted_at (submitted_at),
				KEY status_flags (status, is_archived, is_starred),
				KEY builder (builder)
			) {$c};",

			"CREATE TABLE {$search} (
				submission_id BIGINT UNSIGNED NOT NULL,
				name VARCHAR(255) NULL,
				email VARCHAR(255) NULL,
				phone VARCHAR(60) NULL,
				PRIMARY KEY  (submission_id),
				KEY email (email(100)),
				KEY name (name(100)),
				KEY phone (phone)
			) {$c};",

			"CREATE TABLE {$notes} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				submission_id BIGINT UNSIGNED NOT NULL,
				user_id BIGINT UNSIGNED NOT NULL,
				content TEXT NOT NULL,
				edit_history_json LONGTEXT NULL,
				created_at DATETIME NOT NULL,
				updated_at DATETIME NULL,
				PRIMARY KEY  (id),
				KEY submission_id (submission_id)
			) {$c};",

			"CREATE TABLE {$history} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				submission_id BIGINT UNSIGNED NOT NULL,
				user_id BIGINT UNSIGNED NULL,
				from_status VARCHAR(20) NULL,
				to_status VARCHAR(20) NOT NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY submission_id (submission_id)
			) {$c};",

			"CREATE TABLE {$attach} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				submission_id BIGINT UNSIGNED NOT NULL,
				original_name VARCHAR(255) NOT NULL,
				stored_path VARCHAR(500) NULL,
				mime_type VARCHAR(100) NULL,
				size_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
				sha256 CHAR(64) NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'referenced',
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY submission_id (submission_id)
			) {$c};",

			"CREATE TABLE {$jobs} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				job_type VARCHAR(60) NOT NULL,
				idempotency_key VARCHAR(100) NOT NULL,
				payload_json LONGTEXT NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'pending',
				attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				max_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 5,
				run_at DATETIME NOT NULL,
				locked_until DATETIME NULL,
				last_error TEXT NULL,
				created_at DATETIME NOT NULL,
				finished_at DATETIME NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY idempotency_key (idempotency_key),
				KEY due (status, run_at)
			) {$c};",

			"CREATE TABLE {$runs} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				form_id BIGINT UNSIGNED NOT NULL,
				run_type VARCHAR(20) NOT NULL DEFAULT 'manual',
				engine VARCHAR(20) NOT NULL DEFAULT 'basic',
				status VARCHAR(20) NOT NULL DEFAULT 'running',
				summary_json LONGTEXT NULL,
				error_message VARCHAR(500) NULL,
				triggered_by BIGINT UNSIGNED NULL,
				parent_run_id BIGINT UNSIGNED NULL,
				trigger_json TEXT NULL,
				started_at DATETIME NOT NULL,
				finished_at DATETIME NULL,
				duration_ms INT UNSIGNED NULL,
				PRIMARY KEY  (id),
				KEY form_started (form_id, started_at),
				KEY status (status)
			) {$c};",

			"CREATE TABLE {$checks} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				run_id BIGINT UNSIGNED NOT NULL,
				check_key VARCHAR(40) NOT NULL,
				location_url VARCHAR(2083) NULL,
				status VARCHAR(10) NOT NULL,
				title VARCHAR(200) NOT NULL DEFAULT '',
				message VARCHAR(500) NOT NULL DEFAULT '',
				evidence_json LONGTEXT NULL,
				duration_ms INT UNSIGNED NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY run_id (run_id)
			) {$c};",

			"CREATE TABLE {$mailtests} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				recipient_masked VARCHAR(190) NOT NULL DEFAULT '',
				token CHAR(12) NOT NULL DEFAULT '',
				status VARCHAR(12) NOT NULL DEFAULT 'failed',
				category VARCHAR(24) NOT NULL DEFAULT 'unknown',
				error_message VARCHAR(500) NULL,
				transport VARCHAR(20) NOT NULL DEFAULT '',
				host VARCHAR(120) NOT NULL DEFAULT '',
				port INT UNSIGNED NOT NULL DEFAULT 0,
				encryption VARCHAR(10) NOT NULL DEFAULT '',
				duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
				confirm_hash CHAR(64) NULL,
				confirmed_at DATETIME NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY created (created_at),
				KEY confirm_hash (confirm_hash)
			) {$c};",

			"CREATE TABLE {$mailevents} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				form_id BIGINT UNSIGNED NOT NULL,
				status VARCHAR(12) NOT NULL DEFAULT 'failed',
				category VARCHAR(24) NOT NULL DEFAULT 'unknown',
				error_message VARCHAR(500) NULL,
				recipient_hint VARCHAR(190) NOT NULL DEFAULT '',
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY form_created (form_id, created_at)
			) {$c};",

			"CREATE TABLE {$views} (
				form_id BIGINT UNSIGNED NOT NULL,
				day DATE NOT NULL,
				views INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (form_id, day),
				KEY day (day)
			) {$c};",

			"CREATE TABLE {$alerts} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				form_id BIGINT UNSIGNED NOT NULL,
				kind VARCHAR(40) NOT NULL,
				severity VARCHAR(10) NOT NULL DEFAULT 'warning',
				title VARCHAR(190) NOT NULL,
				message VARCHAR(500) NOT NULL DEFAULT '',
				status VARCHAR(10) NOT NULL DEFAULT 'open',
				dedupe_key CHAR(40) NOT NULL,
				occurrences INT UNSIGNED NOT NULL DEFAULT 1,
				first_at DATETIME NOT NULL,
				last_at DATETIME NOT NULL,
				resolved_at DATETIME NULL,
				delivery_json TEXT NULL,
				recovery_json TEXT NULL,
				assigned_to BIGINT UNSIGNED NULL,
				assigned_at DATETIME NULL,
				acknowledged_by BIGINT UNSIGNED NULL,
				acknowledged_at DATETIME NULL,
				escalation_level TINYINT UNSIGNED NOT NULL DEFAULT 0,
				escalated_at DATETIME NULL,
				PRIMARY KEY  (id),
				KEY dedupe (dedupe_key, status),
				KEY status_last (status, last_at)
			) {$c};",

			"CREATE TABLE {$alertev} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				alert_id BIGINT UNSIGNED NOT NULL,
				event VARCHAR(24) NOT NULL,
				detail VARCHAR(300) NOT NULL DEFAULT '',
				user_id BIGINT UNSIGNED NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY alert_time (alert_id, created_at)
			) {$c};",

			"CREATE TABLE {$logs} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				level VARCHAR(10) NOT NULL,
				category VARCHAR(30) NOT NULL DEFAULT 'integration',
				source VARCHAR(60) NOT NULL DEFAULT '',
				message TEXT NOT NULL,
				context_json LONGTEXT NULL,
				form_id BIGINT UNSIGNED NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY created_at (created_at),
				KEY level_cat (level, category),
				KEY form_id (form_id)
			) {$c};",
		);
	}
}
