<?php
/**
 * Wires label types: storage, taxonomies on `init`, object terms and the routes (M1-T20).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Labels;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Labels\Rest\LabelTypesController;
use EditorialOrbit\Core\ServiceProvider;

defined( 'ABSPATH' ) || exit;

/**
 * Core provider for EO-SET-006. Register it after DatabaseServiceProvider and
 * CapabilitiesServiceProvider, and before the modules (Plan reads label types for its
 * filters, EO-PLAN-007).
 */
final class LabelsServiceProvider implements ServiceProvider {

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Register the services.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton( LabelTypeRepository::class, static fn(): LabelTypeRepository => new LabelTypeRepository() );
		$container->singleton( ObjectTermsRepository::class, static fn(): ObjectTermsRepository => new ObjectTermsRepository() );
		$container->singleton(
			LabelTypeRegistry::class,
			static fn( Container $c ): LabelTypeRegistry => new LabelTypeRegistry( $c->get( LabelTypeRepository::class ) )
		);
		$container->singleton(
			LabelTypesController::class,
			static fn( Container $c ): LabelTypesController => new LabelTypesController( $c->get( LabelTypeRegistry::class ) )
		);
	}

	/**
	 * Register the taxonomies on `init` and the routes on `rest_api_init`.
	 */
	public function boot(): void {
		if ( null === $this->container ) {
			return;
		}

		$this->container->get( LabelTypeRegistry::class )->register();
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Nothing to install: the tables come with the schema.
	 */
	public function activate(): void {
	}

	/**
	 * Nothing to undo; label types and terms stay.
	 */
	public function deactivate(): void {
	}

	/**
	 * Register the label types routes.
	 */
	public function register_routes(): void {
		if ( null !== $this->container ) {
			$this->container->get( LabelTypesController::class )->register_routes();
		}
	}
}
