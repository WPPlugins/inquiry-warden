<?php
namespace InquiryWarden\Adapters;

defined( 'ABSPATH' ) || exit;

/**
 * Registers built-in adapters and wires their hooks once WordPress has loaded all plugins.
 */
final class Bootstrap implements \InquiryWarden\Core\Bootable {

	public static function init(): void {
		add_filter( 'inqw_register_adapters', array( self::class, 'register_builtin' ), 5 );
		add_action( 'init', array( self::class, 'wire_hooks' ), 20 );
		// Installing, activating or switching a builder changes what can be supported.
		foreach ( array( 'activated_plugin', 'deactivated_plugin', 'switch_theme' ) as $hook ) {
			add_action(
				$hook,
				static function () {
					\InquiryWarden\Discovery\Discovery::schedule();
				}
			);
		}
	}

	/**
	 * @param array<int,AdapterInterface> $adapters
	 * @return array<int,AdapterInterface>
	 */
	public static function register_builtin( array $adapters ): array {
		$adapters[] = new Cf7Adapter();
		$adapters[] = new WpFormsAdapter();
		$adapters[] = new FluentFormsAdapter();
		$adapters[] = new NinjaFormsAdapter();
		$adapters[] = new ForminatorAdapter();
		$adapters[] = new GravityFormsAdapter();
		$adapters[] = new FormidableAdapter();
		$adapters[] = new SureFormsAdapter();
		$adapters[] = new JetFormBuilderAdapter();
		$adapters[] = new MetFormAdapter();
		$adapters[] = new WsFormAdapter();
		$adapters[] = new ElementorFormsAdapter();
		return $adapters;
	}

	public static function wire_hooks(): void {
		foreach ( Registry::available() as $adapter ) {
			try {
				if ( in_array( 'capture', $adapter->capabilities(), true ) ) {
					$adapter->register_capture_hooks( array( \InquiryWarden\Capture\Pipeline::class, 'handle' ) );
				}
				$adapter->register_change_hooks(
					static function () {
						\InquiryWarden\Discovery\Discovery::schedule();
					}
				);
			} catch ( \Throwable $e ) {
				\InquiryWarden\Logging\Logger::error( 'Adapter hook wiring failed: ' . $e->getMessage(), array( 'adapter' => $adapter->slug() ), 'integration', 'adapter_bootstrap' );
			}
		}
	}
}
