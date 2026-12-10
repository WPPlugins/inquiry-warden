<?php
namespace InquiryWarden\Rest;

defined( 'ABSPATH' ) || exit;

/**
 * Registers all REST controllers on rest_api_init.
 * Other features add controllers through the `inqw_rest_controllers` filter.
 */
final class Router implements \InquiryWarden\Core\Bootable {

	public static function init(): void {
		add_action( 'rest_api_init', array( self::class, 'register' ) );
	}

	public static function register(): void {
		$controllers = array(
			new StatusController(),
			new LogsController(),
			new SettingsController(),
			new CloudController(),
			new DiscoveryController(),
			new FormsController(),
			new BuildersController(),
			new SubmissionsController(),
			new ManageController(),
			new ImportController(),
			new RetentionController(),
			new RecoveryController(),
			new TestsController(),
			new MonitoringController(),
			new WorkerController(),
			new DashboardController(),
			new EmailController(),
			new AlertsController(),
			new DiagnosticsController(),
			new AnalyticsController(),
			new TrackingController(),
			new AccessController(),
			new PublicStatusController(),
			new IssuesController(),
			new ConflictsController(),
			new RecoveryActionsController(),
			new SdkController(),
		);
		/** @var BaseController[] $controllers */
		$controllers = apply_filters( 'inqw_rest_controllers', $controllers );
		foreach ( $controllers as $controller ) {
			if ( $controller instanceof BaseController ) {
				$controller->register_routes();
			}
		}
	}
}
