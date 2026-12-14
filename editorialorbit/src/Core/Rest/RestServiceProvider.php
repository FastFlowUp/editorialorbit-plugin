<?php
/**
 * Registers the core REST controllers: users and the signed-in user's preferences.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Rest;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Exports\ExportService;
use EditorialOrbit\Core\Exports\Jobs\ExportCsvJob;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\ServiceProvider;

defined( 'ABSPATH' ) || exit;

/**
 * Core provider for M1-T10. Module controllers are registered by their own providers.
 */
final class RestServiceProvider implements ServiceProvider {

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Register preference storage and the controllers.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton( UserPreferences::class, static fn(): UserPreferences => new UserPreferences() );
		$container->singleton( UsersController::class, static fn(): UsersController => new UsersController() );
		$container->singleton(
			MeController::class,
			static fn( Container $c ): MeController => new MeController( $c->get( UserPreferences::class ) )
		);
		$container->singleton(
			ExportsController::class,
			static fn( Container $c ): ExportsController => new ExportsController(
				$c->get( ExportService::class ),
				$c->get( ExportCsvJob::class ),
				$c->get( JobScheduler::class )
			)
		);
	}

	/**
	 * Register routes on `rest_api_init`.
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		// `eorb_required` route args are checked after the permission callback (401/403 before 400).
		add_filter( 'rest_dispatch_request', array( RequiredArgs::class, 'check' ), 5, 4 );
	}

	/**
	 * Nothing to install.
	 */
	public function activate(): void {
	}

	/**
	 * Nothing to undo.
	 */
	public function deactivate(): void {
	}

	/**
	 * Register every core controller's routes.
	 */
	public function register_routes(): void {
		if ( null === $this->container ) {
			return;
		}

		foreach ( array( UsersController::class, MeController::class, ExportsController::class ) as $class ) {
			$controller = $this->container->get( $class );
			if ( $controller instanceof RestController ) {
				$controller->register_routes();
			}
		}
	}
}
