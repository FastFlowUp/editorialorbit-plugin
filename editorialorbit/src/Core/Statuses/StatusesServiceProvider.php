<?php
/**
 * Wires editorial statuses: the registry, the post statuses, the routes.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Statuses;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Previews\PreviewsServiceProvider;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Statuses\Rest\StatusesController;

defined( 'ABSPATH' ) || exit;

/**
 * Core provider for M1-T17 (EO-SET-002, R51a, R70). Register it after ActivityServiceProvider.
 * Statuses are core: they work whichever modules are on. Its child, PreviewsServiceProvider,
 * keeps `eorb-preview` copies hidden and cleans them up (M1-T93).
 */
final class StatusesServiceProvider implements ServiceProvider {

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Child providers, registered and booted with this one.
	 *
	 * @var array<int, ServiceProvider>
	 */
	private array $children = array();

	/**
	 * The child providers, built once: preview copies (M1-T93).
	 *
	 * @return array<int, ServiceProvider>
	 */
	private function children(): array {
		if ( array() === $this->children ) {
			$this->children = array( new PreviewsServiceProvider() );
		}

		return $this->children;
	}

	/**
	 * Register the registry, the service, the default mover and the controller.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton( StatusRepository::class, static fn(): StatusRepository => new StatusRepository() );
		$container->singleton(
			StatusRegistry::class,
			static fn( Container $c ): StatusRegistry => new StatusRegistry( $c->get( StatusRepository::class ) )
		);

		if ( ! $container->has( TaskStatusMover::class ) ) {
			$container->singleton(
				TaskStatusMover::class,
				static fn( Container $c ): TaskStatusMover => new RepositoryStatusMover(
					$c->get( StatusRepository::class ),
					$c->get( ActivityLogger::class )
				)
			);
		}

		$container->singleton(
			StatusService::class,
			static fn( Container $c ): StatusService => new StatusService(
				$c->get( StatusRegistry::class ),
				$c->get( StatusRepository::class ),
				static fn(): TaskStatusMover => $c->get( TaskStatusMover::class ),
				$c->get( ActivityLogger::class )
			)
		);
		$container->singleton(
			StatusesController::class,
			static fn( Container $c ): StatusesController => new StatusesController( $c->get( StatusService::class ) )
		);

		foreach ( $this->children() as $child ) {
			$child->register( $container );
		}
	}

	/**
	 * Hook the post statuses (`init`), post list labels and the routes.
	 */
	public function boot(): void {
		if ( did_action( 'init' ) ) {
			$this->register_post_statuses();
		} else {
			add_action( 'init', array( $this, 'register_post_statuses' ), 0 );
		}

		add_filter( 'display_post_states', array( $this, 'post_states' ), 10, 2 );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );

		foreach ( $this->children() as $child ) {
			$child->boot();
		}
	}

	/**
	 * Store the built-ins on first activation so the option exists.
	 */
	public function activate(): void {
		$repository = $this->container()->get( StatusRepository::class );
		if ( null === $repository->load() ) {
			$repository->store( StatusRegistry::defaults() );
		}

		foreach ( $this->children() as $child ) {
			$child->activate();
		}
	}

	/**
	 * Nothing of its own to undo.
	 */
	public function deactivate(): void {
		foreach ( $this->children() as $child ) {
			$child->deactivate();
		}
	}

	/**
	 * `init`: register the post statuses.
	 */
	public function register_post_statuses(): void {
		$this->container()->get( StatusRegistry::class )->register_post_statuses();
	}

	/**
	 * `display_post_states`.
	 *
	 * @param mixed $states Post states.
	 * @param mixed $post   Post.
	 * @return mixed
	 */
	public function post_states( $states, $post ) {
		return $this->container()->get( StatusRegistry::class )->post_states( $states, $post );
	}

	/**
	 * Register the statuses routes.
	 */
	public function register_routes(): void {
		$this->container()->get( StatusesController::class )->register_routes();
	}

	/**
	 * The container, once registered.
	 */
	private function container(): Container {
		if ( null === $this->container ) {
			$this->container = \EditorialOrbit\Plugin::instance()->container();
		}

		return $this->container;
	}
}
