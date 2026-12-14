<?php
/**
 * Puts the module loader into the container and loads the modules.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Modules;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\ServiceProvider;

defined( 'ABSPATH' ) || exit;

/**
 * The last core provider: its boot() runs ModuleLoader::load(), so every other
 * core area is ready before any module registers (overview.md §3 boot sequence).
 */
final class ModulesServiceProvider implements ServiceProvider {

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Register the registry, resolver and loader.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton( ModuleRegistry::class, static fn(): ModuleRegistry => ModuleRegistry::with_built_ins() );

		$container->singleton(
			DependencyResolver::class,
			static fn( Container $c ): DependencyResolver => new DependencyResolver( self::registry( $c ) )
		);

		$container->singleton(
			ModuleLoader::class,
			static fn( Container $c ): ModuleLoader => new ModuleLoader( $c, self::registry( $c ), $c->get( DependencyResolver::class ) )
		);
	}

	/**
	 * Load the enabled modules.
	 */
	public function boot(): void {
		$this->loader()?->load();
	}

	/**
	 * Store the defaults in `eorb_modules` on first activation; never overwrite a saved choice.
	 */
	public function activate(): void {
		$loader = $this->loader();

		if ( null === $loader ) {
			return;
		}

		add_option( ModuleLoader::OPTION, $loader->defaults() );

		foreach ( $loader->providers() as $provider ) {
			$provider->activate();
		}
	}

	/**
	 * Let loaded modules undo their runtime state. Module data is kept (EO-CORE-002).
	 */
	public function deactivate(): void {
		$loader = $this->loader();

		if ( null === $loader ) {
			return;
		}

		foreach ( $loader->providers() as $provider ) {
			$provider->deactivate();
		}
	}

	/**
	 * The loader, once register() has run.
	 */
	private function loader(): ?ModuleLoader {
		if ( null === $this->container ) {
			return null;
		}

		return $this->container->get( ModuleLoader::class );
	}

	/**
	 * The registry from the container.
	 *
	 * @param Container $container The plugin container.
	 */
	private static function registry( Container $container ): ModuleRegistry {
		return $container->get( ModuleRegistry::class );
	}
}
