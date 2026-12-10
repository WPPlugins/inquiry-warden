<?php
namespace InquiryWarden\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Catalogue of the form builders on the integration roadmap (master prompt Part 6).
 * Used only to recognise installed products. Being listed here does NOT mean
 * a builder is supported: support exists only when an adapter is registered.
 *
 * premium = the product is paid; integrating it requires authorised access.
 */
final class Catalogue {

	/**
	 * @return array<string,array{label:string,plugins:string[],themes:string[],premium:bool,source:string}>
	 */
	public static function builders(): array {
		return array(
			'cf7'          => array(
				'label' => 'Contact Form 7',
				'plugins' => array( 'contact-form-7/wp-contact-form-7.php' ),
				'themes' => array(),
				'premium' => false,
				'source' => 'https://wordpress.org/plugins/contact-form-7/',
			),
			'wpforms'      => array(
				'label' => 'WPForms',
				'plugins' => array( 'wpforms-lite/wpforms.php', 'wpforms/wpforms.php' ),
				'themes' => array(),
				'premium' => false,
				'source' => 'https://wordpress.org/plugins/wpforms-lite/',
			),
			'fluentforms'  => array(
				'label' => 'Fluent Forms',
				'plugins' => array( 'fluentform/fluentform.php', 'fluentformpro/fluentformpro.php' ),
				'themes' => array(),
				'premium' => false,
				'source' => 'https://wordpress.org/plugins/fluentform/',
			),
			'elementor'    => array(
				'label' => 'Elementor Forms',
				'plugins' => array( 'elementor-pro/elementor-pro.php' ),
				'themes' => array(),
				'premium' => true,
				'source' => 'https://elementor.com/pro/',
			),
			'gravityforms' => array(
				'label' => 'Gravity Forms',
				'plugins' => array( 'gravityforms/gravityforms.php' ),
				'themes' => array(),
				'premium' => true,
				'source' => 'https://www.gravityforms.com/',
			),
			'ninjaforms'   => array(
				'label' => 'Ninja Forms',
				'plugins' => array( 'ninja-forms/ninja-forms.php' ),
				'themes' => array(),
				'premium' => false,
				'source' => 'https://wordpress.org/plugins/ninja-forms/',
			),
			'forminator'   => array(
				'label' => 'Forminator',
				'plugins' => array( 'forminator/forminator.php' ),
				'themes' => array(),
				'premium' => false,
				'source' => 'https://wordpress.org/plugins/forminator/',
			),
			'formidable'   => array(
				'label' => 'Formidable Forms',
				'plugins' => array( 'formidable/formidable.php' ),
				'themes' => array(),
				'premium' => false,
				'source' => 'https://wordpress.org/plugins/formidable/',
			),
			'wsform'       => array(
				'label' => 'WS Form',
				'plugins' => array( 'ws-form/ws-form.php', 'ws-form-pro/ws-form.php' ),
				'themes' => array(),
				'premium' => false,
				'source' => 'https://wordpress.org/plugins/ws-form/',
			),
			'sureforms'    => array(
				'label' => 'SureForms',
				'plugins' => array( 'sureforms/sureforms.php' ),
				'themes' => array(),
				'premium' => false,
				'source' => 'https://wordpress.org/plugins/sureforms/',
			),
			'jetform'      => array(
				'label' => 'JetFormBuilder',
				'plugins' => array( 'jetformbuilder/jet-form-builder.php' ),
				'themes' => array(),
				'premium' => false,
				'source' => 'https://wordpress.org/plugins/jetformbuilder/',
			),
			'metform'      => array(
				'label' => 'MetForm',
				'plugins' => array( 'metform/metform.php' ),
				'themes' => array(),
				'premium' => false,
				'source' => 'https://wordpress.org/plugins/metform/',
			),
			'divi'         => array(
				'label' => 'Divi Forms',
				'plugins' => array( 'divi-builder/divi-builder.php' ),
				'themes' => array( 'Divi' ),
				'premium' => true,
				'source' => 'https://www.elegantthemes.com/gallery/divi/',
			),
			'bricks'       => array(
				'label' => 'Bricks Forms',
				'plugins' => array(),
				'themes' => array( 'bricks' ),
				'premium' => true,
				'source' => 'https://bricksbuilder.io/',
			),
		);
	}

	/** Every capability an adapter can provide. */
	public static function all_capabilities(): array {
		return array( 'discover', 'fields', 'locations', 'capture', 'attachments', 'errors', 'test_submit', 'notification_settings' );
	}
}
