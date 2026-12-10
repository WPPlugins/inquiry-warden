<?php
namespace InquiryWarden\Adapters;

use InquiryWarden\Database\Db;
defined( 'ABSPATH' ) || exit;

/**
 * Contact Form 7 adapter. Uses CF7's own public classes (WPCF7_ContactForm,
 * WPCF7_FormTag) and the official `wpcf7_contact_form` post type.
 */
final class Cf7Adapter extends AbstractAdapter {

	public const POST_TYPE = 'wpcf7_contact_form';

	protected function plugin_file(): string {
		return 'contact-form-7/wp-contact-form-7.php';
	}

	public function slug(): string {
		return 'cf7';
	}

	public function label(): string {
		return 'Contact Form 7';
	}

	public function official_source(): string {
		return 'https://wordpress.org/plugins/contact-form-7/';
	}

	public function capabilities(): array {
		return array( 'discover', 'fields', 'locations', 'capture', 'attachments', 'notification_settings' );
	}

	/**
	 * What the form looks like in the page HTML (used by the basic form test).
	 * CF7 renders <form class="wpcf7-form"> containing a hidden input name="_wpcf7" with the form id.
	 *
	 * @return array{form_xpath:string}
	 */
	public function frontend_markers( string $external_id ): array {
		$id = preg_replace( '/[^0-9]/', '', $external_id );
		return array(
			'form_xpath' => "//form[contains(concat(' ', normalize-space(@class), ' '), ' wpcf7-form ')][.//input[@name='_wpcf7' and @value='{$id}']]",
			'form_css'   => "form.wpcf7-form:has(input[name='_wpcf7'][value='{$id}'])",
			'error_css'  => '.wpcf7-not-valid-tip',
			'wrap_css'   => '.wpcf7-form-control-wrap',
			'script_hint' => 'contact-form-7',
			'protections' => array_values( array_intersect( array_column( $this->protections( $external_id ), 'type' ), \InquiryWarden\Testing\Protection::PAGE_TYPES ) ),
		);
	}

	/**
	 * Spam protections configured for a form (no keys or secrets are read, only yes/no).
	 *
	 * @return array<int,array{type:string,source:string}>
	 */
	public function protections( string $external_id ): array {
		$out = array();
		if ( ! class_exists( '\WPCF7_ContactForm' ) ) {
			return $out;
		}
		foreach ( array(
			'recaptcha' => '\WPCF7_RECAPTCHA',
			'turnstile' => '\WPCF7_Turnstile',
			'akismet' => '\WPCF7_Akismet',
		) as $type => $class ) {
			if ( class_exists( $class ) && method_exists( $class, 'get_instance' ) ) {
				$svc = $class::get_instance();
				if ( method_exists( $svc, 'is_active' ) && $svc->is_active() ) {
					$out[] = array(
						'type' => $type,
						'source' => 'builder_integration',
					);
				}
			}
		}
		$cf = \WPCF7_ContactForm::get_instance( (int) preg_replace( '/[^0-9]/', '', $external_id ) );
		if ( $cf && $cf->scan_form_tags( array( 'basetype' => 'quiz' ) ) ) {
			$out[] = array(
				'type' => 'quiz',
				'source' => 'form_tag',
			);
		}
		return $out;
	}

	/**
	 * Normalised notification mail settings (first mail only). Null when the form does not exist.
	 *
	 * @return array<string,mixed>|null
	 */
	public function mail_config( string $external_id ): ?array {
		if ( ! class_exists( '\WPCF7_ContactForm' ) ) {
			return null;
		}
		$cf = \WPCF7_ContactForm::get_instance( (int) preg_replace( '/[^0-9]/', '', $external_id ) );
		if ( ! $cf ) {
			return null;
		}
		$mail   = (array) $cf->prop( 'mail' );
		$fields = array();
		foreach ( (array) $cf->scan_form_tags() as $tag ) {
			if ( ! empty( $tag->name ) ) {
				$fields[] = (string) $tag->name;
			}
		}
		return array(
			'active'    => ! empty( $mail['active'] ),
			'recipient' => (string) ( $mail['recipient'] ?? '' ),
			'sender'    => (string) ( $mail['sender'] ?? '' ),
			'subject'   => (string) ( $mail['subject'] ?? '' ),
			'body'      => (string) ( $mail['body'] ?? '' ),
			'headers'   => (string) ( $mail['additional_headers'] ?? '' ),
			'fields'    => $fields,
		);
	}

	public function discover_forms(): array {
		if ( ! class_exists( '\WPCF7_ContactForm' ) ) {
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
			$cf = \WPCF7_ContactForm::get_instance( $post );
			if ( ! $cf ) {
				continue;
			}
			$forms[ (string) $post->ID ] = $this->descriptor(
				array(
					'external_id' => (string) $post->ID,
					'name'        => (string) $cf->title(),
					'status'      => $this->map_status( $post->post_status ),
					'fields'      => $this->fields_of( $cf ),
					'settings'    => $this->settings_of( $cf ),
					'locations'   => array(),
					'_hash'       => method_exists( $cf, 'hash' ) ? (string) $cf->hash() : '',
				)
			);
		}

		$this->attach_locations( $forms );

		foreach ( $forms as $id => $form ) {
			unset( $forms[ $id ]['_hash'] );
		}
		return array_values( $forms );
	}

	private function map_status( string $post_status ): string {
		if ( 'trash' === $post_status ) {
			return 'trashed';
		}
		return 'publish' === $post_status ? 'active' : 'draft';
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	private function fields_of( \WPCF7_ContactForm $cf ): array {
		$fields = array();
		foreach ( (array) $cf->scan_form_tags() as $tag ) {
			if ( empty( $tag->name ) || in_array( $tag->basetype, array( 'submit' ), true ) ) {
				continue;
			}
			$fields[] = array(
				'key'      => (string) $tag->name,
				'label'    => (string) $tag->name, // CF7 has no separate label property.
				'type'     => (string) $tag->basetype,
				'required' => (bool) $tag->is_required(),
			);
		}
		return $fields;
	}

	/**
	 * Non-form properties, used only to compute a change hash (values are never stored).
	 *
	 * @return array<string,mixed>
	 */
	private function settings_of( \WPCF7_ContactForm $cf ): array {
		$props = (array) $cf->get_properties();
		unset( $props['form'] );
		return $props;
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
		$like = '%' . Db::like( '[contact-form-7' ) . '%';
		$rows = Db::results( "SELECT ID, post_content FROM {wp:posts} WHERE post_content LIKE %s AND post_status IN ('publish','private','draft','pending','future') AND post_type NOT IN ('revision','nav_menu_item','wpcf7_contact_form') LIMIT 1000", array( $like ) );

		foreach ( $rows as $row ) {
			if ( ! preg_match_all( '/\[contact-form-7\s+([^\]]*)\]/', (string) $row->post_content, $matches ) ) {
				continue;
			}
			foreach ( $matches[1] as $raw_atts ) {
				$atts = shortcode_parse_atts( $raw_atts );
				$ref  = is_array( $atts ) && isset( $atts['id'] ) ? (string) $atts['id'] : '';
				if ( '' === $ref ) {
					continue;
				}
				foreach ( $forms as $id => $form ) {
					if ( $ref === (string) $id || ( '' !== $form['_hash'] && $ref === $form['_hash'] ) ) {
						$key = (int) $row->ID;
						$forms[ $id ]['locations'][ $key ] = array(
							'post_id' => $key,
							'url'     => (string) get_permalink( $key ),
							'source'  => 'shortcode',
						);
					}
				}
			}
		}
		foreach ( $forms as $id => $form ) {
			$forms[ $id ]['locations'] = array_values( $form['locations'] );
		}
	}

	/**
	 * Capture happens on `wpcf7_before_send_mail` (fired after CF7's own validation and spam
	 * checks, before the mail is sent) so a mail failure cannot lose the submission.
	 * Submissions rejected by validation/spam are never captured (CF7 does not fire the hook).
	 * Any error is swallowed and logged: the visitor's form must behave exactly as without us.
	 */
	public function register_capture_hooks( callable $recorder ): void {
		add_action(
			'wpcf7_before_send_mail',
			function ( $contact_form, &$abort = false, $submission = null ) use ( $recorder ) {
				try {
					$submission = $submission ?: \WPCF7_Submission::get_instance();
					if ( ! $contact_form || ! $submission ) {
						return;
					}
					$recorder( $this->normalize( $contact_form, $submission ) );
				} catch ( \Throwable $e ) {
					\InquiryWarden\Logging\Logger::error( 'CF7 capture failed: ' . $e->getMessage(), array(), 'integration', 'cf7_capture' );
				}
			},
			5,
			3
		);
	}

	/**
	 * Convert a CF7 submission into the normalized contract.
	 *
	 * @param \WPCF7_ContactForm $cf
	 * @param \WPCF7_Submission  $submission
	 * @return array<string,mixed>
	 */
	public function normalize( $cf, $submission ): array {
		$posted = (array) $submission->get_posted_data();
		$files  = (array) $submission->uploaded_files();

		$fields      = array();
		$attachments = array();
		foreach ( (array) $cf->scan_form_tags() as $tag ) {
			if ( empty( $tag->name ) || 'submit' === $tag->basetype ) {
				continue;
			}
			$value = $posted[ $tag->name ] ?? '';
			if ( 'file' === $tag->basetype ) {
				$paths = (array) ( $files[ $tag->name ] ?? array() );
				foreach ( $paths as $path ) {
					$attachments[] = array(
						'name' => basename( (string) $path ),
						'path' => (string) $path,
						'mime' => is_readable( (string) $path ) ? ( wp_check_filetype( (string) $path )['type'] ?: null ) : null,
						'size' => is_readable( (string) $path ) ? (int) filesize( (string) $path ) : 0,
					);
				}
				$value = array_map( 'basename', array_map( 'strval', $paths ) );
			}
			if ( is_array( $value ) ) {
				$value = array_values( array_map( 'strval', $value ) );
			} else {
				$value = (string) $value;
			}
			$fields[] = array(
				'key'   => (string) $tag->name,
				'label' => (string) $tag->name,
				'type'  => (string) $tag->basetype,
				'value' => $value,
			);
		}

		// CF7 submits through its REST endpoint, so the "url" meta is the endpoint. The page that
		// actually contained the form is identified by container_post_id.
		$container = (int) $submission->get_meta( 'container_post_id' );
		$page_url  = $container > 0 ? (string) get_permalink( $container ) : '';
		$source    = '' !== $page_url ? $page_url : (string) $submission->get_meta( 'url' );

		$ts = (int) $submission->get_meta( 'timestamp' );
		return array(
			'builder'                => $this->slug(),
			'external_form_id'       => (string) $cf->id(),
			'external_submission_id' => null,
			'fields'                 => $fields,
			'submitted_at'           => gmdate( 'Y-m-d H:i:s', $ts > 0 ? $ts : time() ),
			'source_url'             => esc_url_raw( $source ) ?: null,
			'meta'                   => array(
				'ip'         => (string) $submission->get_meta( 'remote_ip' ),
				'user_agent' => (string) $submission->get_meta( 'user_agent' ),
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

		add_action(
			'save_post_' . self::POST_TYPE,
			$fire
		);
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
		// Location changes: a post that contains (or used to contain) a CF7 embed was updated.
		add_action(
			'post_updated',
			static function ( $post_id, $after, $before ) use ( $fire ) {
				$needle = 'contact-form-7';
				if ( false !== strpos( (string) $after->post_content, $needle ) || false !== strpos( (string) $before->post_content, $needle ) ) {
					$fire();
				}
			},
			10,
			3
		);
	}
}
