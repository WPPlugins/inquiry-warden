<?php
namespace InquiryWarden\Adapters;

use InquiryWarden\Database\Db;
defined( 'ABSPATH' ) || exit;

/**
 * Forminator adapter (forms only; quizzes and polls are other modules). Forms, fields and notifications are read
 * through Forminator's public API (Forminator_API), submissions are captured on its action
 * `forminator_custom_form_submit_before_set_fields`, which runs after its own validation, spam checks and before the
 * entry is stored.
 */
final class ForminatorAdapter extends AbstractAdapter {

	/** Field types that show content or are spam widgets: nothing the visitor typed. */
	private const SKIP = array( 'section', 'page-break', 'html', 'captcha', 'hcaptcha', 'turnstile', 'submit', 'stripe', 'paypal', 'gdprcheckbox', 'consent', 'group_end' );

	protected function plugin_file(): string {
		return 'forminator/forminator.php';
	}

	public function is_available(): bool {
		return parent::is_available() && class_exists( 'Forminator_API' );
	}

	public function slug(): string {
		return 'forminator';
	}

	public function label(): string {
		return 'Forminator';
	}

	public function official_source(): string {
		return 'https://wordpress.org/plugins/forminator/';
	}

	public function capabilities(): array {
		return array( 'discover', 'fields', 'locations', 'capture', 'attachments', 'notification_settings' );
	}

	/**
	 * Forminator renders <form id="forminator-module-ID" data-form-id="ID" class="forminator-custom-form ...">.
	 *
	 * @return array<string,mixed>
	 */
	public function frontend_markers( string $external_id ): array {
		$id = preg_replace( '/[^0-9]/', '', $external_id );
		return array(
			'form_xpath'  => "//form[@data-form-id='{$id}' and contains(concat(' ', normalize-space(@class), ' '), ' forminator-custom-form ')]",
			'form_css'    => "form.forminator-custom-form[data-form-id='{$id}']",
			'error_css'   => '.forminator-error-message',
			'wrap_css'    => '.forminator-field',
			'script_hint' => 'forminator',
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
		foreach ( $this->field_models( (int) preg_replace( '/[^0-9]/', '', $external_id ), true ) as $f ) {
			$type = (string) $f->__get( 'type' );
			if ( in_array( $type, array( 'captcha', 'hcaptcha', 'turnstile' ), true ) ) {
				$captcha = (string) $f->__get( 'captcha_type' );
				$out[]   = array(
					'type'   => 'hcaptcha' === $type ? 'hcaptcha' : ( 'turnstile' === $type ? 'turnstile' : ( 'math_captcha' === $captcha ? 'quiz' : 'recaptcha' ) ),
					'source' => 'form_field',
				);
			}
		}
		return $out;
	}

	/** @return object|null the form model */
	private function model( int $id ) {
		if ( $id <= 0 || ! class_exists( 'Forminator_API' ) ) {
			return null;
		}
		$m = \Forminator_API::get_form( $id );
		return is_object( $m ) && ! ( $m instanceof \WP_Error ) && ! empty( $m->id ) ? $m : null;
	}

	/** @return array<int,object> field models (all of them when $all, else only the ones the visitor fills in) */
	private function field_models( int $id, bool $all = false ): array {
		$m = $this->model( $id );
		if ( ! $m ) {
			return array();
		}
		$out = array();
		foreach ( (array) $m->get_fields() as $f ) {
			if ( $all || ! in_array( (string) $f->__get( 'type' ), self::SKIP, true ) ) {
				$out[] = $f;
			}
		}
		return $out;
	}

	public function discover_forms(): array {
		if ( ! class_exists( 'Forminator_API' ) ) {
			return array();
		}
		$forms = array();
		$page  = 1;
		do {
			$models = \Forminator_API::get_forms( null, $page, 100 );
			$models = is_array( $models ) ? $models : array();
			foreach ( $models as $m ) {
				$id     = (int) $m->id;
				$fields = $this->fields_of( $id );
				$title  = (string) ( $m->settings['formName'] ?? '' );
				$forms[ (string) $id ] = $this->descriptor(
					array(
						'external_id' => (string) $id,
						'name'        => '' !== $title ? $title : (string) $m->name,
						'status'      => 'publish' === (string) $m->status ? 'active' : 'draft',
						'fields'      => $fields,
						'settings'    => array(
							'fields'        => $fields,
							'notifications' => array_map( static fn( $n ) => array( $n['slug'] ?? '', $n['recipients'] ?? '' ), (array) $m->notifications ),
						),
						'locations'   => array(),
					)
				);
			}
			++$page;
		} while ( count( $models ) >= 100 && $page < 20 );
		$this->attach_locations( $forms );
		return array_values( $forms );
	}

	/** @return array<int,array<string,mixed>> */
	private function fields_of( int $id ): array {
		$fields = array();
		foreach ( $this->field_models( $id ) as $f ) {
			$slug = (string) $f->slug;
			if ( '' === $slug ) {
				continue;
			}
			$label    = trim( (string) $f->__get( 'field_label' ) );
			$fields[] = array(
				'key'        => $slug,
				'label'      => '' !== $label ? $label : $slug,
				'type'       => (string) $f->__get( 'type' ),
				'required'   => in_array( $f->__get( 'required' ), array( true, 'true', '1', 1 ), true ),
				// Composite fields (name, address) post their parts as slug-part.
				'input_name' => $slug,
			);
		}
		return $fields;
	}

	/**
	 * Normalised notification mail settings (the first notification). Null when the form does not exist.
	 *
	 * @return array<string,mixed>|null
	 */
	public function mail_config( string $external_id ): ?array {
		$m = $this->model( (int) preg_replace( '/[^0-9]/', '', $external_id ) );
		if ( ! $m ) {
			return null;
		}
		$keys  = array_column( $this->fields_of( (int) $m->id ), 'key' );
		$tr    = static fn( $v ) => MailTags::convert( (string) $v, MailTags::FORMINATOR, $keys );
		$first = (array) reset( $m->notifications );
		if ( ! $first ) {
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
		$reply = trim( (string) ( $first['replyto-email'] ?? '' ) );
		return array(
			'active'    => true,
			'recipient' => $tr( $first['recipients'] ?? '' ),
			// The sender address is a global Forminator setting; without one Forminator sends from noreply@ on this domain (seen in a real email).
			'sender'    => 'noreply@' . preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) ),
			'subject'   => $tr( $first['email-subject'] ?? '' ),
			'body'      => $tr( $first['email-editor'] ?? '' ),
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
		$like_code  = '%' . Db::like( '[forminator_form' ) . '%';
		$like_block = '%' . Db::like( 'wp:forminator/forms' ) . '%';
		$rows       = Db::results( "SELECT ID, post_content FROM {wp:posts} WHERE ( post_content LIKE %s OR post_content LIKE %s ) AND post_status IN ('publish','private','draft','pending','future') AND post_type NOT IN ('revision','nav_menu_item','forminator_forms') LIMIT 1000", array( $like_code, $like_block ) );

		foreach ( $rows as $row ) {
			$refs = array();
			if ( preg_match_all( '/\[forminator_form\s+([^\]]*)\]/', (string) $row->post_content, $m ) ) {
				foreach ( $m[1] as $raw ) {
					$atts = shortcode_parse_atts( $raw );
					if ( is_array( $atts ) && isset( $atts['id'] ) ) {
						$refs[] = array( (string) $atts['id'], 'shortcode' );
					}
				}
			}
			if ( preg_match_all( '/<!--\s*wp:forminator\/forms\s+(\{[^}]*\})/', (string) $row->post_content, $m ) ) {
				foreach ( $m[1] as $json ) {
					$attrs = json_decode( $json, true );
					if ( is_array( $attrs ) && isset( $attrs['module_id'] ) ) {
						$refs[] = array( (string) $attrs['module_id'], 'block' );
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
	 * Capture happens on `forminator_custom_form_submit_before_set_fields`. Any error is swallowed and logged: the
	 * visitor's form must behave exactly as without us.
	 */
	public function register_capture_hooks( callable $recorder ): void {
		add_action(
			'forminator_custom_form_submit_before_set_fields',
			function ( $entry, $form_id, $field_data ) use ( $recorder ) {
				try {
					$recorder( $this->normalize( (int) $form_id, (array) $field_data ) );
				} catch ( \Throwable $e ) {
					\InquiryWarden\Logging\Logger::error( 'Forminator capture failed: ' . $e->getMessage(), array(), 'integration', 'forminator_capture' );
				}
			},
			5,
			3
		);
	}

	/**
	 * Convert a Forminator submission into the normalized contract.
	 *
	 * @param array<int,array<string,mixed>> $field_data list of [ name => slug, value => string|array ]
	 * @return array<string,mixed>
	 */
	public function normalize( int $form_id, array $field_data ): array {
		$by_slug = array();
		foreach ( $this->fields_of( $form_id ) as $f ) {
			$by_slug[ $f['key'] ] = $f;
		}
		$out         = array();
		$attachments = array();
		foreach ( $field_data as $row ) {
			$slug = (string) ( $row['name'] ?? '' );
			if ( ! isset( $by_slug[ $slug ] ) ) {
				continue; // not a field the visitor fills in (hidden helpers, captcha ...).
			}
			$value = $row['value'] ?? '';
			if ( is_array( $value ) && isset( $value['file'] ) && is_array( $value['file'] ) ) {
				// An upload: file_path is where Forminator stored it, file_url its address.
				$files = isset( $value['file']['file_path'] ) ? array( $value['file'] ) : (array) $value['file'];
				$names = array();
				foreach ( $files as $file ) {
					$path          = (string) ( ( is_array( $file ) ? $file['file_path'] : '' ) ?? '' );
					$ok            = '' !== $path && is_readable( $path );
					$attachments[] = array(
						'name' => '' !== $path ? basename( $path ) : 'file',
						'path' => $ok ? $path : null,
						'mime' => $ok ? ( wp_check_filetype( $path )['type'] ?: null ) : null,
						'size' => $ok ? (int) filesize( $path ) : 0,
					);
					$names[]       = '' !== $path ? basename( $path ) : 'file';
				}
				$value = $names;
			} elseif ( is_array( $value ) ) {
				$is_list = $value && array_keys( $value ) === range( 0, count( $value ) - 1 );
				$value   = $is_list ? array_values( array_map( static fn( $v ) => is_scalar( $v ) ? (string) $v : '', $value ) ) : trim( implode( ' ', array_filter( array_map( static fn( $p ) => is_scalar( $p ) ? trim( (string) $p ) : '', $value ), 'strlen' ) ) );
			} else {
				$value = (string) $value;
			}
			$out[] = array(
				'key'   => $slug,
				'label' => $by_slug[ $slug ]['label'],
				'type'  => $by_slug[ $slug ]['type'],
				'value' => $value,
			);
		}
		$page_id = isset( $_POST['page_id'] ) ? (int) $_POST['page_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Forminator has verified its own nonce before this action.
		$url     = $page_id > 0 ? (string) get_permalink( $page_id ) : ( isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '' );
		return array(
			'builder'                => $this->slug(),
			'external_form_id'       => (string) $form_id,
			'external_submission_id' => null,
			'fields'                 => $out,
			'submitted_at'           => gmdate( 'Y-m-d H:i:s' ),
			'source_url'             => '' !== $url ? $url : null,
			'meta'                   => array(
				'ip'         => isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '',
				'user_agent' => isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '',
			),
			'attachments'            => $attachments,
			'is_synthetic'           => false,
		);
	}

	public function register_change_hooks( callable $on_change ): void {
		$slug = $this->slug();
		$fire = static function () use ( $on_change, $slug ) {
			$on_change( $slug );
		};
		// Forms are a custom post type (forminator_forms): saving, trashing and deleting go through the post hooks.
		add_action( 'save_post_forminator_forms', $fire );
		foreach ( array( 'wp_trash_post', 'untrash_post', 'before_delete_post' ) as $hook ) {
			add_action(
				$hook,
				static function ( $post_id ) use ( $fire ) {
					if ( 'forminator_forms' === get_post_type( $post_id ) ) {
						$fire();
					}
				}
			);
		}
		add_action(
			'post_updated',
			static function ( $post_id, $after, $before ) use ( $fire ) {
				foreach ( array( '[forminator_form', 'wp:forminator/forms' ) as $needle ) {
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
