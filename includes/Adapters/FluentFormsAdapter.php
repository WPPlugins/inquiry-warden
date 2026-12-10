<?php
namespace InquiryWarden\Adapters;

use InquiryWarden\Database\Db;
defined( 'ABSPATH' ) || exit;

/**
 * Fluent Forms (free and Pro) adapter. Forms are read with Fluent Forms' own query builder (wpFluent()) from its
 * `fluentform_forms` table, submissions are captured on its official `fluentform/submission_inserted` action
 * (fired after its own validation, spam checks and the insert).
 */
final class FluentFormsAdapter extends AbstractAdapter {

	/** Elements that only lay the form out, show content or are the spam widget: nothing to submit. */
	private const LAYOUT = array( 'custom_html', 'section_break', 'form_step', 'shortcode', 'welcome_screen', 'button', 'custom_submit_button', 'recaptcha', 'hcaptcha', 'turnstile', 'save_progress_button', 'payment_summary_component', 'payment_method', 'subscription_payment_component' );

	/** Elements that group other fields in the editor. */
	private const GROUPS = array( 'container', 'repeater_container' );

	protected function plugin_file(): string {
		return 'fluentform/fluentform.php';
	}

	/** Fluent Forms and Fluent Forms Pro are separate plugins; the form engine is the free one. */
	public function is_available(): bool {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return is_plugin_active( 'fluentform/fluentform.php' ) && function_exists( 'wpFluent' );
	}

	public function slug(): string {
		return 'fluentforms';
	}

	public function label(): string {
		return 'Fluent Forms';
	}

	public function official_source(): string {
		return 'https://wordpress.org/plugins/fluentform/';
	}

	public function capabilities(): array {
		return array( 'discover', 'fields', 'locations', 'capture', 'attachments', 'notification_settings' );
	}

	/**
	 * Fluent Forms renders <form data-form_id="ID" id="fluentform_ID" class="frm-fluent-form ...">.
	 *
	 * @return array<string,mixed>
	 */
	public function frontend_markers( string $external_id ): array {
		$id = preg_replace( '/[^0-9]/', '', $external_id );
		return array(
			'form_xpath'  => "//form[@data-form_id='{$id}' and contains(concat(' ', normalize-space(@class), ' '), ' frm-fluent-form ')]",
			'form_css'    => "form.frm-fluent-form[data-form_id='{$id}']",
			'error_css'   => '.ff-el-is-error, .text-danger',
			'wrap_css'    => '.ff-el-group',
			'script_hint' => 'fluentform',
			'protections' => array_values( array_intersect( array_column( $this->protections( $external_id ), 'type' ), \InquiryWarden\Testing\Protection::PAGE_TYPES ) ),
		);
	}

	/**
	 * Spam widgets the form has as fields (no keys or secrets are read, only yes/no).
	 *
	 * @return array<int,array{type:string,source:string}>
	 */
	public function protections( string $external_id ): array {
		$out  = array();
		$form = $this->row( (int) preg_replace( '/[^0-9]/', '', $external_id ) );
		if ( ! $form ) {
			return $out;
		}
		$types = array();
		$this->walk( (array) ( json_decode( (string) $form->form_fields, true )['fields'] ?? array() ), static function ( $el ) use ( &$types ) {
			$types[] = (string) ( $el['element'] ?? '' );
		}, true );
		foreach ( array( 'recaptcha', 'hcaptcha', 'turnstile' ) as $t ) {
			if ( in_array( $t, $types, true ) ) {
				$out[] = array(
					'type'   => $t,
					'source' => 'form_field',
				);
			}
		}
		return $out;
	}

	/**
	 * Normalised notification mail settings (the first enabled email notification). Null when the form does not exist.
	 * Fluent Forms smart tags are translated to the bracket tags the check understands (see MailTags).
	 *
	 * @return array<string,mixed>|null
	 */
	public function mail_config( string $external_id ): ?array {
		$id   = (int) preg_replace( '/[^0-9]/', '', $external_id );
		$form = $this->row( $id );
		if ( ! $form ) {
			return null;
		}
		$def  = json_decode( (string) $form->form_fields, true );
		$keys = array_column( $this->fields_of( is_array( $def ) ? $def : array() ), 'key' );
		$tr   = static fn( $v ) => MailTags::convert( (string) $v, MailTags::FLUENT, $keys );
		$rows = wpFluent()->table( 'fluentform_form_meta' )->where( 'form_id', $id )->where( 'meta_key', 'notifications' )->orderBy( 'id', 'ASC' )->get();
		$cfg  = null;
		foreach ( is_object( $rows ) && method_exists( $rows, 'all' ) ? $rows->all() : (array) $rows as $row ) {
			$n = json_decode( (string) $row->value, true );
			if ( is_array( $n ) && ! empty( $n['enabled'] ) ) {
				$cfg = $n;
				break;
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
		$send = (array) ( $cfg['sendTo'] ?? array() );
		switch ( (string) ( $send['type'] ?? 'email' ) ) {
			case 'field':
				$to = '' !== (string) ( $send['field'] ?? '' ) ? '[' . $send['field'] . ']' : '';
				break;
			case 'routing':
				$to = implode( ',', array_filter( array_map( static fn( $r ) => trim( (string) ( $r['input_value'] ?? '' ) ), (array) ( $send['routing'] ?? array() ) ) ) );
				break;
			default:
				$to = $tr( $send['email'] ?? '' );
		}
		$reply = trim( (string) ( $cfg['replyTo'] ?? '' ) );
		return array(
			'active'    => true,
			'recipient' => $to,
			'sender'    => $tr( $cfg['fromEmail'] ?? '' ),
			'subject'   => $tr( $cfg['subject'] ?? '' ),
			'body'      => $tr( $cfg['message'] ?? '' ),
			'headers'   => '' !== $reply ? 'Reply-To: ' . $tr( $reply ) : '',
			'fields'    => $keys,
		);
	}

	/** @return object|null the form row */
	private function row( int $id ) {
		if ( $id <= 0 || ! function_exists( 'wpFluent' ) ) {
			return null;
		}
		$row = wpFluent()->table( 'fluentform_forms' )->where( 'id', $id )->first();
		return $row ?: null;
	}

	public function discover_forms(): array {
		if ( ! function_exists( 'wpFluent' ) ) {
			return array();
		}
		$rows  = wpFluent()->table( 'fluentform_forms' )->orderBy( 'id', 'ASC' )->get();
		$forms = array();
		// The query builder returns a collection; its items are the rows.
		foreach ( is_object( $rows ) && method_exists( $rows, 'all' ) ? $rows->all() : (array) $rows as $row ) {
			$def      = json_decode( (string) $row->form_fields, true );
			$def      = is_array( $def ) ? $def : array();
			$settings = array(
				'status' => (string) $row->status,
				'type'   => (string) ( $row->type ?? '' ),
				'fields' => $def['fields'] ?? array(),
			);
			$forms[ (string) $row->id ] = $this->descriptor(
				array(
					'external_id' => (string) $row->id,
					'name'        => (string) $row->title,
					'status'      => 'published' === (string) $row->status ? 'active' : 'draft',
					'fields'      => $this->fields_of( $def ),
					'settings'    => $settings,
					'locations'   => array(),
				)
			);
		}
		$this->attach_locations( $forms );
		return array_values( $forms );
	}

	/**
	 * Visit every element of a (nested) field list.
	 *
	 * @param array<int,mixed> $fields
	 */
	private function walk( array $fields, callable $fn, bool $include_layout = false ): void {
		foreach ( $fields as $el ) {
			if ( ! is_array( $el ) ) {
				continue;
			}
			$element = (string) ( $el['element'] ?? '' );
			if ( in_array( $element, self::GROUPS, true ) ) {
				foreach ( (array) ( $el['columns'] ?? array() ) as $col ) {
					$this->walk( (array) ( $col['fields'] ?? array() ), $fn, $include_layout );
				}
				if ( $include_layout ) {
					$fn( $el );
				}
				continue;
			}
			if ( ! $include_layout && in_array( $element, self::LAYOUT, true ) ) {
				continue;
			}
			$fn( $el );
		}
	}

	/**
	 * @param array<string,mixed> $def decoded form_fields
	 * @return array<int,array<string,mixed>>
	 */
	private function fields_of( array $def ): array {
		$fields = array();
		$this->walk( (array) ( $def['fields'] ?? array() ), function ( $el ) use ( &$fields ) {
			$name = (string) ( $el['attributes']['name'] ?? '' );
			if ( '' === $name ) {
				return;
			}
			$label = trim( (string) ( $el['settings']['label'] ?? '' ) );
			if ( '' === $label ) {
				$label = trim( (string) ( $el['settings']['admin_field_label'] ?? '' ) ); // the label shown in the editor when the visitor label is hidden.
			}
			$fields[] = array(
				'key'        => $name,
				'label'      => '' !== $label ? $label : $name,
				'type'       => preg_replace( '/^input_/', '', (string) ( $el['element'] ?? 'text' ) ),
				'required'   => ! empty( $el['settings']['validation_rules']['required']['value'] ),
				// Composite fields (name, address) post their parts as name[part].
				'input_name' => $name,
			);
		} );
		return $fields;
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
		$like_code  = '%' . Db::like( '[fluentform' ) . '%';
		$like_block = '%' . Db::like( 'fluentfom/guten-block' ) . '%';
		$rows       = Db::results( "SELECT ID, post_content FROM {wp:posts} WHERE ( post_content LIKE %s OR post_content LIKE %s ) AND post_status IN ('publish','private','draft','pending','future') AND post_type NOT IN ('revision','nav_menu_item') LIMIT 1000", array( $like_code, $like_block ) );

		foreach ( $rows as $row ) {
			$refs = array();
			if ( preg_match_all( '/\[fluentform\s+([^\]]*)\]/', (string) $row->post_content, $m ) ) {
				foreach ( $m[1] as $raw ) {
					$atts = shortcode_parse_atts( $raw );
					if ( is_array( $atts ) && isset( $atts['id'] ) ) {
						$refs[] = array( (string) $atts['id'], 'shortcode' );
					}
				}
			}
			if ( preg_match_all( '/<!--\s*wp:fluentfom\/guten-block\s+(\{[^}]*\})/', (string) $row->post_content, $m ) ) {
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
	 * Capture happens on `fluentform/submission_inserted`. Any error is swallowed and logged: the visitor's form
	 * must behave exactly as without us.
	 */
	public function register_capture_hooks( callable $recorder ): void {
		add_action(
			'fluentform/submission_inserted',
			function ( $insert_id, $form_data, $form ) use ( $recorder ) {
				try {
					$recorder( $this->normalize( (int) $insert_id, (array) $form_data, $form ) );
				} catch ( \Throwable $e ) {
					\InquiryWarden\Logging\Logger::error( 'Fluent Forms capture failed: ' . $e->getMessage(), array(), 'integration', 'fluentforms_capture' );
				}
			},
			5,
			3
		);
	}

	/**
	 * Convert a Fluent Forms submission into the normalized contract.
	 *
	 * @param array<string,mixed> $form_data posted values by input name (composite fields arrive as arrays)
	 * @param object|array        $form      the Fluent Forms form row
	 * @return array<string,mixed>
	 */
	public function normalize( int $insert_id, array $form_data, $form ): array {
		// Fluent Forms passes a model object (properties through magic access); keep it as is, only arrays are converted.
		if ( is_array( $form ) ) {
			$form = (object) $form;
		}
		$def  = json_decode( (string) ( $form->form_fields ?? '' ), true );
		$out  = array();
		$attachments = array();
		foreach ( $this->fields_of( is_array( $def ) ? $def : array() ) as $f ) {
			$name = $f['key'];
			if ( ! array_key_exists( $name, $form_data ) ) {
				continue;
			}
			$value = $form_data[ $name ];
			if ( in_array( $f['type'], array( 'file', 'image' ), true ) ) {
				// Uploaded files arrive as URLs inside the uploads folder.
				$names = array();
				foreach ( array_filter( (array) $value, 'is_string' ) as $url ) {
					$file          = $this->file_of( (string) $url );
					$attachments[] = $file;
					$names[]       = $file['name'];
				}
				$value = $names;
			}
			if ( is_array( $value ) ) {
				$is_list = array_keys( $value ) === range( 0, count( $value ) - 1 );
				if ( $is_list ) {
					$value = array_values( array_map( 'strval', $value ) ); // checkboxes, multi-selects.
				} else {
					$value = trim( implode( ' ', array_filter( array_map( static fn( $p ) => is_scalar( $p ) ? trim( (string) $p ) : '', $value ), 'strlen' ) ) ); // name, address parts.
				}
			} else {
				$value = (string) $value;
			}
			$out[] = array(
				'key'   => $name,
				'label' => $f['label'],
				'type'  => $f['type'],
				'value' => $value,
			);
		}

		$post_id  = (int) ( $form_data['__fluent_form_embded_post_id'] ?? 0 );
		$page_url = $post_id > 0 ? (string) get_permalink( $post_id ) : '';
		if ( '' === $page_url && ! empty( $form_data['_wp_http_referer'] ) ) {
			$page_url = home_url( (string) $form_data['_wp_http_referer'] );
		}
		return array(
			'builder'                => $this->slug(),
			'external_form_id'       => (string) ( $form->id ?? '' ),
			'external_submission_id' => $insert_id > 0 ? (string) $insert_id : null,
			'fields'                 => $out,
			'submitted_at'           => gmdate( 'Y-m-d H:i:s' ),
			'source_url'             => esc_url_raw( $page_url ) ?: null,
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
		// Fluent Forms has its own form events (no post type): creating, updating, importing, duplicating, deleting.
		foreach ( array( 'fluentform/inserted_new_form', 'fluentform/before_updating_form', 'fluentform/after_save_form_settings', 'fluentform/before_form_delete', 'fluentform/form_duplicated', 'fluentform/form_imported' ) as $hook ) {
			add_action( $hook, $fire );
		}
		// Location changes: a post that contains (or used to contain) a Fluent Forms embed was updated.
		add_action(
			'post_updated',
			static function ( $post_id, $after, $before ) use ( $fire ) {
				foreach ( array( '[fluentform', 'fluentfom/guten-block' ) as $needle ) {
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
