<?php
namespace InquiryWarden\Adapters;

use InquiryWarden\Database\Db;
defined( 'ABSPATH' ) || exit;

/**
 * WPForms (Lite and Pro) adapter. Reads forms from the official `wpforms` post type (the form definition is JSON in
 * post_content, decoded with WPForms' own wpforms_decode()) and captures submissions on the official
 * `wpforms_process_complete` action, which WPForms fires after its own validation and spam checks.
 */
final class WpFormsAdapter extends AbstractAdapter {

	public const POST_TYPE = 'wpforms';

	/** Field types that only lay the form out or show content: nothing to submit. */
	private const LAYOUT = array( 'divider', 'html', 'content', 'pagebreak', 'layout', 'entry-preview', 'captcha', 'recaptcha', 'hcaptcha', 'turnstile', 'internal-information' );

	protected function plugin_file(): string {
		return 'wpforms-lite/wpforms.php';
	}

	/** WPForms Lite and WPForms (Pro) ship under different folders. */
	public function is_available(): bool {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return is_plugin_active( 'wpforms-lite/wpforms.php' ) || is_plugin_active( 'wpforms/wpforms.php' );
	}

	public function slug(): string {
		return 'wpforms';
	}

	public function label(): string {
		return 'WPForms';
	}

	public function official_source(): string {
		return 'https://wordpress.org/plugins/wpforms-lite/';
	}

	public function capabilities(): array {
		return array( 'discover', 'fields', 'locations', 'capture', 'attachments', 'notification_settings' );
	}

	/**
	 * Normalised notification mail settings (the first notification). Null when the form does not exist.
	 * WPForms smart tags are translated to the bracket tags the check understands (see MailTags).
	 *
	 * @return array<string,mixed>|null
	 */
	public function mail_config( string $external_id ): ?array {
		$data = $this->form_data( (int) preg_replace( '/[^0-9]/', '', $external_id ) );
		if ( ! $data ) {
			return null;
		}
		$settings = (array) ( $data['settings'] ?? array() );
		$list     = (array) ( $settings['notifications'] ?? array() );
		$first    = $list ? (array) reset( $list ) : array();
		$keys     = array_column( $this->fields_of( $data ), 'key' );
		$tr       = static fn( $v ) => MailTags::convert( (string) $v, MailTags::WPFORMS, $keys );
		$reply    = trim( (string) ( $first['replyto'] ?? '' ) );
		return array(
			// Lite has one switch for all notifications of the form.
			'active'    => ! empty( $settings['notification_enable'] ) && $first,
			'recipient' => $tr( $first['email'] ?? '' ),
			'sender'    => $tr( $first['sender_address'] ?? '' ),
			'subject'   => $tr( $first['subject'] ?? '' ),
			'body'      => $tr( $first['message'] ?? '' ),
			'headers'   => '' !== $reply ? 'Reply-To: ' . $tr( $reply ) : '',
			'fields'    => $keys,
		);
	}

	/**
	 * What the form looks like in the page HTML (used by the basic form test).
	 * WPForms renders <form id="wpforms-form-ID" class="wpforms-form" data-formid="ID">.
	 *
	 * @return array<string,mixed>
	 */
	public function frontend_markers( string $external_id ): array {
		$id = preg_replace( '/[^0-9]/', '', $external_id );
		return array(
			'form_xpath'  => "//form[@id='wpforms-form-{$id}' and contains(concat(' ', normalize-space(@class), ' '), ' wpforms-form ')]",
			'form_css'    => "form#wpforms-form-{$id}.wpforms-form",
			'error_css'   => '.wpforms-error',
			'wrap_css'    => '.wpforms-field',
			'script_hint' => 'wpforms',
			'protections' => array_values( array_intersect( array_column( $this->protections( $external_id ), 'type' ), \InquiryWarden\Testing\Protection::PAGE_TYPES ) ),
		);
	}

	/**
	 * Spam protections configured for a form (no keys or secrets are read, only yes/no).
	 *
	 * @return array<int,array{type:string,source:string}>
	 */
	public function protections( string $external_id ): array {
		$out  = array();
		$data = $this->form_data( (int) preg_replace( '/[^0-9]/', '', $external_id ) );
		if ( ! $data ) {
			return $out;
		}
		$provider = function_exists( 'wpforms_setting' ) ? (string) wpforms_setting( 'captcha-provider', '' ) : '';
		if ( ! empty( $data['settings']['recaptcha'] ) && in_array( $provider, array( 'recaptcha', 'hcaptcha', 'turnstile' ), true ) ) {
			$out[] = array(
				'type'   => $provider,
				'source' => 'builder_integration',
			);
		}
		foreach ( (array) ( $data['fields'] ?? array() ) as $f ) {
			if ( isset( $f['type'] ) && 'captcha' === $f['type'] ) {
				$out[] = array(
					'type'   => 'quiz',
					'source' => 'form_field',
				);
			}
		}
		return $out;
	}

	public function discover_forms(): array {
		if ( ! function_exists( 'wpforms_decode' ) ) {
			return array();
		}
		$posts = get_posts(
			array(
				'post_type'        => self::POST_TYPE,
				'post_status'      => array( 'publish', 'draft', 'pending', 'private', 'trash' ),
				'numberposts'      => -1,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'suppress_filters' => false,
			)
		);
		$forms = array();
		foreach ( $posts as $post ) {
			$data = wpforms_decode( $post->post_content );
			if ( ! is_array( $data ) ) {
				$data = array();
			}
			$settings = (array) ( $data['settings'] ?? array() );
			// The confirmation text and notification bodies are not needed to detect a change; keep the shape only.
			$forms[ (string) $post->ID ] = $this->descriptor(
				array(
					'external_id' => (string) $post->ID,
					'name'        => '' !== (string) $post->post_title ? (string) $post->post_title : (string) ( $settings['form_title'] ?? '' ),
					'status'      => $this->map_status( $post->post_status ),
					'fields'      => $this->fields_of( $data ),
					'settings'    => $settings,
					'locations'   => array(),
				)
			);
		}
		$this->attach_locations( $forms );
		return array_values( $forms );
	}

	private function map_status( string $post_status ): string {
		if ( 'trash' === $post_status ) {
			return 'trashed';
		}
		return 'publish' === $post_status ? 'active' : 'draft';
	}

	/** @return array<string,mixed> the decoded form definition, or an empty array */
	private function form_data( int $id ): array {
		if ( $id <= 0 || ! function_exists( 'wpforms_decode' ) ) {
			return array();
		}
		$post = get_post( $id );
		if ( ! $post || self::POST_TYPE !== $post->post_type ) {
			return array();
		}
		$data = wpforms_decode( $post->post_content );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * @param array<string,mixed> $data
	 * @return array<int,array<string,mixed>>
	 */
	private function fields_of( array $data ): array {
		$fields = array();
		foreach ( (array) ( $data['fields'] ?? array() ) as $f ) {
			if ( ! is_array( $f ) || ! isset( $f['id'], $f['type'] ) || in_array( (string) $f['type'], self::LAYOUT, true ) ) {
				continue;
			}
			$id = (string) $f['id'];
			$fields[] = array(
				'key'        => 'field_' . $id,
				'label'      => '' !== trim( (string) ( $f['label'] ?? '' ) ) ? (string) $f['label'] : 'Field ' . $id,
				'type'       => (string) $f['type'],
				'required'   => ! empty( $f['required'] ),
				// The name of the inputs in the page; composite fields (name, address) add "[part]" after it.
				'input_name' => 'wpforms[fields][' . $id . ']',
			);
		}
		return $fields;
	}

	/**
	 * Find published posts that embed each form (shortcode or block markup).
	 * Limitation: widgets, theme templates and page-builder meta are not scanned.
	 *
	 * @param array<string,array<string,mixed>> $forms keyed by external id (modified in place).
	 */
	private function attach_locations( array &$forms ): void {
		if ( ! $forms ) {
			return;
		}
		$like_code  = '%' . Db::like( '[wpforms' ) . '%';
		$like_block = '%' . Db::like( 'wp:wpforms/form-selector' ) . '%';
		$rows       = Db::results( "SELECT ID, post_content FROM {wp:posts} WHERE ( post_content LIKE %s OR post_content LIKE %s ) AND post_status IN ('publish','private','draft','pending','future') AND post_type NOT IN ('revision','nav_menu_item','wpforms') LIMIT 1000", array( $like_code, $like_block ) );

		foreach ( $rows as $row ) {
			$refs = array();
			if ( preg_match_all( '/\[wpforms\s+([^\]]*)\]/', (string) $row->post_content, $m ) ) {
				foreach ( $m[1] as $raw ) {
					$atts = shortcode_parse_atts( $raw );
					if ( is_array( $atts ) && isset( $atts['id'] ) ) {
						$refs[] = array( (string) $atts['id'], 'shortcode' );
					}
				}
			}
			if ( preg_match_all( '/<!--\s*wp:wpforms\/form-selector\s+(\{[^}]*\})/', (string) $row->post_content, $m ) ) {
				foreach ( $m[1] as $json ) {
					$attrs = json_decode( $json, true );
					if ( is_array( $attrs ) && isset( $attrs['formId'] ) ) {
						$refs[] = array( (string) $attrs['formId'], 'block' );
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
	 * Capture happens on `wpforms_process_complete`, after WPForms' own validation and spam checks.
	 * Any error is swallowed and logged: the visitor's form must behave exactly as without us.
	 */
	public function register_capture_hooks( callable $recorder ): void {
		add_action(
			'wpforms_process_complete',
			function ( $fields, $entry, $form_data ) use ( $recorder ) {
				try {
					$recorder( $this->normalize( (array) $fields, (array) $entry, (array) $form_data ) );
				} catch ( \Throwable $e ) {
					\InquiryWarden\Logging\Logger::error( 'WPForms capture failed: ' . $e->getMessage(), array(), 'integration', 'wpforms_capture' );
				}
			},
			5,
			3
		);
	}

	/**
	 * Convert a WPForms submission into the normalized contract.
	 *
	 * @param array<int|string,mixed> $fields    processed fields: id => [ id, name (label), value, type ]
	 * @param array<string,mixed>     $entry     raw POST data
	 * @param array<string,mixed>     $form_data decoded form definition
	 * @return array<string,mixed>
	 */
	public function normalize( array $fields, array $entry, array $form_data ): array {
		$out         = array();
		$attachments = array();
		foreach ( $fields as $f ) {
			if ( ! is_array( $f ) || ! isset( $f['id'] ) || in_array( (string) ( $f['type'] ?? '' ), self::LAYOUT, true ) ) {
				continue;
			}
			$value = $f['value'] ?? '';
			if ( 'file-upload' === (string) ( $f['type'] ?? '' ) ) {
				// Uploaded files: WPForms keeps the stored files in value_raw (one entry per file).
				$names = array();
				foreach ( $this->uploaded_files( (array) ( $f['value_raw'] ?? array() ) ) as $file ) {
					$attachments[] = $file;
					$names[]       = $file['name'];
				}
				$value = $names ? $names : (string) $value;
			}
			$out[] = array(
				'key'   => 'field_' . $f['id'],
				'label' => (string) ( $f['name'] ?? '' ) !== '' ? (string) $f['name'] : 'Field ' . $f['id'],
				'type'  => (string) ( $f['type'] ?? 'text' ),
				'value' => is_array( $value ) ? array_values( array_map( 'strval', $value ) ) : (string) $value,
			);
		}

		$post_id  = (int) ( $entry['post_id'] ?? 0 );
		$page_url = $post_id > 0 ? (string) get_permalink( $post_id ) : '';
		if ( '' === $page_url && ! empty( $entry['page_url'] ) ) {
			$page_url = (string) $entry['page_url'];
		}
		return array(
			'builder'                => $this->slug(),
			'external_form_id'       => (string) ( $form_data['id'] ?? '' ),
			'external_submission_id' => null,
			'fields'                 => $out,
			'submitted_at'           => gmdate( 'Y-m-d H:i:s' ),
			'source_url'             => esc_url_raw( $page_url ) ?: null,
			'meta'                   => array(
				'ip'         => function_exists( 'wpforms_get_ip' ) ? (string) wpforms_get_ip() : '',
				'user_agent' => isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '',
			),
			'attachments'            => $attachments,
			'is_synthetic'           => false,
		);
	}

	/**
	 * @param array<int,mixed> $raw value_raw of a file-upload field
	 * @return array<int,array{name:string,path:?string,mime:?string,size:int}>
	 */
	private function uploaded_files( array $raw ): array {
		$out = array();
		$up  = wp_upload_dir();
		foreach ( $raw as $file ) {
			if ( ! is_array( $file ) ) {
				continue;
			}
			$path = '';
			if ( ! empty( $file['attachment_id'] ) ) {
				$path = (string) get_attached_file( (int) $file['attachment_id'] );
			}
			if ( '' === $path && ! empty( $file['value'] ) && 0 === strpos( (string) $file['value'], (string) $up['baseurl'] ) ) {
				$path = (string) $up['basedir'] . substr( (string) $file['value'], strlen( (string) $up['baseurl'] ) );
			}
			$name = (string) ( $file['file_user_name'] ?? $file['file_original'] ?? '' );
			if ( '' === $name ) {
				$name = '' !== $path ? basename( $path ) : 'file';
			}
			$readable = '' !== $path && is_readable( $path );
			$out[]    = array(
				'name' => $name,
				'path' => $readable ? $path : null,
				'mime' => $readable ? ( wp_check_filetype( $path )['type'] ?: null ) : null,
				'size' => $readable ? (int) filesize( $path ) : 0,
			);
		}
		return $out;
	}

	public function register_change_hooks( callable $on_change ): void {
		$slug = $this->slug();
		$fire = static function () use ( $on_change, $slug ) {
			$on_change( $slug );
		};
		add_action( 'save_post_' . self::POST_TYPE, $fire );
		foreach ( array( 'wp_trash_post', 'untrash_post', 'before_delete_post' ) as $hook ) {
			add_action(
				$hook,
				static function ( $post_id ) use ( $fire ) {
					if ( self::POST_TYPE === get_post_type( $post_id ) ) {
						$fire();
					}
				}
			);
		}
		// Location changes: a post that contains (or used to contain) a WPForms embed was updated.
		add_action(
			'post_updated',
			static function ( $post_id, $after, $before ) use ( $fire ) {
				foreach ( array( '[wpforms', 'wpforms/form-selector' ) as $needle ) {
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
