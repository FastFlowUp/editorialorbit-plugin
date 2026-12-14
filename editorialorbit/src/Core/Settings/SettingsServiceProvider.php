<?php
/**
 * The Settings back end: module switching (M1-T12), the tab registry and `/settings/{tab}`
 * (M1-T16, M1-T19), the roles matrix (M1-T18) and the onboarding wizard's state (M1-T55).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Settings;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Core\Cli\ModulesCommand;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Modules\DependencyResolver;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Core\Modules\ModuleRegistry;
use EditorialOrbit\Core\Onboarding\OnboardingService;
use EditorialOrbit\Core\Onboarding\Rest\OnboardingController;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Settings\Rest\ModulesController;
use EditorialOrbit\Core\Settings\Rest\RolesController;
use EditorialOrbit\Core\Settings\Rest\SettingsController;
use EditorialOrbit\Core\Settings\Tabs\GeneralTab;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Core provider. Needs the module services from ModulesServiceProvider, resolved lazily,
 * so it can sit anywhere before that provider in Plugin::$core_providers.
 */
final class SettingsServiceProvider implements ServiceProvider {

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Register the switcher, the settings tabs, the roles matrix, the controllers and the command.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton(
			ModuleSwitcher::class,
			static fn( Container $c ): ModuleSwitcher => new ModuleSwitcher(
				$c,
				$c->get( ModuleRegistry::class ),
				$c->get( DependencyResolver::class ),
				$c->get( ModuleLoader::class ),
				$c->has( JobScheduler::class ) ? $c->get( JobScheduler::class ) : null
			)
		);

		$container->singleton(
			ModulesController::class,
			static fn( Container $c ): ModulesController => new ModulesController( $c->get( ModuleSwitcher::class ), $c->get( DependencyResolver::class ) )
		);

		$container->singleton(
			SettingsRegistry::class,
			static function ( Container $c ): SettingsRegistry {
				$registry = new SettingsRegistry(
					// ModuleLoader is registered by ModulesServiceProvider, after this provider: resolve lazily.
					static fn( string $module ): bool => $c->has( ModuleLoader::class ) && $c->get( ModuleLoader::class )->is_effective( $module )
				);
				$registry->add_schema( new GeneralTab() );

				return $registry;
			}
		);

		$container->singleton(
			SettingsRepository::class,
			static fn( Container $c ): SettingsRepository => new SettingsRepository(
				$c->get( SettingsRegistry::class ),
				$c->has( ActivityLogger::class ) ? $c->get( ActivityLogger::class ) : null
			)
		);

		$container->singleton(
			RolesMatrix::class,
			static fn( Container $c ): RolesMatrix => new RolesMatrix(
				$c->get( Capabilities::class ),
				$c->get( RoleInstaller::class ),
				$c->get( SettingsRegistry::class ),
				$c->has( ActivityLogger::class ) ? $c->get( ActivityLogger::class ) : null
			)
		);

		$container->singleton(
			SettingsController::class,
			static fn( Container $c ): SettingsController => new SettingsController( $c->get( SettingsRegistry::class ), $c->get( SettingsRepository::class ) )
		);

		$container->singleton(
			RolesController::class,
			static fn( Container $c ): RolesController => new RolesController( $c->get( RolesMatrix::class ) )
		);

		// The onboarding wizard (M1-T55, EO-CORE-012) saves through these Settings routes.
		$container->singleton(
			OnboardingService::class,
			static fn( Container $c ): OnboardingService => new OnboardingService(
				static fn( string $module ): bool => $c->has( ModuleLoader::class ) && $c->get( ModuleLoader::class )->is_effective( $module )
			)
		);
		$container->singleton(
			OnboardingController::class,
			static fn( Container $c ): OnboardingController => new OnboardingController( $c->get( OnboardingService::class ) )
		);

		$container->singleton(
			ModulesCommand::class,
			static fn( Container $c ): ModulesCommand => new ModulesCommand( $c->get( ModuleSwitcher::class ), $c->get( DependencyResolver::class ) )
		);
	}

	/**
	 * Register routes on `rest_api_init` and the WP-CLI command.
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );

		if ( null !== $this->container && is_admin() ) {
			add_action( 'admin_init', array( $this->container->get( OnboardingService::class ), 'maybe_redirect' ), 2 );
		}

		if ( null !== $this->container && defined( 'WP_CLI' ) && WP_CLI && class_exists( WP_CLI::class ) ) {
			WP_CLI::add_command( 'editorialorbit modules', $this->container->get( ModulesCommand::class ) );
		}
	}

	/**
	 * Nothing to install: `eorb_modules` is written by ModulesServiceProvider.
	 */
	public function activate(): void {
	}

	/**
	 * Nothing to undo.
	 */
	public function deactivate(): void {
	}

	/**
	 * Register the Settings routes.
	 */
	public function register_routes(): void {
		if ( null === $this->container ) {
			return;
		}

		$this->container->get( ModulesController::class )->register_routes();
		$this->container->get( SettingsController::class )->register_routes();
		$this->container->get( RolesController::class )->register_routes();
		$this->container->get( OnboardingController::class )->register_routes();
	}
}
