<?php
namespace InquiryWarden\Adapters;

use InquiryWarden\Database\Db;
defined( 'ABSPATH' ) || exit;

/**
 * SureForms adapter. Forms are the `sureforms_form` posts: the fields are the form's own blocks (srfm/input, srfm/email ...),
 * the email settings are the `_srfm_email_notification` post meta, and submissions are captured on its official
 * `srfm_after_submission_process` action, which fires once the entry is stored. SureForms draws the form on the server,
 * so the basic check sees the fields (named srfm-TYPE-BLOCKID-lbl-...).
 */
final class SureFormsAdapter extends AbstractAdapter {

	public const POST_TYPE = 'sureforms_form';

	/** Blocks that are no answer the visitor gives. */
	private const SKIP = array( 'form', 'sform', 'inlinebutton', 'submit', 'payment', 'payment-history', 'hidden' );

	protected function plugin_file(): string {
		return 'sureforms/sureforms.php';
	}

	public function is_available(): bool {
		return parent::is_available() && post_type_exists( self::POST_TYPE );
	}

	public function slug(): string {
		return 'sureforms';
	}

	public function label(): string {
		return 'SureForms';
	}

	public function official_source(): string {
		return 'https://wordpress.org/plugins/sureforms/';
	}

	public function capabilities(): array {
		return array( 'discover', 'fields', 'locations', 'capture', 'notification_settings' );
	}

	/** @return array<string,mixed> */
	public function frontend_markers( string $external_id ): array {
		$id = preg_replace( '/[^0-9]/', '', $external_id );
		return array(
			'form_xpath'  => "//form[@id='srfm-form-{$id}']",
			'form_css'    => "#srfm-form-{$id}",
			'error_css'   => '.srfm-error-message',
			'wrap_css'    => '.srfm-block',
			'script_hint' => 'sureforms',
			'protections' => array_values( array_intersect( array_column( $this->protections( $external_id ), 'type' ), \InquiryWarden\Testing\Protection::PAGE_TYPES ) ),
		);
	}

	/**
	 * The spam widget chosen for the form (only which one, never keys).
	 *
	 * @return array<int,array{type:string,source:string}>
	 */
	public function protections( string $external_id ): array {
		$id = (int) preg_replace( '/[^0-9]/', '', $external_id );
		if ( $id <= 0 ) {
			return array();
		}
		$map  = array(
			'g-recaptcha'  => 'recaptcha',
			'hcaptcha'     => 'hcaptcha',
			'cf-turnstile' => 'turnstile',
		);
		$type = (string) get_post_meta( $id, '_srfm_captcha_security_type', true );
		return isset( $map[ $type ] ) ? array( array( 'type' => $map[ $type ], 'source' => 'form_setting' ) ) : array();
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
						'emails'  => count( (array) get_post_meta( $post->ID, '_srfm_email_notification', true ) ),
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
			if ( 0 === strpos( $name, 'srfm/' ) ) {
				$type = substr( $name, 5 );
				$a    = (array) ( $b['attrs'] ?? array() );
				$bid  = (string) ( $a['block_id'] ?? '' );
				if ( ! in_array( $type, self::SKIP, true ) && '' !== $bid ) {
					$slug     = (string) ( $a['slug'] ?? '' );
					$label    = trim( (string) ( $a['label'] ?? '' ) );
					$out[]    = array(
						'key'        => '' !== $slug ? $slug : $bid,
						'label'      => '' !== $label ? $label : ( '' !== $slug ? $slug : $bid ),
						'type'       => $type,
						'required'   => ! empty( $a['required'] ),
						'input_name' => 'srfm-' . $type . '-' . $bid . '-lbl-',
						'block_id'   => $bid,
					);
				}
			}
			if ( ! empty( $b['innerBlocks'] ) ) {
				$this->walk( (array) $b['innerBlocks'], $out );
			}
		}
	}

	/** SureForms tags: {admin_email}, {site_title}, {all_data}, {form:slug} (the answer of the field with that slug). */
	private function convert_tags( string $text, array $keys ): string {
		return (string) preg_replace_callback(
			'/\{([^{}]+)\}/',
			static function ( array $m ) use ( $keys ): string {
				$tag = trim( $m[1] );
				if ( 'admin_email' === $tag ) {
					return '[_site_admin_email]';
				}
				if ( 'site_title' === $tag ) {
					return '[_site_title]';
				}
				if ( 'all_data' === $tag ) {
					return implode( '', array_map( static fn( $k ) => '[' . $k . ']', $keys ) );
				}
				if ( 0 === strpos( $tag, 'form:' ) ) {
					return '[' . substr( $tag, 5 ) . ']';
				}
				return $m[0];
			},
			$text
		);
	}

	/**
	 * Normalised notification mail settings (the first enabled email notification). Null when the form does not exist.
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
		foreach ( (array) get_post_meta( $id, '_srfm_email_notification', true ) as $n ) {
			if ( is_array( $n ) && ! empty( $n['status'] ) ) {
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
		$reply = trim( (string) ( $cfg['email_reply_to'] ?? '' ) );
		$name  = trim( (string) ( $cfg['from_name'] ?? '' ) );
		$from  = trim( (string) ( $cfg['from_email'] ?? '' ) );
		return array(
			'active'    => true,
			'recipient' => $this->convert_tags( (string) ( $cfg['email_to'] ?? '' ), $keys ),
			'sender'    => '' !== $from ? ( '' !== $name ? $this->convert_tags( $name, $keys ) . ' <' . $this->convert_tags( $from, $keys ) . '>' : $this->convert_tags( $from, $keys ) ) : 'wordpress@' . preg_replace( '/^www./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) ),
			'subject'   => $this->convert_tags( (string) ( $cfg['subject'] ?? '' ), $keys ),
			'body'      => $this->convert_tags( (string) ( $cfg['email_body'] ?? '' ), $keys ),
			'headers'   => '' !== $reply ? 'Reply-To: ' . $this->convert_tags( $reply, $keys ) : '',
			'fields'    => $keys,
		);
	}

	/**
	 * Find posts that embed each form (the srfm/form block or the [sureforms id=] shortcode).
	 *
	 * @param array<string,array<string,mixed>> $forms keyed by external id (modified in place).
	 */
	private function attach_locations( array &$forms ): void {
		if ( ! $forms ) {
			return;
		}
		$like_code  = '%' . Db::like( '[sureforms' ) . '%';
		$like_block = '%' . Db::like( 'wp:srfm/form' ) . '%';
		$rows       = Db::results( "SELECT ID, post_content FROM {wp:posts} WHERE ( post_content LIKE %s OR post_content LIKE %s ) AND post_status IN ('publish','private','draft','pending','future') AND post_type NOT IN ('revision','nav_menu_item','sureforms_form') LIMIT 1000", array( $like_code, $like_block ) );

		foreach ( $rows as $row ) {
			$refs = array();
			if ( preg_match_all( '/\[sureforms\s+([^\]]*)\]/', (string) $row->post_content, $m ) ) {
				foreach ( $m[1] as $raw ) {
					$atts = shortcode_parse_atts( $raw );
					if ( is_array( $atts ) && isset( $atts['id'] ) ) {
						$refs[] = array( (string) $atts['id'], 'shortcode' );
					}
				}
			}
			if ( preg_match_all( '/<!--\s*wp:srfm\/form\s+(\{[^}]*\})/', (string) $row->post_content, $m ) ) {
				foreach ( $m[1] as $json ) {
					$attrs = json_decode( $json, true );
					if ( is_array( $attrs ) && isset( $attrs['id'] ) ) {
						$refs[] = array( (string) $attrs['id'], 'block' );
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
	 * Capture happens on `srfm_after_submission_process` (after SureForms stored the entry). Any error is swallowed and
	 * logged: the visitor's form must behave exactly as without us.
	 */
	public function register_capture_hooks( callable $recorder ): void {
		add_action(
			'srfm_after_submission_process',
			function ( $form_data ) use ( $recorder ) {
				try {
					$recorder( $this->normalize( (array) $form_data ) );
				} catch ( \Throwable $e ) {
					\InquiryWarden\Logging\Logger::error( 'SureForms capture failed: ' . $e->getMessage(), array(), 'integration', 'sureforms_capture' );
				}
			},
			5,
			1
		);
	}

	/**
	 * Convert a SureForms submission into the normalized contract.
	 *
	 * @param array<string,mixed> $data the submission: every field under its srfm-TYPE-BLOCKID-lbl-LABEL-SLUG key, plus form_id and submission_id
	 * @return array<string,mixed>
	 */
	public function normalize( array $data ): array {
		$form_id = (int) ( $data['form_id'] ?? 0 );
		$post    = $form_id > 0 ? get_post( $form_id ) : null;
		$defs    = array();
		foreach ( $post ? $this->fields_of( (string) $post->post_content ) : array() as $f ) {
			$defs[ $f['block_id'] ] = $f;
		}
		$out = array();
		foreach ( $data as $key => $value ) {
			if ( ! is_string( $key ) || false === strpos( $key, '-lbl-' ) ) {
				continue;
			}
			list( $head, $tail ) = explode( '-lbl-', $key, 2 );
			$parts   = explode( '-', $head );
			$bid     = (string) end( $parts );
			$type    = $parts[1] ?? 'input';
			$def     = $defs[ $bid ] ?? null;
			$slug    = implode( '-', array_slice( explode( '-', $tail ), 1 ) );
			$label   = $def ? (string) $def['label'] : $this->decode_label( $tail );
			$out[]   = array(
				'key'   => $def ? (string) $def['key'] : ( '' !== $slug ? $slug : $bid ),
				'label' => '' !== trim( $label ) ? $label : $bid,
				'type'  => $def ? (string) $def['type'] : (string) $type,
				'value' => is_array( $value ) ? array_values( array_map( static fn( $v ) => is_scalar( $v ) ? (string) $v : '', $value ) ) : (string) $value,
			);
		}
		$referer = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';
		return array(
			'builder'                => $this->slug(),
			'external_form_id'       => (string) $form_id,
			'external_submission_id' => isset( $data['submission_id'] ) ? (string) $data['submission_id'] : null,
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

	/** The label part of a field key is base64 (URL safe, no padding) followed by -slug. */
	private function decode_label( string $tail ): string {
		$enc = explode( '-', $tail )[0];
		$dec = base64_decode( strtr( $enc, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		return false !== $dec ? $dec : $enc;
	}

	public function register_change_hooks( callable $on_change ): void {
		$slug = $this->slug();
		$fire = static function () use ( $on_change, $slug ) {
			$on_change( $slug );
		};
		add_action(
			'save_post_' . self::POST_TYPE,
			$fire
		);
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
				foreach ( array( '[sureforms', 'wp:srfm/form' ) as $needle ) {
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
