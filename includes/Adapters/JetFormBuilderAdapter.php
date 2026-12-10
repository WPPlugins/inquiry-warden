<?php
namespace InquiryWarden\Adapters;

use InquiryWarden\Database\Db;
defined( 'ABSPATH' ) || exit;

/**
 * JetFormBuilder adapter. Forms are the `jet-form-builder` posts: the fields are the form's own blocks
 * (jet-forms/text-field, jet-forms/email-field ...), the email settings are the send_email action in the `_jf_actions`
 * post meta, and submissions are captured on its official `jet-form-builder/form-handler/after-send` action, which fires
 * once the form handler is done (only successful submissions are recorded). The form is drawn on the server and its
 * inputs are named after the field name.
 */
final class JetFormBuilderAdapter extends AbstractAdapter {

	public const POST_TYPE = 'jet-form-builder';

	/** Blocks that are no answer the visitor gives (or only structure the form). */
	private const SKIP = array( 'submit-field', 'form-break-field', 'group-break-field', 'heading-field', 'hidden-field', 'action-button', 'progress-bar', 'conditional-block', 'repeater-field-ignored' );

	protected function plugin_file(): string {
		return 'jetformbuilder/jet-form-builder.php';
	}

	public function is_available(): bool {
		return parent::is_available() && post_type_exists( self::POST_TYPE );
	}

	public function slug(): string {
		return 'jetform';
	}

	public function label(): string {
		return 'JetFormBuilder';
	}

	public function official_source(): string {
		return 'https://wordpress.org/plugins/jetformbuilder/';
	}

	public function capabilities(): array {
		return array( 'discover', 'fields', 'locations', 'capture', 'notification_settings' );
	}

	/** @return array<string,mixed> */
	public function frontend_markers( string $external_id ): array {
		$id = preg_replace( '/[^0-9]/', '', $external_id );
		return array(
			'form_xpath'  => "//form[contains(concat(' ', normalize-space(@class), ' '), ' jet-form-builder ') and @data-form-id='{$id}']",
			'form_css'    => "form.jet-form-builder[data-form-id='{$id}']",
			'error_css'   => '.jet-form-builder-messages-wrap, .jet-form-builder__field-error',
			'wrap_css'    => '.jet-form-builder-row',
			'script_hint' => 'jet-form-builder',
			'protections' => array(),
		);
	}

	/**
	 * A captcha chosen in the form's own settings is reported by name (no keys are read).
	 *
	 * @return array<int,array{type:string,source:string}>
	 */
	public function protections( string $external_id ): array {
		$id = (int) preg_replace( '/[^0-9]/', '', $external_id );
		if ( $id <= 0 ) {
			return array();
		}
		$args = json_decode( (string) get_post_meta( $id, '_jf_recaptcha', true ), true );
		if ( is_array( $args ) && ! empty( $args['enabled'] ) ) {
			return array( array( 'type' => 'recaptcha', 'source' => 'form_setting' ) );
		}
		return array();
	}

	public function discover_forms(): array {
		if ( ! post_type_exists( self::POST_TYPE ) ) {
			return array();
		}
		$forms = array();
		foreach ( get_posts( array( 'post_type' => self::POST_TYPE, 'post_status' => array( 'publish', 'draft', 'private', 'pending', 'trash' ), 'numberposts' => 1000, 'orderby' => 'ID', 'order' => 'ASC' ) ) as $post ) {
			$fields = $this->fields_of( (string) $post->post_content );
			$forms[ (string) $post->ID ] = $this->descriptor(
				array(
					'external_id' => (string) $post->ID,
					'name'        => (string) $post->post_title,
					'status'      => 'trash' === $post->post_status ? 'trashed' : ( 'publish' === $post->post_status ? 'active' : 'draft' ),
					'fields'      => $fields,
					'settings'    => array(
						'fields'  => $fields,
						'actions' => array_map( static fn( $a ) => (string) ( $a['type'] ?? '' ), $this->actions_of( (int) $post->ID ) ),
					),
					'locations'   => array(),
				)
			);
		}
		$this->attach_locations( $forms );
		return array_values( $forms );
	}

	/** @return array<int,array<string,mixed>> */
	private function fields_of( string $content ): array {
		$out = array();
		$this->walk( parse_blocks( $content ), $out );
		return $out;
	}

	/** @param array<int,array<string,mixed>> $blocks */
	private function walk( array $blocks, array &$out ): void {
		foreach ( $blocks as $b ) {
			$name = (string) ( $b['blockName'] ?? '' );
			if ( 0 === strpos( $name, 'jet-forms/' ) ) {
				$type = substr( $name, 10 );
				$a    = (array) ( $b['attrs'] ?? array() );
				$key  = (string) ( $a['name'] ?? '' );
				if ( ! in_array( $type, self::SKIP, true ) && '' !== $key ) {
					$label = trim( (string) ( $a['label'] ?? '' ) );
					$out[] = array(
						'key'        => $key,
						'label'      => '' !== $label ? $label : $key,
						'type'       => preg_replace( '/-field$/', '', $type ),
						'required'   => ! empty( $a['required'] ),
						'input_name' => $key,
					);
				}
			}
			if ( ! empty( $b['innerBlocks'] ) ) {
				$this->walk( (array) $b['innerBlocks'], $out );
			}
		}
	}

	/** @return array<int,array<string,mixed>> the form's actions (_jf_actions is a JSON list) */
	private function actions_of( int $id ): array {
		$raw = get_post_meta( $id, '_jf_actions', true );
		$arr = is_string( $raw ) ? json_decode( $raw, true ) : (array) $raw;
		return is_array( $arr ) ? array_values( array_filter( $arr, 'is_array' ) ) : array();
	}

	/** JetFormBuilder macros: %field_name% is an answer, %admin_email% and %site_title% are site values. */
	private function convert_tags( string $text, array $keys ): string {
		return (string) preg_replace_callback(
			'/%([A-Za-z0-9_\-:]+)%/',
			static function ( array $m ) use ( $keys ): string {
				$tag = $m[1];
				if ( 'admin_email' === $tag ) {
					return '[_site_admin_email]';
				}
				if ( 'site_title' === $tag ) {
					return '[_site_title]';
				}
				if ( 0 === strpos( $tag, 'FIELD::' ) ) {
					$tag = substr( $tag, 7 );
				}
				return in_array( $tag, $keys, true ) ? '[' . $tag . ']' : $m[0];
			},
			$text
		);
	}

	/**
	 * Normalised notification mail settings (the first send_email action). Null when the form does not exist.
	 *
	 * @return array<string,mixed>|null
	 */
	public function mail_config( string $external_id ): ?array {
		$id   = (int) preg_replace( '/[^0-9]/', '', $external_id );
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post || self::POST_TYPE !== $post->post_type ) {
			return null;
		}
		$keys = array_column( $this->fields_of( (string) $post->post_content ), 'key' );
		$cfg  = null;
		foreach ( $this->actions_of( $id ) as $a ) {
			if ( 'send_email' === (string) ( $a['type'] ?? '' ) ) {
				$cfg = (array) ( $a['settings'] ?? array() );
				break;
			}
		}
		if ( null === $cfg ) {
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
		// Recipient: the site admin (default), a custom address or the address the visitor typed into a field.
		$to = (string) ( $cfg['mail_to'] ?? 'admin' );
		if ( 'form' === $to ) {
			$recipient = '' !== (string) ( $cfg['from_field'] ?? '' ) ? '[' . $cfg['from_field'] . ']' : '';
		} elseif ( 'custom' === $to ) {
			$recipient = $this->convert_tags( (string) ( $cfg['custom_email'] ?? '' ), $keys );
		} else {
			$recipient = '[_site_admin_email]';
		}
		// Reply-To: a form field (default) or a custom address.
		$reply = '';
		if ( 'custom' === (string) ( $cfg['reply_to'] ?? 'form' ) ) {
			$reply = $this->convert_tags( (string) ( $cfg['reply_to_email'] ?? '' ), $keys );
		} elseif ( '' !== (string) ( $cfg['reply_from_field'] ?? '' ) ) {
			$reply = '[' . $cfg['reply_from_field'] . ']';
		}
		$from = trim( (string) ( $cfg['from_address'] ?? '' ) );
		$name = trim( (string) ( $cfg['from_name'] ?? '' ) );
		return array(
			'active'    => true,
			'recipient' => $recipient,
			// Without a From address JetFormBuilder uses the site's admin address.
			'sender'    => '' !== $from ? ( '' !== $name ? $name . ' <' . $this->convert_tags( $from, $keys ) . '>' : $this->convert_tags( $from, $keys ) ) : '[_site_admin_email]',
			'subject'   => $this->convert_tags( (string) ( $cfg['subject'] ?? '' ), $keys ),
			'body'      => $this->convert_tags( (string) ( $cfg['content'] ?? '' ), $keys ),
			'headers'   => '' !== $reply ? 'Reply-To: ' . $reply : '',
			'fields'    => $keys,
		);
	}

	/**
	 * Find posts that embed each form (the jet-forms/form-block block or the [jet_fb_form form_id=] shortcode).
	 *
	 * @param array<string,array<string,mixed>> $forms keyed by external id (modified in place).
	 */
	private function attach_locations( array &$forms ): void {
		if ( ! $forms ) {
			return;
		}
		$like_code  = '%' . Db::like( '[jet_fb_form' ) . '%';
		$like_block = '%' . Db::like( 'wp:jet-forms/form-block' ) . '%';
		$rows       = Db::results( "SELECT ID, post_content FROM {wp:posts} WHERE ( post_content LIKE %s OR post_content LIKE %s ) AND post_status IN ('publish','private','draft','pending','future') AND post_type NOT IN ('revision','nav_menu_item','jet-form-builder') LIMIT 1000", array( $like_code, $like_block ) );

		foreach ( $rows as $row ) {
			$refs = array();
			if ( preg_match_all( '/\[jet_fb_form\s+([^\]]*)\]/', (string) $row->post_content, $m ) ) {
				foreach ( $m[1] as $raw ) {
					$atts = shortcode_parse_atts( $raw );
					if ( is_array( $atts ) && isset( $atts['form_id'] ) ) {
						$refs[] = array( (string) $atts['form_id'], 'shortcode' );
					}
				}
			}
			if ( preg_match_all( '/<!--\s*wp:jet-forms\/form-block\s+(\{[^}]*\})/', (string) $row->post_content, $m ) ) {
				foreach ( $m[1] as $json ) {
					$attrs = json_decode( $json, true );
					if ( is_array( $attrs ) && isset( $attrs['form_id'] ) ) {
						$refs[] = array( (string) $attrs['form_id'], 'block' );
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
	 * Capture happens on `jet-form-builder/form-handler/after-send`, for successful submissions only. Any error is
	 * swallowed and logged: the visitor's form must behave exactly as without us.
	 */
	public function register_capture_hooks( callable $recorder ): void {
		add_action(
			'jet-form-builder/form-handler/after-send',
			function ( $handler, $is_success = true ) use ( $recorder ) {
				try {
					if ( ! $is_success || ! function_exists( 'jet_fb_context' ) ) {
						return;
					}
					$request = (array) jet_fb_context()->resolve_request();
					$recorder( $this->normalize( array(
						'form_id' => (int) $handler->get_form_id(),
						'request' => $request,
					) ) );
				} catch ( \Throwable $e ) {
					\InquiryWarden\Logging\Logger::error( 'JetFormBuilder capture failed: ' . $e->getMessage(), array(), 'integration', 'jetform_capture' );
				}
			},
			5,
			2
		);
	}

	/**
	 * Convert a JetFormBuilder submission into the normalized contract.
	 *
	 * @param array<string,mixed> $data form_id and request (field name => value)
	 * @return array<string,mixed>
	 */
	public function normalize( array $data ): array {
		$form_id = (int) ( $data['form_id'] ?? 0 );
		$post    = $form_id > 0 ? get_post( $form_id ) : null;
		$out     = array();
		$request = (array) ( $data['request'] ?? array() );
		foreach ( $post ? $this->fields_of( (string) $post->post_content ) : array() as $f ) {
			if ( ! array_key_exists( $f['key'], $request ) ) {
				continue;
			}
			$value = $request[ $f['key'] ];
			$out[] = array(
				'key'   => (string) $f['key'],
				'label' => (string) $f['label'],
				'type'  => (string) $f['type'],
				'value' => is_array( $value ) ? array_values( array_map( static fn( $v ) => is_scalar( $v ) ? (string) $v : '', $value ) ) : (string) $value,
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
			'attachments'            => array(),
			'is_synthetic'           => false,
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
				foreach ( array( '[jet_fb_form', 'wp:jet-forms/form-block' ) as $needle ) {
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
