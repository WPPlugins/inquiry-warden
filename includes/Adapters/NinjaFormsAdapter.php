<?php
namespace InquiryWarden\Adapters;

use InquiryWarden\Database\Db;
defined( 'ABSPATH' ) || exit;

/**
 * Ninja Forms adapter. Forms, fields and actions are read through Ninja Forms' own public API
 * (Ninja_Forms()->form()), submissions are captured on its official `ninja_forms_after_submission` action,
 * which fires after its own validation and spam checks. Ninja Forms draws the form with JavaScript, so the page HTML only
 * holds the container `#nf-form-ID-cont`; the basic check therefore finds the form but cannot see the fields.
 */
final class NinjaFormsAdapter extends AbstractAdapter {

	/** Field types that submit nothing the visitor typed. */
	private const SKIP = array( 'submit', 'html', 'hr', 'divider', 'note', 'recaptcha', 'recaptcha_v3', 'hcaptcha', 'turnstile', 'spam', 'hidden_ignored' );

	protected function plugin_file(): string {
		return 'ninja-forms/ninja-forms.php';
	}

	public function is_available(): bool {
		return parent::is_available() && function_exists( 'Ninja_Forms' );
	}

	public function slug(): string {
		return 'ninjaforms';
	}

	public function label(): string {
		return 'Ninja Forms';
	}

	public function official_source(): string {
		return 'https://wordpress.org/plugins/ninja-forms/';
	}

	public function capabilities(): array {
		return array( 'discover', 'fields', 'locations', 'capture', 'attachments', 'notification_settings' );
	}

	/** @return array<string,mixed> */
	public function frontend_markers( string $external_id ): array {
		$id = preg_replace( '/[^0-9]/', '', $external_id );
		return array(
			'form_xpath'  => "//div[@id='nf-form-{$id}-cont']",
			'form_css'    => "#nf-form-{$id}-cont",
			'error_css'   => '.nf-error-msg',
			'wrap_css'    => '.nf-field-container',
			'script_hint' => 'ninja-forms',
			'js_rendered' => true,
			'protections' => array_values( array_intersect( array_column( $this->protections( $external_id ), 'type' ), \InquiryWarden\Testing\Protection::PAGE_TYPES ) ),
		);
	}

	/**
	 * Spam widgets the form has as fields (no keys or secrets are read, only yes/no).
	 *
	 * @return array<int,array{type:string,source:string}>
	 */
	public function protections( string $external_id ): array {
		$out = array();
		foreach ( $this->field_models( (int) preg_replace( '/[^0-9]/', '', $external_id ) ) as $f ) {
			$type = (string) $f->get_setting( 'type' );
			$map  = array(
				'recaptcha'    => 'recaptcha',
				'recaptcha_v3' => 'recaptcha',
				'hcaptcha'     => 'hcaptcha',
				'turnstile'    => 'turnstile',
				'spam'         => 'quiz',
			);
			if ( isset( $map[ $type ] ) ) {
				$out[] = array(
					'type'   => $map[ $type ],
					'source' => 'form_field',
				);
			}
		}
		return $out;
	}

	/** @return array<int,object> field models of a form (empty when Ninja Forms is not usable) */
	private function field_models( int $id ): array {
		if ( $id <= 0 || ! function_exists( 'Ninja_Forms' ) ) {
			return array();
		}
		return array_values( (array) Ninja_Forms()->form( $id )->get_fields() );
	}

	/** @return array<int,object> action models of a form */
	private function action_models( int $id ): array {
		if ( $id <= 0 || ! function_exists( 'Ninja_Forms' ) ) {
			return array();
		}
		return array_values( (array) Ninja_Forms()->form( $id )->get_actions() );
	}

	public function discover_forms(): array {
		if ( ! function_exists( 'Ninja_Forms' ) ) {
			return array();
		}
		$forms = array();
		foreach ( (array) Ninja_Forms()->form()->get_forms() as $form ) {
			$id     = (int) $form->get_id();
			$fields = $this->fields_of( $id );
			$forms[ (string) $id ] = $this->descriptor(
				array(
					'external_id' => (string) $id,
					'name'        => (string) $form->get_setting( 'title' ),
					'status'      => 'active',
					'fields'      => $fields,
					'settings'    => array(
						'fields'  => $fields,
						'actions' => array_map( static fn( $a ) => array( (string) $a->get_setting( 'type' ), (string) $a->get_setting( 'active' ) ), $this->action_models( $id ) ),
					),
					'locations'   => array(),
				)
			);
		}
		$this->attach_locations( $forms );
		return array_values( $forms );
	}

	/** @return array<int,array<string,mixed>> */
	private function fields_of( int $id ): array {
		$fields = array();
		foreach ( $this->field_models( $id ) as $f ) {
			$type = (string) $f->get_setting( 'type' );
			$key  = (string) $f->get_setting( 'key' );
			if ( '' === $key || in_array( $type, self::SKIP, true ) ) {
				continue;
			}
			$label    = trim( (string) $f->get_setting( 'label' ) );
			$fields[] = array(
				'key'      => $key,
				'label'    => '' !== $label ? $label : $key,
				'type'     => $type,
				'required' => ! empty( $f->get_setting( 'required' ) ),
			);
		}
		return $fields;
	}

	/**
	 * Normalised notification mail settings (the first active email action). Null when the form does not exist.
	 *
	 * @return array<string,mixed>|null
	 */
	public function mail_config( string $external_id ): ?array {
		$id = (int) preg_replace( '/[^0-9]/', '', $external_id );
		if ( ! function_exists( 'Ninja_Forms' ) || ! in_array( $id, array_map( static fn( $f ) => (int) $f->get_id(), (array) Ninja_Forms()->form()->get_forms() ), true ) ) {
			return null;
		}
		$keys = array_column( $this->fields_of( $id ), 'key' );
		$tr   = static fn( $v ) => MailTags::convert( (string) $v, MailTags::NINJA, $keys );
		$cfg  = null;
		foreach ( $this->action_models( $id ) as $a ) {
			if ( 'email' !== (string) $a->get_setting( 'type' ) || ! $a->get_setting( 'active' ) ) {
				continue;
			}
			// The notification is the email that does not go to the visitor; an auto-reply (recipient is a field) is only the fallback.
			if ( ! $cfg || ( false !== strpos( (string) $cfg->get_setting( 'to' ), '{field:' ) && false === strpos( (string) $a->get_setting( 'to' ), '{field:' ) ) ) {
				$cfg = $a;
			}
		}
		if ( ! $cfg ) {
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
		$reply = trim( (string) $cfg->get_setting( 'reply_to' ) );
		return array(
			'active'    => true,
			'recipient' => $tr( $cfg->get_setting( 'to' ) ),
			// An empty From address means WordPress' own default sender on this site's domain.
			'sender'    => '' !== trim( (string) $cfg->get_setting( 'from_address' ) ) ? $tr( $cfg->get_setting( 'from_address' ) ) : 'wordpress@' . preg_replace( '/^www./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) ),
			'subject'   => $tr( $cfg->get_setting( 'email_subject' ) ?: $cfg->get_setting( 'subject' ) ),
			'body'      => $tr( $cfg->get_setting( 'email_message' ) ),
			'headers'   => '' !== $reply ? 'Reply-To: ' . $tr( $reply ) : '',
			'fields'    => $keys,
		);
	}

	/**
	 * Find published posts that embed each form (shortcode or block markup).
	 *
	 * @param array<string,array<string,mixed>> $forms keyed by external id (modified in place).
	 */
	private function attach_locations( array &$forms ): void {
		if ( ! $forms ) {
			return;
		}
		$like_code  = '%' . Db::like( '[ninja_form' ) . '%';
		$like_block = '%' . Db::like( 'wp:ninja-forms/form' ) . '%';
		$rows       = Db::results( "SELECT ID, post_content FROM {wp:posts} WHERE ( post_content LIKE %s OR post_content LIKE %s ) AND post_status IN ('publish','private','draft','pending','future') AND post_type NOT IN ('revision','nav_menu_item','nf_sub') LIMIT 1000", array( $like_code, $like_block ) );

		foreach ( $rows as $row ) {
			$refs = array();
			if ( preg_match_all( '/\[ninja_forms?\s+([^\]]*)\]/', (string) $row->post_content, $m ) ) {
				foreach ( $m[1] as $raw ) {
					$atts = shortcode_parse_atts( $raw );
					if ( is_array( $atts ) && isset( $atts['id'] ) ) {
						$refs[] = array( (string) $atts['id'], 'shortcode' );
					}
				}
			}
			if ( preg_match_all( '/<!--\s*wp:ninja-forms\/form\s+(\{[^}]*\})/', (string) $row->post_content, $m ) ) {
				foreach ( $m[1] as $json ) {
					$attrs = json_decode( $json, true );
					if ( is_array( $attrs ) && isset( $attrs['formID'] ) ) {
						$refs[] = array( (string) $attrs['formID'], 'block' );
					}
				}
			}
			foreach ( $refs as list( $ref, $source ) ) {
				if ( isset( $forms[ $ref ] ) ) {
					$key = (int) $row->ID;
					$forms[ $ref ]['locations'][ $key ] = array(
						'post_id' => $key,
						'url'     => (string) get_permalink( $key ),
						'source'  => $source,
					);
				}
			}
		}
		foreach ( $forms as $id => $form ) {
			$forms[ $id ]['locations'] = array_values( $form['locations'] );
		}
	}

	/**
	 * Capture happens on `ninja_forms_after_submission`. Any error is swallowed and logged: the visitor's form must
	 * behave exactly as without us.
	 */
	public function register_capture_hooks( callable $recorder ): void {
		add_action(
			'ninja_forms_after_submission',
			function ( $form_data ) use ( $recorder ) {
				try {
					$recorder( $this->normalize( (array) $form_data ) );
				} catch ( \Throwable $e ) {
					\InquiryWarden\Logging\Logger::error( 'Ninja Forms capture failed: ' . $e->getMessage(), array(), 'integration', 'ninjaforms_capture' );
				}
			},
			5,
			1
		);
	}

	/**
	 * Convert a Ninja Forms submission into the normalized contract.
	 *
	 * @param array<string,mixed> $data the submission: form_id, fields (id => [ key, label, type, value ]), settings, extra
	 * @return array<string,mixed>
	 */
	public function normalize( array $data ): array {
		$out         = array();
		$attachments = array();
		foreach ( (array) ( $data['fields'] ?? array() ) as $f ) {
			if ( ! is_array( $f ) || empty( $f['key'] ) || in_array( (string) ( $f['type'] ?? '' ), self::SKIP, true ) ) {
				continue;
			}
			$value = $f['value'] ?? '';
			if ( 'file_upload' === (string) ( $f['type'] ?? '' ) ) {
				// Ninja Forms File Uploads (add-on) stores [ id => url ]; the URLs are inside the uploads folder.
				$names = array();
				foreach ( array_filter( (array) $value, 'is_string' ) as $url ) {
					$file          = $this->file_of( (string) $url );
					$attachments[] = $file;
					$names[]       = $file['name'];
				}
				$value = $names;
			}
			if ( is_array( $value ) ) {
				$value = array_values( array_map( static fn( $v ) => is_scalar( $v ) ? (string) $v : '', $value ) );
			} else {
				$value = (string) $value;
			}
			$out[] = array(
				'key'   => (string) $f['key'],
				'label' => '' !== trim( (string) ( $f['label'] ?? '' ) ) ? (string) $f['label'] : (string) $f['key'],
				'type'  => (string) ( $f['type'] ?? 'text' ),
				'value' => $value,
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
		// Ninja Forms stores forms in its own tables: its builder saves through these actions.
		foreach ( array( 'ninja_forms_save_form', 'ninja_forms_after_form_delete' ) as $hook ) {
			add_action( $hook, $fire );
		}
		add_action(
			'post_updated',
			static function ( $post_id, $after, $before ) use ( $fire ) {
				foreach ( array( '[ninja_form', 'wp:ninja-forms/form' ) as $needle ) {
					if ( false !== strpos( (string) $after->post_content, $needle ) || false !== strpos( (string) $before->post_content, $needle ) ) {
						$fire();
						return;
					}
				}
			},
			10,
			3
		);
	}
}
