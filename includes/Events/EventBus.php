<?php
namespace InquiryWarden\Events;

defined( 'ABSPATH' ) || exit;

/**
 * Internal event bus. Thin layer over WordPress actions so third parties can
 * listen with add_action( 'inqw_event_{name}' ) while internal listeners get
 * isolated error handling: one failing listener never blocks capture or others.
 */
final class EventBus {

	/** @var array<string, callable[]> */
	private static array $listeners = array();

	public static function listen( string $event, callable $listener ): void {
		self::$listeners[ $event ][] = $listener;
	}

	/**
	 * @param array<string,mixed> $payload
	 */
	public static function emit( string $event, array $payload = array() ): void {
		foreach ( self::$listeners[ $event ] ?? array() as $listener ) {
			try {
				$listener( $payload, $event );
			} catch ( \Throwable $e ) {
				\InquiryWarden\Logging\Logger::error(
					'Event listener failed: ' . $e->getMessage(),
					array( 'event' => $event ),
					'integration',
					'event_bus'
				);
			}
		}

		/**
		 * Public hook: inqw_event_{event}, e.g. inqw_event_submission.captured.
		 */
		try {
			do_action( 'inqw_event_' . $event, $payload, $event );
		} catch ( \Throwable $e ) {
			\InquiryWarden\Logging\Logger::error(
				'Public event hook failed: ' . $e->getMessage(),
				array( 'event' => $event ),
				'integration',
				'event_bus'
			);
		}
	}

	/** Test helper. */
	public static function reset(): void {
		self::$listeners = array();
	}
}
