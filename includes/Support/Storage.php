<?php
namespace InquiryWarden\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Protected storage under wp-content/uploads/inquiry-warden/ (temporary import
 * files, backed-up attachments). Files get opaque names; the folder has
 * deny-by-default rules for Apache/LiteSpeed plus an index.php. Servers that
 * ignore .htaccess (nginx) rely on the opaque names and on the fact that files
 * are only ever served through an authenticated downloader.
 */
final class Storage {

	public static function base_dir(): string {
		return trailingslashit( wp_upload_dir()['basedir'] ) . 'inquiry-warden/';
	}

	/** Create (if needed) and return a protected sub directory path with trailing slash. */
	public static function dir( string $sub ): string {
		$sub = trim( preg_replace( '#[^a-z0-9/_-]#', '', strtolower( $sub ) ), '/' );
		$dir = self::base_dir() . ( '' === $sub ? '' : $sub . '/' );
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		self::protect( self::base_dir() );
		if ( self::base_dir() !== $dir ) {
			self::protect( $dir );
		}
		return $dir;
	}

	private static function protect( string $dir ): void {
		$htaccess = $dir . '.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			file_put_contents( $htaccess, "# Inquiry Warden: no direct access.\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		$index = $dir . 'index.php';
		if ( ! file_exists( $index ) ) {
			file_put_contents( $index, "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
	}

	/**
	 * Is the protected folder reachable directly over HTTP? Writes a harmless probe file,
	 * requests it through the site's own URL, and removes it again. nginx ignores .htaccess,
	 * so on such servers the answer is usually "exposed" and the admin must add a rule.
	 *
	 * @return array{tested:bool,exposed:bool,rule:string}
	 */
	public static function probe_direct_access(): array {
		$name = 'probe-' . bin2hex( random_bytes( 8 ) ) . '.txt';
		$dir  = self::dir( 'probe' );
		$path = $dir . $name;
		$url  = trailingslashit( wp_upload_dir()['baseurl'] ) . 'inquiry-warden/probe/' . $name;
		$rule = 'location ^~ ' . trailingslashit( (string) wp_parse_url( wp_upload_dir()['baseurl'], PHP_URL_PATH ) ) . 'inquiry-warden/ { deny all; return 403; }';
		if ( false === file_put_contents( $path, 'inqw-probe' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return array(
				'tested' => false,
				'exposed' => false,
				'rule' => $rule,
			);
		}
		$resp = wp_remote_get( $url, array(
			'timeout' => 8,
			'redirection' => 0,
			'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter.
		) );
		wp_delete_file( $path );
		if ( is_wp_error( $resp ) ) {
			return array(
				'tested' => false,
				'exposed' => false,
				'rule' => $rule,
			);
		}
		$exposed = 200 === (int) wp_remote_retrieve_response_code( $resp ) && false !== strpos( (string) wp_remote_retrieve_body( $resp ), 'inqw-probe' );
		return array(
			'tested' => true,
			'exposed' => $exposed,
			'rule' => $rule,
		);
	}

	/**
	 * Resolve a stored relative path inside the storage root; refuses traversal and symlink escapes.
	 */
	public static function resolve( string $relative ): ?string {
		$base = realpath( self::base_dir() );
		$full = realpath( self::base_dir() . ltrim( $relative, '/\\' ) );
		if ( false === $base || false === $full || 0 !== strpos( $full, $base . DIRECTORY_SEPARATOR ) ) {
			return null;
		}
		return $full;
	}

	/** Delete files older than $seconds in a sub directory (skips the protection files). */
	public static function purge_older_than( string $sub, int $seconds ): int {
		$dir = self::dir( $sub );
		$n   = 0;
		foreach ( (array) glob( $dir . '*' ) as $file ) {
			if ( is_file( $file ) && filemtime( $file ) < time() - $seconds ) {
				wp_delete_file( $file );
				++$n;
			}
		}
		return $n;
	}
}
