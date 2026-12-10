<?php
namespace InquiryWarden\Adapters;

use InquiryWarden\Database\Db;
defined( 'ABSPATH' ) || exit;

/**
 * WS Form adapter. Forms, fields and actions are read through WS Form's own classes (WS_Form_Form), submissions are
 * captured on its official `wsf_submit_post_complete` action, which fires once the submit API has finished. WS Form draws
 * the form with JavaScript, so the page HTML only holds the container `#ws-form-ID`; the basic check therefore finds the form
 * but cannot see the fields.
 */
final class WsFormAdapter extends AbstractAdapter {

	/** Field types that carry nothing the visitor typed. */
	private const SKIP = array( 'submit', 'save', 'reset', 'clear', 'button', 'section_icons', 'spacer', 'divider', 'html', 'texteditor', 'message', 'progress', 'tab_next', 'tab_previous', 'recaptcha', 'hcaptcha', 'turnstile', 'hidden', 'price_subtotal', 'price_total', 'cart_price', 'cart_total', 'ecommerce_cart_total' );

	protected function plugin_file(): string {
		return 'ws-form/ws-form.php';
	}

	public function is_available(): bool {
		return parent::is_available() && class_exists( 'WS_Form_Form' );
	}

	public function slug(): string {
		return 'wsform';
	}

	public function label(): string {
		return 'WS Form';
	}

	public function official_source(): string {
		return 'https://wordpress.org/plugins/ws-form/';
	}

	public function capabilities(): array {
		return array( 'discover', 'fields', 'locations', 'capture', 'notification_settings' );
	}

	/** @return array<string,mixed> */
	public function frontend_markers( string $external_id ): array {
		$id = preg_replace( '/[^0-9]/', '', $external_id );
		return array(
			'form_xpath'  => "//form[@id='ws-form-{$id}']",
			'form_css'    => "#ws-form-{$id}",
			'error_css'   => '.wsf-invalid-feedback',
			'wrap_css'    => '.wsf-field-wrapper',
			'script_hint' => 'ws-form',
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
		$map = array(
			'recaptcha' => 'recaptcha',
			'hcaptcha'  => 'hcaptcha',
			'turnstile' => 'turnstile',
		);
		$out = array();
		foreach ( $this->all_fields( (int) preg_replace( '/[^0-9]/', '', $external_id ) ) as $f ) {
			if ( isset( $map[ (string) $f->type ] ) ) {
				$out[] = array( 'type' => $map[ (string) $f->type ], 'source' => 'form_field' );
			}
		}
		return $out;
	}

	/** @return object|null the form as WS Form reads it (meta and groups), or null */
	private function form_object( int $id ): ?object {
		if ( $id <= 0 || ! class_exists( 'WS_Form_Form' ) ) {
			return null;
		}
		try {
			$f     = new \WS_Form_Form();
			$f->id = $id;
			$o     = $f->db_read( true, true, false, false, true );
			return is_object( $o ) ? $o : null;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/** @return array<int,object> every field of the form, in page order */
	private function all_fields( int $id ): array {
		$o   = $this->form_object( $id );
		$out = array();
		foreach ( (array) ( $o->groups ?? array() ) as $g ) {
			foreach ( (array) ( $g->sections ?? array() ) as $s ) {
				foreach ( (array) ( $s->fields ?? array() ) as $f ) {
					$out[] = $f;
				}
			}
		}
		return $out;
	}

	public function discover_forms(): array {
		if ( ! class_exists( 'WS_Form_Form' ) ) {
			return array();
		}
		$forms = array();
		try {
			$rows = ( new \WS_Form_Form() )->db_read_all( '', '', '', '', '', false, true );
		} catch ( \Throwable $e ) {
			return array();
		}
		foreach ( (array) $rows as $row ) {
			$id     = (int) $row['id'];
			$status = (string) ( $row['status'] ?? 'publish' );
			$fields = $this->fields_of( $id );
			$forms[ (string) $id ] = $this->descriptor(
				array(
					'external_id' => (string) $id,
					'name'        => (string) ( $row['label'] ?? '' ),
					'status'      => 'trash' === $status ? 'trashed' : ( 'publish' === $status ? 'active' : 'draft' ),
					'fields'      => $fields,
					'settings'    => array(
						'fields'  => $fields,
						'actions' => array_map( static fn( $a ) => (string) ( $a['id'] ?? '' ), $this->actions_of( $id ) ),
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
		$out = array();
		foreach ( $this->all_fields( $id ) as $f ) {
			$type = (string) $f->type;
			if ( in_array( $type, self::SKIP, true ) ) {
				continue;
			}
			$fid   = (int) $f->id;
			$label = trim( (string) ( $f->label ?? '' ) );
			$out[] = array(
				'key'        => 'field_' . $fid,
				'label'      => '' !== $label ? $label : 'field_' . $fid,
				'type'       => $type,
				'required'   => 'on' === (string) ( $f->meta->required ?? '' ),
				'input_name' => 'field_' . $fid,
			);
		}
		return $out;
	}

	/** @return array<int,array<string,mixed>> the actions of the form: id (email, database ...) and meta */
	private function actions_of( int $id ): array {
		$o    = $this->form_object( $id );
		$rows = $o->meta->action->groups[0]->rows ?? array();
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$json = is_object( $row ) ? ( $row->data[1] ?? '' ) : '';
			$a    = is_string( $json ) && '' !== $json ? json_decode( $json, true ) : null;
			if ( is_array( $a ) && ! empty( $a['id'] ) ) {
				$out[] = array(
					'id'   => (string) $a['id'],
					'meta' => (array) ( $a['meta'] ?? array() ),
				);
			}
		}
		return $out;
	}

	/** WS Form variables: #field(12) is an answer, #blog_admin_email and #blog_name are site values, #email_submission lists every answer. */
	private function convert_tags( string $text, array $keys ): string {
		$text = (string) preg_replace( '/#field\(\s*(\d+)[^)]*\)/', '[field_$1]', $text );
		$text = str_replace( array( '#blog_admin_email', '#admin_email' ), '[_site_admin_email]', $text );
		$text = str_replace( '#blog_name', '[_site_title]', $text );
		$all  = implode( '', array_map( static fn( $k ) => '[' . $k . ']', $keys ) );
		return str_replace( array( '#email_submission', '#submit_fields' ), $all, $text );
	}

	/**
	 * Normalised notification mail settings (the first email action). Null when the form does not exist.
	 *
	 * @return array<string,mixed>|null
	 */
	public function mail_config( string $external_id ): ?array {
		$id = (int) preg_replace( '/[^0-9]/', '', $external_id );
		if ( null === $this->form_object( $id ) ) {
			return null;
		}
		$keys = array_column( $this->fields_of( $id ), 'key' );
		$cfg  = null;
		foreach ( $this->actions_of( $id ) as $a ) {
			if ( 'email' === $a['id'] ) {
				$cfg = $a['meta'];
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
		$to = array();
		foreach ( (array) ( $cfg['action_email_to'] ?? array() ) as $row ) {
			$v = is_array( $row ) ? (string) ( $row['action_email_email'] ?? '' ) : '';
			if ( '' !== $v ) {
				$to[] = $this->convert_tags( $v, $keys );
			}
		}
		$reply = trim( (string) ( $cfg['action_email_reply_to_email'] ?? '' ) );
		$from  = trim( (string) ( $cfg['action_email_from_email'] ?? '' ) );
		$body  = (string) ( $cfg['action_email_message_textarea'] ?? $cfg['action_email_message_text_editor'] ?? $cfg['action_email_message_html_editor'] ?? '' );
		foreach ( array( 'action_email_message_text_editor', 'action_email_message_html_editor', 'action_email_message_textarea' ) as $k ) {
			if ( '' !== trim( (string) ( $cfg[ $k ] ?? '' ) ) ) {
				$body = (string) $cfg[ $k ];
				break;
			}
		}
		return array(
			'active'    => true,
			'recipient' => implode( ',', $to ),
			'sender'    => '' !== $from ? $this->convert_tags( $from, $keys ) : '[_site_admin_email]',
			'subject'   => $this->convert_tags( (string) ( $cfg['action_email_subject'] ?? '' ), $keys ),
			'body'      => $this->convert_tags( $body, $keys ),
			'headers'   => '' !== $reply ? 'Reply-To: ' . $this->convert_tags( $reply, $keys ) : '',
			'fields'    => $keys,
		);
	}

	/**
	 * Find posts that embed each form (shortcode or block markup).
	 *
	 * @param array<string,array<string,mixed>> $forms keyed by external id (modified in place).
	 */
	private function attach_locations( array &$forms ): void {
		if ( ! $forms ) {
			return;
		}
		$like_code  = '%' . Db::like( '[ws_form' ) . '%';
		$like_block = '%' . Db::like( 'wp:wsf-block/form-add' ) . '%';
		$rows       = Db::results( "SELECT ID, post_content FROM {wp:posts} WHERE ( post_content LIKE %s OR post_content LIKE %s ) AND post_status IN ('publish','private','draft','pending','future') AND post_type NOT IN ('revision','nav_menu_item') LIMIT 1000", array( $like_code, $like_block ) );
		foreach ( $rows as $row ) {
			$refs = array();
			if ( preg_match_all( '/\[ws_form\s+([^\]]*)\]/', (string) $row->post_content, $m ) ) {
				foreach ( $m[1] as $raw ) {
					$atts = shortcode_parse_atts( $raw );
					if ( is_array( $atts ) && isset( $atts['id'] ) ) {
						$refs[] = array( (string) $atts['id'], 'shortcode' );
					}
				}
			}
			if ( preg_match_all( '/<!--\s*wp:wsf-block\/form-add\s+(\{[^}]*\})/', (string) $row->post_content, $m ) ) {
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
	 * Capture happens on `wsf_submit_post_complete`. Any error is swallowed and logged: the visitor's form must behave
	 * exactly as without us.
	 */
	public function register_capture_hooks( callable $recorder ): void {
		add_action(
			'wsf_submit_post_complete',
			function ( $submit ) use ( $recorder ) {
				try {
					$meta = is_object( $submit ) ? (array) ( $submit->meta ?? array() ) : array();
					$recorder( $this->normalize( array(
						'form_id'    => (int) ( $submit->form_id ?? 0 ),
						'submit_id'  => (int) ( $submit->id ?? 0 ),
						'meta'       => $meta,
					) ) );
				} catch ( \Throwable $e ) {
					\InquiryWarden\Logging\Logger::error( 'WS Form capture failed: ' . $e->getMessage(), array(), 'integration', 'wsform_capture' );
				}
			},
			5,
			1
		);
	}

	/**
	 * Convert a WS Form submission into the normalized contract.
	 *
	 * @param array<string,mixed> $data form_id, submit_id and meta (field_ID => value or [ 'value' => ... ])
	 * @return array<string,mixed>
	 */
	public function normalize( array $data ): array {
		$out  = array();
		$meta = (array) ( $data['meta'] ?? array() );
		foreach ( $this->fields_of( (int) ( $data['form_id'] ?? 0 ) ) as $f ) {
			if ( ! array_key_exists( $f['key'], $meta ) ) {
				continue;
			}
			$v = $meta[ $f['key'] ];
			if ( is_array( $v ) && array_key_exists( 'value', $v ) ) {
				$v = $v['value'];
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
			'external_form_id'       => (string) ( $data['form_id'] ?? '' ),
			'external_submission_id' => ! empty( $data['submit_id'] ) ? (string) $data['submit_id'] : null,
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
		// WS Form keeps forms in its own tables; its builder saves through these actions.
		foreach ( array( 'wsf_form_create', 'wsf_form_update', 'wsf_form_publish', 'wsf_form_delete', 'wsf_form_trash' ) as $hook ) {
			add_action( $hook, $fire );
		}
		add_action(
			'post_updated',
			static function ( $post_id, $after, $before ) use ( $fire ) {
				foreach ( array( '[ws_form', 'wp:wsf-block/form-add' ) as $needle ) {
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
