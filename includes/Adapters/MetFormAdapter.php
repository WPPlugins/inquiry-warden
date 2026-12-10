<?php
namespace InquiryWarden\Adapters;

use InquiryWarden\Database\Db;
defined( 'ABSPATH' ) || exit;

/**
 * MetForm adapter. Forms are the `metform-form` posts (built with Elementor): the fields are the Elementor widgets whose
 * type starts with `mf-`, the email settings are in the `metform_form__form_setting` post meta, and submissions are captured
 * on its official `metform_after_store_form_data` action, which fires once MetForm has handled the entry. MetForm draws the
 * form on the server, with inputs named after the field (mf-...), so the basic check sees the fields.
 */
final class MetFormAdapter extends AbstractAdapter {

	public const POST_TYPE = 'metform-form';

	/** Widgets that are no answer the visitor gives. */
	private const SKIP = array( 'mf-button', 'mf-recaptcha', 'mf-simple-captcha', 'mf-hcaptcha', 'mf-turnstile', 'mf-step', 'mf-step-start', 'mf-step-end', 'mf-text-ignored' );

	protected function plugin_file(): string {
		return 'metform/metform.php';
	}

	public function is_available(): bool {
		return parent::is_available() && post_type_exists( self::POST_TYPE );
	}

	public function slug(): string {
		return 'metform';
	}

	public function label(): string {
		return 'MetForm';
	}

	public function official_source(): string {
		return 'https://wordpress.org/plugins/metform/';
	}

	public function capabilities(): array {
		return array( 'discover', 'fields', 'locations', 'capture', 'attachments', 'notification_settings' );
	}

	/** @return array<string,mixed> */
	public function frontend_markers( string $external_id ): array {
		$id = preg_replace( '/[^0-9]/', '', $external_id );
		return array(
			'form_xpath'  => "//div[@data-form-id='{$id}']//form",
			'form_css'    => "div[data-form-id='{$id}'] form",
			'error_css'   => '.mf-error-message, .mf-error',
			'wrap_css'    => '.mf-input-wrapper',
			'script_hint' => 'metform',
			'protections' => array_values( array_intersect( array_column( $this->protections( $external_id ), 'type' ), \InquiryWarden\Testing\Protection::PAGE_TYPES ) ),
		);
	}

	/**
	 * Spam widget the form uses: reCAPTCHA when enabled in the form settings, or a captcha field (no keys are read).
	 *
	 * @return array<int,array{type:string,source:string}>
	 */
	public function protections( string $external_id ): array {
		$id = (int) preg_replace( '/[^0-9]/', '', $external_id );
		if ( $id <= 0 ) {
			return array();
		}
		$out = array();
		$s   = $this->settings_of( $id );
		if ( ! empty( $s['mf_recaptcha'] ) || ! empty( $s['enable_recaptcha'] ) ) {
			$out[] = array( 'type' => 'recaptcha', 'source' => 'form_setting' );
		}
		foreach ( $this->widgets_of( $id ) as $w ) {
			if ( 'mf-simple-captcha' === $w['widgetType'] ) {
				$out[] = array( 'type' => 'quiz', 'source' => 'form_field' );
			}
		}
		return $out;
	}

	/** @return array<string,mixed> */
	private function settings_of( int $id ): array {
		$s = get_post_meta( $id, 'metform_form__form_setting', true );
		return is_array( $s ) ? $s : array();
	}

	/** @return array<int,array<string,mixed>> every Elementor widget of the form (widgetType, settings) */
	private function widgets_of( int $id ): array {
		$raw  = get_post_meta( $id, '_elementor_data', true );
		$data = is_string( $raw ) ? json_decode( $raw, true ) : (array) $raw;
		$out  = array();
		$walk = function ( array $els ) use ( &$walk, &$out ): void {
			foreach ( $els as $e ) {
				if ( ! is_array( $e ) ) {
					continue;
				}
				if ( 'widget' === ( $e['elType'] ?? '' ) && 0 === strpos( (string) ( $e['widgetType'] ?? '' ), 'mf-' ) ) {
					$out[] = array( 'widgetType' => (string) $e['widgetType'], 'settings' => (array) ( $e['settings'] ?? array() ) );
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
		if ( ! post_type_exists( self::POST_TYPE ) ) {
			return array();
		}
		$forms = array();
		foreach ( get_posts( array( 'post_type' => self::POST_TYPE, 'post_status' => array( 'publish', 'draft', 'private', 'pending', 'trash' ), 'numberposts' => 1000, 'orderby' => 'ID', 'order' => 'ASC' ) ) as $post ) {
			$fields = $this->fields_of( (int) $post->ID );
			$forms[ (string) $post->ID ] = $this->descriptor(
				array(
					'external_id' => (string) $post->ID,
					'name'        => (string) $post->post_title,
					'status'      => 'trash' === $post->post_status ? 'trashed' : ( 'publish' === $post->post_status ? 'active' : 'draft' ),
					'fields'      => $fields,
					'settings'    => array( 'fields' => $fields ),
					'locations'   => array(),
				)
			);
		}
		$this->attach_locations( $forms );
		return array_values( $forms );
	}

	/** @return array<int,array<string,mixed>> */
	private function fields_of( int $id ): array {
		$out = array();
		foreach ( $this->widgets_of( $id ) as $w ) {
			$s    = $w['settings'];
			$name = (string) ( $s['mf_input_name'] ?? '' );
			if ( '' === $name || in_array( $w['widgetType'], self::SKIP, true ) ) {
				continue;
			}
			$label = trim( (string) ( $s['mf_input_label'] ?? '' ) );
			$out[] = array(
				'key'        => $name,
				'label'      => '' !== $label ? $label : $name,
				'type'       => substr( $w['widgetType'], 3 ),
				'required'   => 'yes' === (string) ( $s['mf_input_required'] ?? '' ),
				'input_name' => $name,
			);
		}
		return $out;
	}

	/**
	 * Normalised notification mail settings. MetForm tags are [field-name]; the message always carries every answer.
	 * Null when the form does not exist.
	 *
	 * @return array<string,mixed>|null
	 */
	public function mail_config( string $external_id ): ?array {
		$id   = (int) preg_replace( '/[^0-9]/', '', $external_id );
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post || self::POST_TYPE !== $post->post_type ) {
			return null;
		}
		$keys = array_column( $this->fields_of( $id ), 'key' );
		$s    = $this->settings_of( $id );
		if ( empty( $s['enable_admin_notification'] ) ) {
			return array(
				'active'    => false,
				'recipient' => '',
				'sender'    => '',
				'subject'   => '',
				'body'      => '',
				'headers'   => '',
				'fields'    => $keys,
			);
		}
		$reply = trim( (string) ( $s['admin_email_reply_to'] ?? '' ) );
		return array(
			'active'    => true,
			'recipient' => (string) ( $s['admin_email_to'] ?? '' ),
			'sender'    => (string) ( $s['admin_email_from'] ?? '' ),
			'subject'   => (string) ( $s['admin_email_subject'] ?? '' ),
			// MetForm appends the table of every answer to the message itself.
			'body'      => (string) ( $s['admin_email_body'] ?? '' ) . implode( '', array_map( static fn( $k ) => '[' . $k . ']', $keys ) ),
			'headers'   => '' !== $reply ? 'Reply-To: ' . $reply : '',
			'fields'    => $keys,
		);
	}

	/**
	 * Find posts that embed each form (the [metform form_id=] shortcode, or the Elementor widget).
	 *
	 * @param array<string,array<string,mixed>> $forms keyed by external id (modified in place).
	 */
	private function attach_locations( array &$forms ): void {
		if ( ! $forms ) {
			return;
		}
		$like_code = '%' . Db::like( '[metform' ) . '%';
		$rows      = Db::results( "SELECT ID, post_content FROM {wp:posts} WHERE post_content LIKE %s AND post_status IN ('publish','private','draft','pending','future') AND post_type NOT IN ('revision','nav_menu_item','metform-form') LIMIT 1000", array( $like_code ) );
		foreach ( $rows as $row ) {
			if ( preg_match_all( '/\[metform\s+([^\]]*)\]/', (string) $row->post_content, $m ) ) {
				foreach ( $m[1] as $raw ) {
					$atts = shortcode_parse_atts( $raw );
					$ref  = is_array( $atts ) ? (string) ( $atts['form_id'] ?? $atts['id'] ?? '' ) : '';
					if ( isset( $forms[ $ref ] ) ) {
						$key = (int) $row->ID;
						$forms[ $ref ]['locations'][ $key ] = array(
							'post_id' => $key,
							'url'     => (string) get_permalink( $key ),
							'source'  => 'shortcode',
						);
					}
				}
			}
		}
		// The Elementor widget is stored in the page's Elementor data, not in its content.
		$like_widget = '%' . Db::like( '"widgetType":"metform"' ) . '%';
		$meta        = Db::results( "SELECT post_id, meta_value FROM {wp:postmeta} WHERE meta_key = '_elementor_data' AND meta_value LIKE %s LIMIT 1000", array( $like_widget ) );
		foreach ( $meta as $row ) {
			$data = json_decode( (string) $row->meta_value, true );
			$walk = function ( array $els ) use ( &$walk, &$forms, $row ): void {
				foreach ( $els as $e ) {
					if ( ! is_array( $e ) ) {
						continue;
					}
					$ref = 'widget' === ( $e['elType'] ?? '' ) && 'metform' === ( $e['widgetType'] ?? '' ) ? (string) ( $e['settings']['mf_form_id'] ?? '' ) : '';
					if ( '' !== $ref && isset( $forms[ $ref ] ) && 'publish' === get_post_status( (int) $row->post_id ) ) {
						$key = (int) $row->post_id;
						$forms[ $ref ]['locations'][ $key ] = array(
							'post_id' => $key,
							'url'     => (string) get_permalink( $key ),
							'source'  => 'builder',
						);
					}
					if ( ! empty( $e['elements'] ) ) {
						$walk( (array) $e['elements'] );
					}
				}
			};
			if ( is_array( $data ) ) {
				$walk( $data );
			}
		}
		foreach ( $forms as $id => $form ) {
			$forms[ $id ]['locations'] = array_values( $form['locations'] );
		}
	}

	/**
	 * Capture happens on `metform_after_store_form_data`. Any error is swallowed and logged: the visitor's form must
	 * behave exactly as without us.
	 */
	public function register_capture_hooks( callable $recorder ): void {
		add_action(
			'metform_after_store_form_data',
			function ( $form_id, $form_data, $settings = array(), $attributes = array() ) use ( $recorder ) {
				try {
					$recorder( $this->normalize( array( 'form_id' => (int) $form_id, 'form_data' => (array) $form_data, 'files' => (array) ( $attributes['file_upload_info'] ?? array() ) ) ) );
				} catch ( \Throwable $e ) {
					\InquiryWarden\Logging\Logger::error( 'MetForm capture failed: ' . $e->getMessage(), array(), 'integration', 'metform_capture' );
				}
			},
			5,
			4
		);
	}

	/**
	 * Convert a MetForm submission into the normalized contract.
	 *
	 * @param array<string,mixed> $data form_id, form_data (field name => value) and files (field name => [ name, url, file, type ] list)
	 * @return array<string,mixed>
	 */
	public function normalize( array $data ): array {
		$form_id = (int) ( $data['form_id'] ?? 0 );
		$values  = (array) ( $data['form_data'] ?? array() );
		$files   = (array) ( $data['files'] ?? array() );
		$out     = array();
		$attachments = array();
		foreach ( $this->fields_of( $form_id ) as $f ) {
			if ( ! array_key_exists( $f['key'], $values ) && empty( $files[ $f['key'] ] ) ) {
				continue;
			}
			$v     = $values[ $f['key'] ] ?? '';
			// An upload field: MetForm keeps the stored files (name, path, type) apart from the answers.
			if ( ! empty( $files[ $f['key'] ] ) ) {
				$names = array();
				foreach ( (array) $files[ $f['key'] ] as $file ) {
					$attachments[] = $this->file_of( (array) $file );
					$names[]       = (string) ( $file['name'] ?? '' );
				}
				$v = $names;
			}
			$out[] = array(
				'key'   => (string) $f['key'],
				'label' => (string) $f['label'],
				'type'  => (string) $f['type'],
				'value' => is_array( $v ) ? array_values( array_map( static fn( $x ) => is_scalar( $x ) ? (string) $x : '', $v ) ) : (string) $v,
			);
		}
		$referer = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';
		return array(
			'builder'                => $this->slug(),
			'external_form_id'       => (string) $form_id,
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
	private function file_of( array $file ): array {
		$path = (string) ( $file['file'] ?? '' );
		$ok   = '' !== $path && is_readable( $path );
		return array(
			'name' => (string) ( $file['name'] ?? basename( $path ) ),
			'path' => $ok ? $path : null,
			'mime' => $ok ? ( wp_check_filetype( $path )['type'] ?: ( (string) ( $file['type'] ?? '' ) ?: null ) ) : null,
			'size' => $ok ? (int) filesize( $path ) : 0,
		);
	}

	public function register_change_hooks( callable $on_change ): void {
		$slug = $this->slug();
		$fire = static function () use ( $on_change, $slug ) {
			$on_change( $slug );
		};
		add_action( 'save_post_' . self::POST_TYPE, $fire );
		add_action(
			'deleted_post',
			static function ( $post_id ) use ( $fire ) {
				if ( self::POST_TYPE === get_post_type( $post_id ) ) {
					$fire();
				}
			}
		);
		add_action(
			'post_updated',
			static function ( $post_id, $after, $before ) use ( $fire ) {
				if ( false !== strpos( (string) $after->post_content, '[metform' ) || false !== strpos( (string) $before->post_content, '[metform' ) ) {
					$fire();
				}
			},
			10,
			3
		);
	}
}
