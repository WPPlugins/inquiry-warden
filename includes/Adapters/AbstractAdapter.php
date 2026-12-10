<?php
namespace InquiryWarden\Adapters;

defined( 'ABSPATH' ) || exit;

/**
 * Convenience base: plugin presence/version detection and descriptor helpers.
 */
abstract class AbstractAdapter implements AdapterInterface {

	/** Path relative to plugins dir, e.g. "contact-form-7/wp-contact-form-7.php". */
	abstract protected function plugin_file(): string;

	public function is_available(): bool {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return is_plugin_active( $this->plugin_file() );
	}

	public function version(): ?string {
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$path = WP_PLUGIN_DIR . '/' . $this->plugin_file();
		if ( ! is_readable( $path ) ) {
			return null;
		}
		$data = get_plugin_data( $path, false, false );
		return $data['Version'] ?: null;
	}

	public function get_form( string $external_id ): ?array {
		foreach ( $this->discover_forms() as $form ) {
			if ( (string) $form['external_id'] === $external_id ) {
				return $form;
			}
		}
		return null;
	}

	/**
	 * Fill defaults so the rest of the system can rely on the shape.
	 *
	 * @param array<string,mixed> $form
	 * @return array<string,mixed>
	 */
	protected function descriptor( array $form ): array {
		return array_merge(
			array(
				'external_id' => '',
				'name'        => '',
				'status'      => 'active',
				'fields'      => array(),
				'locations'   => array(),
				'settings'    => array(),
			),
			$form,
			array( 'external_id' => (string) ( $form['external_id'] ?? '' ) )
		);
	}
}
