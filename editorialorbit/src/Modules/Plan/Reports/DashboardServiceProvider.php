<?php
/**
 * The EditorialOrbit dashboard widget and `GET /dashboard/summary` (SCR-ANA-02, EO-ANA-009).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Reports;

use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Core\Admin\DashboardWidget;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Modules\Plan\Rest\DashboardController;

defined( 'ABSPATH' ) || exit;

/**
 * Part of Plan: the widget shows the team figures (tasks due this week, on-time rate) on its
 * own, and the Reports module adds last week's page views, clicks and top posts through the
 * `eorb_dashboard_summary` filter when Google is set up.
 */
final class DashboardServiceProvider implements ServiceProvider {

	/**
	 * The container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Register the services.
	 *
	 * @param Container $container Container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;
		if ( ! $container->has( OpsReportsRepository::class ) ) {
			$container->singleton( OpsReportsRepository::class, static fn(): OpsReportsRepository => new OpsReportsRepository() );
		}
		$container->singleton( DashboardController::class, static fn( Container $c ): DashboardController => new DashboardController( $c->get( OpsReportsRepository::class ) ) );
	}

	/**
	 * Hooks.
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		if ( is_admin() && null !== $this->container && $this->container->has( AssetLoader::class ) ) {
			( new DashboardWidget( $this->container->get( AssetLoader::class ) ) )->register();
		}
	}

	/**
	 * `rest_api_init`.
	 */
	public function register_routes(): void {
		if ( null !== $this->container ) {
			$this->container->get( DashboardController::class )->register_routes();
		}
	}

	/**
	 * Nothing to install.
	 */
	public function activate(): void {}

	/**
	 * Nothing to undo.
	 */
	public function deactivate(): void {}
}
