<?php
namespace InquiryWarden\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin kernel. Boots every foundation system once.
 */
final class Plugin {

	/**
	 * Booted in this order.
	 *
	 * @var array<int,class-string<Bootable>>
	 */
	private const SERVICES = array(
		\InquiryWarden\Privacy\Privacy::class,
		\InquiryWarden\Queue\Queue::class,
		\InquiryWarden\Rest\Router::class,
		\InquiryWarden\Adapters\Bootstrap::class,
		\InquiryWarden\Discovery\Discovery::class,
		\InquiryWarden\Capture\Recorder::class,
		\InquiryWarden\Submissions\Export::class,
		\InquiryWarden\Submissions\Download::class,
		\InquiryWarden\Submissions\Duplicates::class,
		\InquiryWarden\Submissions\Retention::class,
		\InquiryWarden\Monitoring\Scheduler::class,
		\InquiryWarden\Testing\Evidence::class,
		\InquiryWarden\Monitoring\PostUpdate::class,
		\InquiryWarden\Testing\History::class,
		\InquiryWarden\Testing\Retest::class,
		\InquiryWarden\Email\Handoff::class,
		\InquiryWarden\Email\Receipt::class,
		\InquiryWarden\Email\FailureDetector::class,
		\InquiryWarden\Email\Report::class,
		\InquiryWarden\Alerts\Alerts::class,
		\InquiryWarden\Alerts\Escalation::class,
		\InquiryWarden\Alerts\Quiet::class,
		\InquiryWarden\Logging\Viewer::class,
		\InquiryWarden\Diagnostics\Report::class,
		\InquiryWarden\Tracking\Beacon::class,
		\InquiryWarden\Status\Page::class,
		\InquiryWarden\Detection\Issues::class,
		\InquiryWarden\Conflicts\Journal::class,
		\InquiryWarden\Admin\Menu::class,
	);

	private static ?Plugin $instance = null;

	private bool $booted = false;

	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {}

	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		// Upgrade DB if the stored schema version is older than the code.
		\InquiryWarden\Database\Migrator::maybe_upgrade();
		require_once INQW_DIR . 'includes/sdk-functions.php';

		foreach ( self::SERVICES as $service ) {
			$service::init();
		}

		/**
		 * Fires once the plugin core is ready. Foundation systems and
		 * adapters hook here.
		 */
		do_action( 'inqw_loaded' );
	}
}
