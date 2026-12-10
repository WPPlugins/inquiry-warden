<?php
namespace InquiryWarden\Adapters;

use InquiryWarden\Database\Db;
defined( 'ABSPATH' ) || exit;

/**
 * Formidable Forms adapter. Forms, fields and email actions are read through Formidable's own model classes
 * (FrmForm, FrmField, FrmFormAction), submissions are captured on its official `frm_after_create_entry` action,
 * which fires once the entry and its answers are saved. Formidable draws the form on the server, so the basic check can
 * see the fields (named item_meta[ID]).
 */
final class FormidableAdapter extends AbstractAdapter {

	/** Field types that carry nothing the visitor typed. */
	private const SKIP = array( 'html', 'divider', 'end_divider', 'break', 'submit', 'captcha', 'summary', 'credit_card_ignored' );

	protected function plugin_file(): string {
		return 'formidable/formidable.php';
	}

	public function is_available(): bool {
		return parent::is_available() && class_exists( 'FrmForm' ) && class_exists( 'FrmField' );
	}

	public function slug(): string {
		return 'formidable';
	}

	public function label(): string {
		return 'Formidable Forms';
	}

	public function official_source(): string {
		return 'https://wordpress.org/plugins/formidable/';
	}

	public function capabilities(): array {
		return array( 'discover', 'fields', 'locations', 'capture', 'attachments', 'notification_settings' );
	}

	/** @return array<string,mixed> */
	public function frontend_markers( string $external_id ): array {
		$id = preg_replace( '/[^0-9]/', '', $external_id );
		return array(
			'form_xpath'  => "//div[@id='frm_form_{$id}_container']//form",
			'form_css'    => "#frm_form_{$id}_container form",
			'error_css'   => '.frm_error',
			'wrap_css'    => '.frm_form_field',
			'script_hint' => 'formidable',
			'protections' => array_values( array_intersect( array_column( $this->protections( $external_id ), 'type' ), \InquiryWarden\Testing\Protection::PAGE_TYPES ) ),
		);
	}

	/**
	 * A captcha field means the spam widget chosen in Formidable's global settings (no keys are read, only which one).
	 *
	 * @return array<int,array{type:string,source:string}>
	 */
	public function protections( string $external_id ): array {
		$out = array();
		foreach ( $this->field_rows( (int) preg_replace( '/[^0-9]/', '', $external_id ) ) as $f ) {
			if ( 'captcha' !== (string) $f->type ) {
				continue;
			}
			$active = 'recaptcha';
			if ( class_exists( 'FrmAppHelper' ) && method_exists( 'FrmAppHelper', 'get_settings' ) ) {
				$s      = \FrmAppHelper::get_settings();
				$active = isset( $s->active_captcha ) && '' !== (string) $s->active_captcha ? (string) $s->active_captcha : 'recaptcha';
			}
			$map   = array(
				'recaptcha' => 'recaptcha',
				'hcaptcha'  => 'hcaptcha',
				'turnstile' => 'turnstile',
			);
			$out[] = array(
				'type'   => $map[ $active ] ?? 'recaptcha',
				'source' => 'form_field',
			);
		}
		return $out;
	}

	/** @return array<int,object> */
	private function field_rows( int $form_id ): array {
		if ( $form_id <= 0 || ! class_exists( 'FrmField' ) ) {
			return array();
		}
		return array_values( (array) \FrmField::get_all_for_form( $form_id ) );
	}

	public function discover_forms(): array {
		if ( ! class_exists( 'FrmForm' ) ) {
			return array();
		}
		$forms = array();
		foreach ( (array) \FrmForm::getAll( array( 'is_template' => 0, 'parent_form_id' => 0 ) ) as $form ) {
			$id     = (int) $form->id;
			$fields = $this->fields_of( $id );
			$status = (string) $form->status;
			$forms[ (string) $id ] = $this->descriptor(
				array(
					'external_id' => (string) $id,
					'name'        => (string) $form->name,
					'status'      => 'trash' === $status ? 'trashed' : ( 'published' === $status ? 'active' : 'draft' ),
					'fields'      => $fields,
					'settings'    => array(
						'fields'  => $fields,
						'actions' => array_map( static fn( $a ) => array( (string) $a->post_excerpt, (string) $a->post_status ), $this->action_posts( $id, 'all' ) ),
					),
					'locations'   => array(),
				)
			);
		}
		$this->attach_locations( $forms );
		return array_values( $forms );
	}

	/** @return array<int,array<string,mixed>> */
	private function fields_of( int $form_id ): array {
		$fields = array();
		foreach ( $this->field_rows( $form_id ) as $f ) {
			$type = (string) $f->type;
			if ( in_array( $type, self::SKIP, true ) ) {
				continue;
			}
			$label    = trim( (string) $f->name );
			$id       = (int) $f->id;
			$fields[] = array(
				'key'        => 'field_' . $id,
				'label'      => '' !== $label ? $label : 'field_' . $id,
				'type'       => $type,
				'required'   => ! empty( $f->required ),
				// An upload field is posted as file{id}; every other field as item_meta[{id}].
				'input_name' => 'file' === $type ? 'file' . $id : 'item_meta[' . $id . ']',
			);
		}
		return $fields;
	}

	/** @return array<int,object> */
	private function action_posts( int $form_id, string $type ): array {
		if ( $form_id <= 0 || ! class_exists( 'FrmFormAction' ) ) {
			return array();
		}
		return array_values( (array) \FrmFormAction::get_action_for_form( $form_id, $type ) );
	}

	/** Formidable tags are square-bracket tags: [12] is field 12, [admin_email], [sitename], [default-message]. */
	private function convert_tags( string $text, array $keys ): string {
		// Formidable stores the settings with < and > as entities (&lt;Name&gt;).
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		return (string) preg_replace_callback(
			'/\[([^\[\]]+)\]/',
			static function ( array $m ) use ( $keys ): string {
				$tag = trim( $m[1] );
				if ( in_array( $tag, array( 'admin_email', 'default-email' ), true ) ) {
					return '[_site_admin_email]';
				}
				if ( in_array( $tag, array( 'sitename', 'default-from-email' ), true ) ) {
					return 'sitename' === $tag ? '[_site_title]' : '[_site_admin_email]';
				}
				if ( 'default-message' === $tag || 'default-plain' === $tag || 'default-html' === $tag ) {
					return implode( '', array_map( static fn( $k ) => '[' . $k . ']', $keys ) );
				}
				if ( preg_match( '/^(\d+)(?:\s|$)/', $tag, $f ) ) {
					return '[field_' . $f[1] . ']';
				}
				return $m[0];
			},
			$text
		);
	}

	/**
	 * Normalised notification mail settings (the first active email action). Null when the form does not exist.
	 *
	 * @return array<string,mixed>|null
	 */
	public function mail_config( string $external_id ): ?array {
		$id = (int) preg_replace( '/[^0-9]/', '', $external_id );
		if ( $id <= 0 || ! class_exists( 'FrmForm' ) || ! \FrmForm::getOne( $id ) ) {
			return null;
		}
		$keys = array_column( $this->fields_of( $id ), 'key' );
		$cfg  = null;
		foreach ( $this->action_posts( $id, 'email' ) as $a ) {
			$c = (array) $a->post_content;
			if ( 'publish' !== (string) $a->post_status ) {
				continue;
			}
			// The notification is the email that does not go to a field (the visitor); an auto-reply is only the fallback.
			if ( ! $cfg || ( preg_match( '/^\[\d+\]/', trim( (string) ( $cfg['email_to'] ?? '' ) ) ) && ! preg_match( '/^\[\d+\]/', trim( (string) ( $c['email_to'] ?? '' ) ) ) ) ) {
				$cfg = $c;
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
		$reply = trim( (string) ( $cfg['reply_to'] ?? '' ) );
		$from  = trim( (string) ( $cfg['from'] ?? '' ) );
		return array(
			'active'    => true,
			'recipient' => $this->convert_tags( (string) ( $cfg['email_to'] ?? '' ), $keys ),
			'sender'    => '' !== $from ? $this->convert_tags( $from, $keys ) : 'wordpress@' . preg_replace( '/^www./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) ),
			'subject'   => $this->convert_tags( (string) ( $cfg['email_subject'] ?? '' ), $keys ),
			'body'      => $this->convert_tags( (string) ( $cfg['email_message'] ?? '' ), $keys ),
			'headers'   => '' !== $reply ? 'Reply-To: ' . $this->convert_tags( $reply, $keys ) : '',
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
		$like_code  = '%' . Db::like( '[formidable' ) . '%';
		$like_block = '%' . Db::like( 'wp:formidable/' ) . '%';
		$rows       = Db::results( "SELECT ID, post_content FROM {wp:posts} WHERE ( post_content LIKE %s OR post_content LIKE %s ) AND post_status IN ('publish','private','draft','pending','future') AND post_type NOT IN ('revision','nav_menu_item') LIMIT 1000", array( $like_code, $like_block ) );

		foreach ( $rows as $row ) {
			$refs = array();
			if ( preg_match_all( '/\[formidable\s+([^\]]*)\]/', (string) $row->post_content, $m ) ) {
				foreach ( $m[1] as $raw ) {
					$atts = shortcode_parse_atts( $raw );
					if ( is_array( $atts ) && isset( $atts['id'] ) ) {
						$refs[] = array( (string) $atts['id'], 'shortcode' );
					}
				}
			}
			if ( preg_match_all( '/<!--\s*wp:formidable\/[a-z\-]+\s+(\{[^}]*\})/', (string) $row->post_content, $m ) ) {
				foreach ( $m[1] as $json ) {
					$attrs = json_decode( $json, true );
					if ( is_array( $attrs ) && isset( $attrs['formId'] ) ) {
						$refs[] = array( (string) $attrs['formId'], 'block' );
					}
				}
			}
			foreach ( $refs as list( $ref, $source ) ) {
				// A form can be given by its key as well as its number.
				if ( ! isset( $forms[ $ref ] ) && class_exists( 'FrmForm' ) && ! ctype_digit( $ref ) ) {
					$f   = \FrmForm::getOne( $ref );
					$ref = $f ? (string) $f->id : $ref;
				}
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
	 * Capture happens on `frm_after_create_entry`. Any error is swallowed and logged: the visitor's form must behave
	 * exactly as without us.
	 */
	public function register_capture_hooks( callable $recorder ): void {
		add_action(
			'frm_after_create_entry',
			function ( $entry_id, $form_id, $args = array() ) use ( $recorder ) {
				try {
					if ( ! class_exists( 'FrmEntry' ) || ! empty( $args['is_child'] ) ) {
						return;
					}
					$entry = \FrmEntry::getOne( (int) $entry_id, true );
					if ( ! $entry || ! empty( $entry->is_draft ) ) {
						return;
					}
					$recorder( $this->normalize( $this->entry_array( $entry ) ) );
				} catch ( \Throwable $e ) {
					\InquiryWarden\Logging\Logger::error( 'Formidable capture failed: ' . $e->getMessage(), array(), 'integration', 'formidable_capture' );
				}
			},
			5,
			3
		);
	}

	/** @return array<string,mixed> the entry as plain data: id, form_id, ip, referrer, metas (field id => value) */
	private function entry_array( object $entry ): array {
		// Formidable stores the description as JSON (older versions: serialized).
		$desc = $entry->description ?? array();
		if ( is_string( $desc ) ) {
			$json = json_decode( $desc, true );
			$desc = is_array( $json ) ? $json : maybe_unserialize( $desc );
		}
		return array(
			'id'       => (int) $entry->id,
			'form_id'  => (int) $entry->form_id,
			'ip'       => (string) ( $entry->ip ?? '' ),
			'referrer' => is_array( $desc ) ? (string) ( $desc['referrer'] ?? '' ) : '',
			'browser'  => is_array( $desc ) ? (string) ( $desc['browser'] ?? '' ) : '',
			'metas'    => (array) ( $entry->metas ?? array() ),
		);
	}

	/**
	 * Convert a Formidable entry into the normalized contract.
	 *
	 * @param array<string,mixed> $data id, form_id, ip, referrer, browser, metas (field id => value)
	 * @return array<string,mixed>
	 */
	public function normalize( array $data ): array {
		$out         = array();
		$attachments = array();
		foreach ( $this->field_rows( (int) ( $data['form_id'] ?? 0 ) ) as $f ) {
			$type = (string) $f->type;
			if ( in_array( $type, self::SKIP, true ) ) {
				continue;
			}
			$id    = (int) $f->id;
			$value = ( (array) ( $data['metas'] ?? array() ) )[ $id ] ?? '';
			if ( 'file' === $type ) {
				// Formidable stores the media-library id (or ids) of each uploaded file.
				$names = array();
				foreach ( array_filter( (array) $value, 'is_scalar' ) as $att ) {
					$file          = $this->file_of( (int) $att );
					$attachments[] = $file;
					$names[]       = $file['name'];
				}
				$value = $names;
			}
			if ( is_array( $value ) ) {
				$value = array_values( array_map( static fn( $v ) => is_scalar( $v ) ? (string) $v : implode( ' ', array_filter( (array) $v, 'is_scalar' ) ), $value ) );
			} else {
				$value = (string) $value;
			}
			$label = trim( (string) $f->name );
			$out[] = array(
				'key'   => 'field_' . $id,
				'label' => '' !== $label ? $label : 'field_' . $id,
				'type'  => $type,
				'value' => $value,
			);
		}
		return array(
			'builder'                => $this->slug(),
			'external_form_id'       => (string) ( $data['form_id'] ?? '' ),
			'external_submission_id' => isset( $data['id'] ) ? (string) $data['id'] : null,
			'fields'                 => $out,
			'submitted_at'           => gmdate( 'Y-m-d H:i:s' ),
			'source_url'             => '' !== (string) ( $data['referrer'] ?? '' ) ? esc_url_raw( (string) $data['referrer'] ) : null,
			'meta'                   => array(
				'ip'         => sanitize_text_field( (string) ( $data['ip'] ?? '' ) ),
				'user_agent' => sanitize_text_field( (string) ( $data['browser'] ?? '' ) ),
			),
			'attachments'            => $attachments,
			'is_synthetic'           => false,
		);
	}

	/** @return array{name:string,path:?string,mime:?string,size:int} */
	private function file_of( int $attachment_id ): array {
		$path = $attachment_id > 0 ? (string) get_attached_file( $attachment_id ) : '';
		$ok   = '' !== $path && is_readable( $path );
		return array(
			'name' => '' !== $path ? basename( $path ) : 'file-' . $attachment_id,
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
		// Formidable keeps forms in its own tables: its builder saves through these actions.
		foreach ( array( 'frm_update_form', 'frm_create_form', 'frm_after_duplicate_form', 'frm_destroy_form', 'frm_update_field', 'frm_after_save_action' ) as $hook ) {
			add_action( $hook, $fire );
		}
		add_action(
			'post_updated',
			static function ( $post_id, $after, $before ) use ( $fire ) {
				foreach ( array( '[formidable', 'wp:formidable/' ) as $needle ) {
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
