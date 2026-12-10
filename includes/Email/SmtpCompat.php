<?php
namespace InquiryWarden\Email;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 32: how does this site send email? Read-only; sends nothing, reads no credentials.
 */
final class SmtpCompat {

	/** Well-known mail plugins by plugin folder. */
	public const CATALOGUE = array(
		'wp-mail-smtp'               => 'WP Mail SMTP',
		'wp-mail-smtp-pro'           => 'WP Mail SMTP Pro',
		'fluent-smtp'                => 'FluentSMTP',
		'post-smtp'                  => 'Post SMTP',
		'easy-wp-smtp'               => 'Easy WP SMTP',
		'smtp-mailer'                => 'SMTP Mailer',
		'gmail-smtp'                 => 'Gmail SMTP',
		'wp-smtp'                    => 'WP SMTP',
		'mailgun'                    => 'Mailgun',
		'sendgrid-email-delivery-simplified' => 'SendGrid',
		'mailin'                     => 'Brevo (Sendinblue)',
		'woocommerce-sendinblue-newsletter-subscription' => 'Brevo',
		'mailpoet'                   => 'MailPoet',
		'wp-ses'                     => 'WP SES',
		'amazon-ses'                 => 'Amazon SES',
		'postmark-approved-wordpress-plugin' => 'Postmark',
		'sparkpost'                  => 'SparkPost',
		'mailjet-for-wordpress'      => 'Mailjet',
		'suremails'                  => 'SureMail',
	);

	/** @return array<string,mixed> */
	public static function report(): array {
		$active = (array) get_option( 'active_plugins', array() );
		$net    = is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) : array();
		$files  = array_merge( array_map( static fn( $f ) => array( (string) $f, false ), $active ), array_map( static fn( $f ) => array( (string) $f, true ), $net ) );
		$plugins = array();
		foreach ( $files as $pair ) {
			$folder = strtolower( (string) strtok( $pair[0], '/' ) );
			if ( isset( self::CATALOGUE[ $folder ] ) ) {
				$plugins[] = array(
					'slug' => $folder,
					'name' => self::CATALOGUE[ $folder ],
					'file' => $pair[0],
					'network' => $pair[1],
				);
			}
		}

		$wp_mail = self::wp_mail_origin();
		$filters = array(
			'pre_wp_mail' => has_filter( 'pre_wp_mail' ),
			'from'        => has_filter( 'wp_mail_from' ),
			'from_name'   => has_filter( 'wp_mail_from_name' ),
		);
		$filters = array_map( static fn( $v ) => false !== $v, $filters );
		$last    = MailTest::recent( 1 );
		$last    = $last ? array(
			'status' => $last[0]['status'],
			'category' => $last[0]['category'],
			'transport' => $last[0]['transport'],
			'at' => $last[0]['created_at'],
		) : null;

		$items = array();
		$add   = static function ( string $key, string $status, string $title, string $message ) use ( &$items ): void {
			$items[] = array(
				'key' => $key,
				'status' => $status,
				'title' => $title,
				'message' => $message,
			);
		};
		$title = __( 'Mail plugin', 'inquiry-warden' );
		$n     = count( $plugins );
		if ( 0 === $n ) {
			$add( 'mail_plugin', 'warn', $title, __( 'No mail or SMTP plugin was found. WordPress uses the server\'s own mail function, which many hosts block or which lands in spam. An SMTP plugin connected to a real mail account is more reliable.', 'inquiry-warden' ) );
		} elseif ( 1 === $n ) {
			/* translators: %s: plugin name */
			$add( 'mail_plugin', 'pass', $title, sprintf( __( '%s handles email sending.', 'inquiry-warden' ), $plugins[0]['name'] ) );
		} else {
			/* translators: %s: plugin names */
			$add( 'mail_plugin', 'warn', $title, sprintf( __( 'Several mail plugins are active (%s). They can fight over how email is sent. Keep only one.', 'inquiry-warden' ), implode( ', ', array_column( $plugins, 'name' ) ) ) );
		}
		$ftitle = __( 'Mail function', 'inquiry-warden' );
		if ( ! $wp_mail['replaced'] ) {
			$add( 'wp_mail_function', 'pass', $ftitle, __( 'WordPress\'s own mail function is in use.', 'inquiry-warden' ) );
		} elseif ( $wp_mail['by_plugin'] && isset( self::CATALOGUE[ strtolower( $wp_mail['by_plugin'] ) ] ) ) {
			/* translators: %s: plugin name */
			$add( 'wp_mail_function', 'pass', $ftitle, sprintf( __( 'The mail function is replaced by %s. Errors may be reported only in that plugin\'s own log.', 'inquiry-warden' ), self::CATALOGUE[ strtolower( $wp_mail['by_plugin'] ) ] ) );
		} else {
			/* translators: %s: plugin or file hint */
			$add( 'wp_mail_function', 'warn', $ftitle, sprintf( __( 'The mail function is replaced by code outside WordPress (%s). Email results and errors may not be visible to this plugin.', 'inquiry-warden' ), $wp_mail['file_hint'] ?: __( 'unknown source', 'inquiry-warden' ) ) );
		}
		if ( $filters['pre_wp_mail'] ) {
			$add( 'hooks', 'warn', __( 'Mail hooks', 'inquiry-warden' ), __( 'Something intercepts email before it is sent (the pre_wp_mail filter). Emails may be skipped or sent by another system.', 'inquiry-warden' ) );
		} elseif ( $filters['from'] || $filters['from_name'] ) {
			$add( 'hooks', 'pass', __( 'Mail hooks', 'inquiry-warden' ), __( 'The sender address or name is changed by a plugin or theme. A forced From address overrides what each form sets.', 'inquiry-warden' ) );
		} else {
			$add( 'hooks', 'pass', __( 'Mail hooks', 'inquiry-warden' ), __( 'No plugin intercepts email or forces the sender.', 'inquiry-warden' ) );
		}
		$ltitle = __( 'Last mail test', 'inquiry-warden' );
		if ( ! $last ) {
			$add( 'last_test', 'warn', $ltitle, __( 'No test email has been sent yet. Use the Email test below.', 'inquiry-warden' ) );
		} elseif ( 'accepted' === $last['status'] ) {
			$add( 'last_test', 'pass', $ltitle, __( 'The last test email was accepted by the mail system.', 'inquiry-warden' ) );
		} else {
			$add( 'last_test', 'fail', $ltitle, MailTest::advice( (string) $last['category'] ) );
		}

		return array(
			'plugins' => $plugins,
			'wp_mail' => $wp_mail,
			'filters' => $filters,
			'last_test' => $last,
			'findings' => $items,
		);
	}

	/**
	 * Is wp_mail() defined by WordPress core? Paths are reduced to a plugin folder or file name.
	 *
	 * @return array{replaced:bool,by_plugin:?string,file_hint:string}
	 */
	public static function wp_mail_origin(): array {
		try {
			$file = (string) ( new \ReflectionFunction( 'wp_mail' ) )->getFileName();
		} catch ( \Throwable $e ) {
			return array(
				'replaced' => false,
				'by_plugin' => null,
				'file_hint' => '',
			);
		}
		$norm = wp_normalize_path( $file );
		if ( 0 === strpos( $norm, wp_normalize_path( ABSPATH . WPINC ) . '/' ) ) {
			return array(
				'replaced' => false,
				'by_plugin' => null,
				'file_hint' => '',
			);
		}
		$plugin = null;
		$hint   = basename( $norm );
		foreach ( array(
			'WP_PLUGIN_DIR' => 'plugins',
			'WPMU_PLUGIN_DIR' => 'mu-plugins',
		) as $const => $label ) {
			if ( defined( $const ) ) {
				$base = trailingslashit( wp_normalize_path( constant( $const ) ) );
				if ( 0 === strpos( $norm, $base ) ) {
					$rel    = substr( $norm, strlen( $base ) );
					$plugin = strtolower( (string) strtok( $rel, '/' ) );
					$hint   = $label . '/' . $rel;
					break;
				}
			}
		}
		return array(
			'replaced' => true,
			'by_plugin' => $plugin,
			'file_hint' => $hint,
		);
	}
}
