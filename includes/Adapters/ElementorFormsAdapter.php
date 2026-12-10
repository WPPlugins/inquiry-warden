<?php
namespace InquiryWarden\Adapters;

use InquiryWarden\Database\Db;
defined( 'ABSPATH' ) || exit;

/**
 * Elementor Pro Forms adapter. A form is a "form" widget inside a post's Elementor data (`_elementor_data` post meta), so a
 * form is identified by the post and the widget: "POSTID-WIDGETID". Fields and email settings are the widget's own settings;
 * submissions are captured on its official `elementor_pro/forms/new_record` action, which fires once the form's actions
 * have run. Elementor draws the form on the server and names the inputs form_fields[ID].
 */
final class ElementorFormsAdapter extends AbstractAdapter {

	/** Field types that carry nothing the visitor typed. */
	private const SKIP = array( 'html', 'step', 'honeypot', 'recaptcha', 'recaptcha_v3', 'hcaptcha', 'turnstile', 'acceptance_ignored' );

	protected function plugin_file(): string {
		return 'elementor-pro/elementor-pro.php';
	}

	public function is_available(): bool {
		return parent::is_available() && defined( 'ELEMENTOR_PRO_VERSION' );
	}

	public function slug(): string {
		return 'elementor';
	}

	public function label(): string {
		return 'Elementor Forms';
	}

	public function official_source(): string {
		return 'https://elementor.com/pro/';
	}

	public function capabilities(): array {
		return array( 'discover', 'fields', 'locations', 'capture', 'attachments', 'notification_settings' );
	}

	/** @return array{0:int,1:string} post id and widget id of "POSTID-WIDGETID" */
	private function parts( string $external_id ): array {
		$bits = explode( '-', $external_id, 2 );
		return array( (int) ( $bits[0] ?? 0 ), (string) ( $bits[1] ?? '' ) );
	}

	/** @return array<string,mixed> */
	public function frontend_markers( string $external_id ): array {
		list( , $wid ) = $this->parts( $external_id );
		$wid           = preg_replace( '/[^A-Za-z0-9_]/', '', $wid );
		return array(
			'form_xpath'  => "//div[contains(concat(' ', normalize-space(@class), ' '), ' elementor-element-{$wid} ')]//form",
			'form_css'    => ".elementor-element-{$wid} form",
			'error_css'   => '.elementor-message-danger, .elementor-error',
			'wrap_css'    => '.elementor-field-group',
			'script_hint' => 'elementor',
			'protections' => array_values( array_intersect( array_column( $this->protections( $external_id ), 'type' ), \InquiryWarden\Testing\Protection::PAGE_TYPES ) ),
		);
	}

	/**
	 * Spam widgets the form has as fields (no keys are read, only yes/no).
	 *
	 * @return array<int,array{type:string,source:string}>
	 */
	public function protections( string $external_id ): array {
		$map = array(
			'recaptcha'    => 'recaptcha',
			'recaptcha_v3' => 'recaptcha',
			'hcaptcha'     => 'hcaptcha',
			'turnstile'    => 'turnstile',
		);
		$out = array();
		$w   = $this->widget( $external_id );
		foreach ( (array) ( $w['settings']['form_fields'] ?? array() ) as $f ) {
			$t = (string) ( $f['field_type'] ?? '' );
			if ( isset( $map[ $t ] ) ) {
				$out[] = array( 'type' => $map[ $t ], 'source' => 'form_field' );
			}
		}
		return $out;
	}

	/** @return array<string,mixed> the form widget (id, settings) or an empty array */
	private function widget( string $external_id ): array {
		list( $post_id, $wid ) = $this->parts( $external_id );
		foreach ( $this->widgets_in( $post_id ) as $w ) {
			if ( (string) $w['id'] === $wid ) {
				return $w;
			}
		}
		return array();
	}

	/** @return array<int,array<string,mixed>> every form widget of a post */
	private function widgets_in( int $post_id ): array {
		if ( $post_id <= 0 ) {
			return array();
		}
		$raw  = get_post_meta( $post_id, '_elementor_data', true );
		$data = is_string( $raw ) ? json_decode( $raw, true ) : (array) $raw;
		$out  = array();
		$walk = function ( array $els ) use ( &$walk, &$out ): void {
			foreach ( $els as $e ) {
				if ( ! is_array( $e ) ) {
					continue;
				}
				if ( 'widget' === ( $e['elType'] ?? '' ) && 'form' === ( $e['widgetType'] ?? '' ) ) {
					$out[] = array( 'id' => (string) ( $e['id'] ?? '' ), 'settings' => (array) ( $e['settings'] ?? array() ) );
				}
				if ( ! empty( $e['elements'] ) ) {
					$walk( (array) $e['elements'] );
				}
			}
		};
		$walk( is_array( $data ) ? $data : array() );
		return $out;
	}

	public function discover_forms(): array {
		$rows  = Db::results( "SELECT m.post_id, p.post_title, p.post_status, p.post_type FROM {wp:postmeta} m INNER JOIN {wp:posts} p ON p.ID = m.post_id WHERE m.meta_key = '_elementor_data' AND m.meta_value LIKE %s AND p.post_type NOT IN ('revision','nav_menu_item') LIMIT 2000", array( '%' . Db::like( '"widgetType":"form"' ) . '%' ) );
		$forms = array();
		foreach ( $rows as $row ) {
			$post_id = (int) $row->post_id;
			foreach ( $this->widgets_in( $post_id ) as $w ) {
				$ext    = $post_id . '-' . $w['id'];
				$fields = $this->fields_of( (array) $w['settings'] );
				$name   = trim( (string) ( $w['settings']['form_name'] ?? '' ) );
				$page   = 'publish' === $row->post_status && ! in_array( $row->post_type, array( 'elementor_library' ), true );
				$forms[ $ext ] = $this->descriptor(
					array(
						'external_id' => $ext,
						'name'        => '' !== $name ? $name : 'New Form',
						'status'      => 'trash' === $row->post_status ? 'trashed' : ( 'publish' === $row->post_status ? 'active' : 'draft' ),
						'fields'      => $fields,
						'settings'    => array( 'fields' => $fields, 'actions' => array_values( (array) ( $w['settings']['submit_actions'] ?? array() ) ) ),
						'locations'   => $page ? array( array( 'post_id' => $post_id, 'url' => (string) get_permalink( $post_id ), 'source' => 'builder' ) ) : array(),
					)
				);
			}
		}
		return array_values( $forms );
	}

	/** @return array<int,array<string,mixed>> */
	private function fields_of( array $settings ): array {
		$out = array();
		foreach ( (array) ( $settings['form_fields'] ?? array() ) as $f ) {
			$type = (string) ( $f['field_type'] ?? 'text' );
			$id   = (string) ( $f['custom_id'] ?? '' );
			if ( '' === $id || in_array( $type, self::SKIP, true ) ) {
				continue;
			}
			$label = trim( (string) ( $f['field_label'] ?? '' ) );
			$out[] = array(
				'key'        => $id,
				'label'      => '' !== $label ? $label : $id,
				'type'       => $type,
				'required'   => 'true' === (string) ( $f['required'] ?? '' ),
				'input_name' => 'form_fields[' . $id . ']',
			);
		}
		return $out;
	}

	/** Elementor shortcodes: [field id="name"] is an answer, [all-fields] lists every answer. */
	private function convert_tags( string $text, array $keys ): string {
		$text = (string) preg_replace( '/\[field\s+id=["\']?([A-Za-z0-9_\-]+)["\']?\s*\]/', '[$1]', $text );
		return str_replace( '[all-fields]', implode( '', array_map( static fn( $k ) => '[' . $k . ']', $keys ) ), $text );
	}

	/**
	 * Normalised notification mail settings (the form's email action). Null when the form does not exist.
	 *
	 * @return array<string,mixed>|null
	 */
	public function mail_config( string $external_id ): ?array {
		$w = $this->widget( $external_id );
		if ( ! $w ) {
			return null;
		}
		$s    = (array) $w['settings'];
		$keys = array_column( $this->fields_of( $s ), 'key' );
		if ( ! in_array( 'email', (array) ( $s['submit_actions'] ?? array() ), true ) ) {
			return array( 'active' => false, 'recipient' => '', 'sender' => '', 'subject' => '', 'body' => '', 'headers' => '', 'fields' => $keys );
		}
		// Reply-To is the id of a form field (Elementor sends it only when that field holds a valid address), never free text.
		$reply_id = trim( (string) ( $s['email_reply_to'] ?? '' ) );
		$reply    = in_array( $reply_id, $keys, true ) ? '[' . $reply_id . ']' : '';
		// Elementor defaults: To the site admin, From the site address.
		$to   = trim( (string) ( $s['email_to'] ?? '' ) );
		$from = trim( (string) ( $s['email_from'] ?? '' ) );
		return array(
			'active'    => true,
			'recipient' => '' !== $to ? $this->convert_tags( $to, $keys ) : '[_site_admin_email]',
			'sender'    => '' !== $from ? $this->convert_tags( $from, $keys ) : '[_site_admin_email]',
			'subject'   => $this->convert_tags( (string) ( $s['email_subject'] ?? '' ), $keys ),
			'body'      => $this->convert_tags( (string) ( $s['email_content'] ?? '[all-fields]' ), $keys ),
			'headers'   => '' !== $reply ? 'Reply-To: ' . $reply : '',
			'fields'    => $keys,
		);
	}

	/**
	 * Capture happens on `elementor_pro/forms/new_record`. Any error is swallowed and logged: the visitor's form must
	 * behave exactly as without us.
	 */
	public function register_capture_hooks( callable $recorder ): void {
		add_action(
			'elementor_pro/forms/new_record',
			function ( $record ) use ( $recorder ) {
				try {
					$settings = (array) $record->get( 'form_settings' );
					// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the post id only names the page the form is on.
					$post_id  = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
					$recorder( $this->normalize( array(
						'form_id' => $post_id . '-' . (string) ( $settings['id'] ?? '' ),
						'fields'  => (array) $record->get( 'fields' ),
					) ) );
				} catch ( \Throwable $e ) {
					\InquiryWarden\Logging\Logger::error( 'Elementor Forms capture failed: ' . $e->getMessage(), array(), 'integration', 'elementor_capture' );
				}
			},
			5,
			1
		);
	}

	/**
	 * Convert an Elementor form record into the normalized contract.
	 *
	 * @param array<string,mixed> $data form_id ("POSTID-WIDGETID") and fields (id => [ id, type, title, value, raw_value ])
	 * @return array<string,mixed>
	 */
	public function normalize( array $data ): array {
		$out         = array();
		$attachments = array();
		foreach ( (array) ( $data['fields'] ?? array() ) as $f ) {
			if ( ! is_array( $f ) || empty( $f['id'] ) || in_array( (string) ( $f['type'] ?? '' ), self::SKIP, true ) ) {
				continue;
			}
			$value = $f['raw_value'] ?? $f['value'] ?? '';
			if ( 'upload' === (string) ( $f['type'] ?? '' ) ) {
				// Elementor stores the upload as URLs inside the uploads folder (comma separated for several files).
				$names = array();
				foreach ( array_filter( array_map( 'trim', explode( ',', (string) ( $f['value'] ?? '' ) ) ) ) as $url ) {
					$file          = $this->file_of( $url );
					$attachments[] = $file;
					$names[]       = $file['name'];
				}
				$value = $names;
			}
			$out[] = array(
				'key'   => (string) $f['id'],
				'label' => '' !== trim( (string) ( $f['title'] ?? '' ) ) ? (string) $f['title'] : (string) $f['id'],
				'type'  => (string) ( $f['type'] ?? 'text' ),
				'value' => is_array( $value ) ? array_values( array_map( static fn( $v ) => is_scalar( $v ) ? (string) $v : '', $value ) ) : (string) $value,
			);
		}
		$referer = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';
		return array(
			'builder'                => $this->slug(),
			'external_form_id'       => (string) ( $data['form_id'] ?? '' ),
			'external_submission_id' => null,
			'fields'                 => $out,
			'submitted_at'           => gmdate( 'Y-m-d H:i:s' ),
			'source_url'             => '' !== $referer ? $referer : null,
			'meta'                   => array(
				'ip'         => isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '',
				'user_agent' => isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '',
			),
			'attachments'            => $attachments,
			'is_synthetic'           => false,
		);
	}

	/** @return array{name:string,path:?string,mime:?string,size:int} */
	private function file_of( string $url ): array {
		$up   = wp_upload_dir();
		$path = 0 === strpos( $url, (string) $up['baseurl'] ) ? (string) $up['basedir'] . substr( $url, strlen( (string) $up['baseurl'] ) ) : '';
		$ok   = '' !== $path && is_readable( $path );
		return array(
			'name' => basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ),
			'path' => $ok ? $path : null,
			'mime' => $ok ? ( wp_check_filetype( $path )['type'] ?: null ) : null,
			'size' => $ok ? (int) filesize( $path ) : 0,
		);
	}

	public function register_change_hooks( callable $on_change ): void {
		$slug = $this->slug();
		$fire = static function () use ( $on_change, $slug ) {
			$on_change( $slug );
		};
		// Elementor saves the page design (and with it the forms) through this action.
		add_action( 'elementor/editor/after_save', $fire );
		add_action( 'elementor/document/after_save', $fire );
	}
}
