<?php
namespace InquiryWarden\Adapters;

use InquiryWarden\Database\Db;
defined( 'ABSPATH' ) || exit;

/**
 * Gravity Forms adapter (premium plugin). Written against Gravity Forms' documented public API (GFAPI) and actions;
 * it could not be run against the real plugin on the development site (it is not available for free), so it is
 * covered by a CLI test that uses a clearly labelled stand-in of GFAPI. Forms and fields come from GFAPI::get_forms(),
 * submissions from the documented `gform_after_submission` action (fired after validation and spam checks).
 */
final class GravityFormsAdapter extends AbstractAdapter {

	/** Field types that show content or are spam widgets. */
	private const SKIP = array( 'html', 'section', 'page', 'captcha', 'honeypot', 'submit' );

	protected function plugin_file(): string {
		return 'gravityforms/gravityforms.php';
	}

	public function is_available(): bool {
		return parent::is_available() && class_exists( 'GFAPI' );
	}

	public function slug(): string {
		return 'gravityforms';
	}

	public function label(): string {
		return 'Gravity Forms';
	}

	public function official_source(): string {
		return 'https://www.gravityforms.com/';
	}

	public function capabilities(): array {
		return array( 'discover', 'fields', 'locations', 'capture', 'attachments', 'notification_settings' );
	}

	/**
	 * Gravity Forms renders <form id="gform_ID" method="post" ...> (inside <div id="gform_wrapper_ID">).
	 *
	 * @return array<string,mixed>
	 */
	public function frontend_markers( string $external_id ): array {
		$id = preg_replace( '/[^0-9]/', '', $external_id );
		return array(
			'form_xpath'  => "//form[@id='gform_{$id}']",
			'form_css'    => "form#gform_{$id}",
			'error_css'   => '.gfield_validation_message, .validation_error',
			'wrap_css'    => '.gfield',
			'script_hint' => 'gravityforms',
			'protections' => array_values( array_intersect( array_column( $this->protections( $external_id ), 'type' ), \InquiryWarden\Testing\Protection::PAGE_TYPES ) ),
		);
	}

	/**
	 * Spam widgets the form has as fields (only yes/no, no keys).
	 *
	 * @return array<int,array{type:string,source:string}>
	 */
	public function protections( string $external_id ): array {
		$out  = array();
		$form = $this->form( (int) preg_replace( '/[^0-9]/', '', $external_id ) );
		foreach ( (array) ( $form['fields'] ?? array() ) as $f ) {
			if ( 'captcha' === (string) $this->prop( $f, 'type' ) ) {
				$kind  = (string) $this->prop( $f, 'captchaType' );
				$out[] = array(
					'type'   => 'math' === $kind ? 'quiz' : 'recaptcha',
					'source' => 'form_field',
				);
			}
		}
		return $out;
	}

	/** Gravity Forms fields are objects (GF_Field) in current versions and arrays in older ones. @param mixed $f @return mixed */
	private function prop( $f, string $name ) {
		if ( is_array( $f ) ) {
			return $f[ $name ] ?? null;
		}
		return $f->$name ?? null;
	}

	/** @return array<string,mixed> the form, or an empty array */
	private function form( int $id ): array {
		if ( $id <= 0 || ! class_exists( 'GFAPI' ) ) {
			return array();
		}
		$form = \GFAPI::get_form( $id );
		return is_array( $form ) ? $form : array();
	}

	public function discover_forms(): array {
		if ( ! class_exists( 'GFAPI' ) ) {
			return array();
		}
		$forms = array();
		foreach ( (array) \GFAPI::get_forms( null, null ) as $form ) { // all forms, trashed ones included.
			$id     = (int) ( $form['id'] ?? 0 );
			$fields = $this->fields_of( $form );
			$forms[ (string) $id ] = $this->descriptor(
				array(
					'external_id' => (string) $id,
					'name'        => (string) ( $form['title'] ?? '' ),
					'status'      => ! empty( $form['is_trash'] ) ? 'trashed' : ( ! empty( $form['is_active'] ) ? 'active' : 'draft' ),
					'fields'      => $fields,
					'settings'    => array(
						'fields'        => $fields,
						'notifications' => array_map( static fn( $n ) => array( $n['name'] ?? '', $n['to'] ?? '', ! empty( $n['isActive'] ) ), array_values( (array) ( $form['notifications'] ?? array() ) ) ),
					),
					'locations'   => array(),
				)
			);
		}
		$this->attach_locations( $forms );
		return array_values( $forms );
	}

	/**
	 * @param array<string,mixed> $form
	 * @return array<int,array<string,mixed>>
	 */
	private function fields_of( array $form ): array {
		$fields = array();
		foreach ( (array) ( $form['fields'] ?? array() ) as $f ) {
			$type = (string) $this->prop( $f, 'type' );
			$id   = (string) $this->prop( $f, 'id' );
			if ( '' === $id || in_array( $type, self::SKIP, true ) ) {
				continue;
			}
			$label    = trim( (string) $this->prop( $f, 'label' ) );
			$fields[] = array(
				'key'        => 'field_' . $id,
				'label'      => '' !== $label ? $label : 'Field ' . $id,
				'type'       => $type,
				'required'   => ! empty( $this->prop( $f, 'isRequired' ) ),
				// Inputs are input_ID, composite fields (name, address) input_ID_3 and so on.
				'input_name' => 'input_' . $id,
			);
		}
		return $fields;
	}

	/**
	 * Normalised notification mail settings (the first active notification). Null when the form does not exist.
	 *
	 * @return array<string,mixed>|null
	 */
	public function mail_config( string $external_id ): ?array {
		$form = $this->form( (int) preg_replace( '/[^0-9]/', '', $external_id ) );
		if ( ! $form ) {
			return null;
		}
		$by_label = array();
		foreach ( (array) ( $form['fields'] ?? array() ) as $f ) {
			$by_label[ strtolower( trim( (string) $this->prop( $f, 'label' ) ) ) ] = 'field_' . $this->prop( $f, 'id' );
		}
		$keys = array_column( $this->fields_of( $form ), 'key' );
		$tr   = static fn( $v ) => MailTags::convert( (string) $v, MailTags::GRAVITY, $keys );
		$cfg  = null;
		foreach ( (array) ( $form['notifications'] ?? array() ) as $n ) {
			if ( ! empty( $n['isActive'] ) && ( ! isset( $n['event'] ) || 'form_submission' === $n['event'] ) ) {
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
		$to = (string) ( $cfg['to'] ?? '' );
		if ( 'field' === (string) ( $cfg['toType'] ?? '' ) && ! empty( $cfg['toField'] ) ) {
			$to = '[field_' . $cfg['toField'] . ']';
		}
		$reply = trim( (string) ( $cfg['replyTo'] ?? '' ) );
		return array(
			'active'    => true,
			'recipient' => $tr( $to ),
			'sender'    => $tr( $cfg['from'] ?? '' ),
			'subject'   => $tr( $cfg['subject'] ?? '' ),
			'body'      => $tr( $cfg['message'] ?? '' ),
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
		$like_code  = '%' . Db::like( '[gravityform' ) . '%';
		$like_block = '%' . Db::like( 'wp:gravityforms/form' ) . '%';
		$rows       = Db::results( "SELECT ID, post_content FROM {wp:posts} WHERE ( post_content LIKE %s OR post_content LIKE %s ) AND post_status IN ('publish','private','draft','pending','future') AND post_type NOT IN ('revision','nav_menu_item') LIMIT 1000", array( $like_code, $like_block ) );
		foreach ( $rows as $row ) {
			$refs = array();
			if ( preg_match_all( '/\[gravityforms?\s+([^\]]*)\]/', (string) $row->post_content, $m ) ) {
				foreach ( $m[1] as $raw ) {
					$atts = shortcode_parse_atts( $raw );
					if ( is_array( $atts ) && isset( $atts['id'] ) ) {
						$refs[] = array( (string) $atts['id'], 'shortcode' );
					}
				}
			}
			if ( preg_match_all( '/<!--\s*wp:gravityforms\/form\s+(\{[^}]*\})/', (string) $row->post_content, $m ) ) {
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

	/** Capture on `gform_after_submission`: errors are swallowed and logged, the visitor's form must behave as without us. */
	public function register_capture_hooks( callable $recorder ): void {
		add_action(
			'gform_after_submission',
			function ( $entry, $form ) use ( $recorder ) {
				try {
					$recorder( $this->normalize( (array) $entry, (array) $form ) );
				} catch ( \Throwable $e ) {
					\InquiryWarden\Logging\Logger::error( 'Gravity Forms capture failed: ' . $e->getMessage(), array(), 'integration', 'gravityforms_capture' );
				}
			},
			5,
			2
		);
	}

	/**
	 * Convert a Gravity Forms entry into the normalized contract.
	 *
	 * @param array<string,mixed> $entry entry: field id (or "id.input") => value, plus id, source_url, ip, user_agent ...
	 * @param array<string,mixed> $form
	 * @return array<string,mixed>
	 */
	public function normalize( array $entry, array $form ): array {
		$out         = array();
		$attachments = array();
		$up          = wp_upload_dir();
		foreach ( $this->fields_of( $form ) as $f ) {
			$id    = substr( $f['key'], 6 );
			$parts = array();
			foreach ( $entry as $k => $v ) {
				if ( (string) $k === $id || 0 === strpos( (string) $k, $id . '.' ) ) {
					if ( is_scalar( $v ) && '' !== (string) $v ) {
						$parts[ (string) $k ] = (string) $v;
					}
				}
			}
			if ( 'fileupload' === $f['type'] ) {
				$names = array();
				$raw   = isset( $parts[ $id ] ) ? ( json_decode( $parts[ $id ], true ) ?: array( $parts[ $id ] ) ) : array();
				foreach ( (array) $raw as $url ) {
					$url           = (string) $url;
					$path          = 0 === strpos( $url, (string) $up['baseurl'] ) ? (string) $up['basedir'] . substr( $url, strlen( (string) $up['baseurl'] ) ) : '';
					$ok            = '' !== $path && is_readable( $path );
					$attachments[] = array(
						'name' => basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ),
						'path' => $ok ? $path : null,
						'mime' => $ok ? ( wp_check_filetype( $path )['type'] ?: null ) : null,
						'size' => $ok ? (int) filesize( $path ) : 0,
					);
					$names[]       = basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
				}
				$value = $names;
			} elseif ( count( $parts ) > 1 || ( $parts && ! isset( $parts[ $id ] ) ) ) {
				// Composite (name, address) and multi-choice fields: one value per input; a checkbox list stays a list.
				$value = 'checkbox' === $f['type'] ? array_values( $parts ) : implode( ' ', $parts );
			} else {
				$value = $parts[ $id ] ?? '';
			}
			$out[] = array(
				'key'   => $f['key'],
				'label' => $f['label'],
				'type'  => $f['type'],
				'value' => $value,
			);
		}
		$url = (string) ( $entry['source_url'] ?? '' );
		return array(
			'builder'                => $this->slug(),
			'external_form_id'       => (string) ( $form['id'] ?? $entry['form_id'] ?? '' ),
			'external_submission_id' => isset( $entry['id'] ) ? (string) $entry['id'] : null,
			'fields'                 => $out,
			'submitted_at'           => gmdate( 'Y-m-d H:i:s' ),
			'source_url'             => esc_url_raw( $url ) ?: null,
			'meta'                   => array(
				'ip'         => (string) ( $entry['ip'] ?? '' ),
				'user_agent' => (string) ( $entry['user_agent'] ?? '' ),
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
		foreach ( array( 'gform_after_save_form', 'gform_post_form_trashed', 'gform_post_form_restored', 'gform_after_delete_form', 'gform_post_form_activated', 'gform_post_form_deactivated' ) as $hook ) {
			add_action( $hook, $fire );
		}
		add_action(
			'post_updated',
			static function ( $post_id, $after, $before ) use ( $fire ) {
				foreach ( array( '[gravityform', 'wp:gravityforms/form' ) as $needle ) {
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
