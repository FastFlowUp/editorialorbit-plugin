<?php
/**
 * The Plan module (key `plan`): tasks, the post link, the tasks routes and reference IDs.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Capabilities\Lookups\CampaignLookup;
use EditorialOrbit\Core\Capabilities\Lookups\TaskLookup;
use EditorialOrbit\Core\Capabilities\Lookups\TeamMembership;
use EditorialOrbit\Core\Capabilities\MetaCaps;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Core\Statuses\StatusRepository;
use EditorialOrbit\Core\Statuses\TaskStatusMover;
use EditorialOrbit\Modules\Plan\Rest\RefsController;
use EditorialOrbit\Modules\Plan\Rest\TaskFiltersController;
use EditorialOrbit\Modules\Plan\Rest\TasksController;
use EditorialOrbit\Modules\Plan\Tasks\PostLinker;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskService;
use EditorialOrbit\Modules\Plan\Tasks\TaskStatusSync;

defined( 'ABSPATH' ) || exit;

/**
 * Module provider, loaded by the module loader when `plan` is on (M1-T23, M1-T24, M1-T69).
 * Needs the core Capabilities, Activity and Statuses providers. Binds the real TaskLookup
 * (replacing the stand-in) and TaskStatusMover (so a deleted status moves tasks with the task
 * hooks). Hook callbacks resolve services from the container when they run.
 */
final class PlanServiceProvider implements ServiceProvider {

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Plan features with their own providers, registered and booted with Plan.
	 * (Providers added to the plugin while modules load would never boot.)
	 *
	 * @var array<int, ServiceProvider>
	 */
	private array $children = array();

	/**
	 * Register the task services.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		if ( ! $container->has( StatusRegistry::class ) ) {
			// Normally bound by the core StatusesServiceProvider; never leave Plan without statuses.
			$container->singleton( StatusRepository::class, static fn(): StatusRepository => new StatusRepository() );
			$container->singleton( StatusRegistry::class, static fn( Container $c ): StatusRegistry => new StatusRegistry( $c->get( StatusRepository::class ) ) );
		}

		$container->singleton( TaskRepository::class, static fn(): TaskRepository => new TaskRepository() );
		$container->singleton( TaskLookup::class, static fn( Container $c ): TaskLookup => $c->get( TaskRepository::class ) );

		// MetaCaps is built on first use; rebuild it so it reads this TaskLookup even if a
		// capability check ran before the module loaded.
		if ( $container->has( MetaCaps::class ) ) {
			$container->singleton(
				MetaCaps::class,
				static fn( Container $c ): MetaCaps => new MetaCaps(
					$c->get( TaskLookup::class ),
					$c->get( CampaignLookup::class ),
					$c->get( TeamMembership::class )
				)
			);
		}

		$container->singleton(
			TaskStatusSync::class,
			static fn( Container $c ): TaskStatusSync => new TaskStatusSync(
				$c->get( TaskRepository::class ),
				$c->get( StatusRegistry::class ),
				$c->get( ActivityLogger::class )
			)
		);
		$container->singleton(
			PostLinker::class,
			static fn( Container $c ): PostLinker => new PostLinker(
				$c->get( TaskRepository::class ),
				$c->get( TaskStatusSync::class ),
				$c->get( StatusRegistry::class ),
				$c->get( ActivityLogger::class )
			)
		);
		$container->singleton(
			TaskService::class,
			static fn( Container $c ): TaskService => new TaskService(
				$c->get( TaskRepository::class ),
				$c->get( StatusRegistry::class ),
				$c->get( TaskStatusSync::class ),
				$c->get( PostLinker::class ),
				$c->get( ActivityLogger::class )
			)
		);
		$container->singleton( TaskStatusMover::class, static fn( Container $c ): TaskStatusMover => $c->get( TaskService::class ) );

		$container->singleton(
			TasksController::class,
			static fn( Container $c ): TasksController => new TasksController(
				$c->get( TaskRepository::class ),
				$c->get( TaskService::class ),
				$c->get( PostLinker::class ),
				$c->get( StatusRegistry::class )
			)
		);
		$container->singleton(
			TaskFiltersController::class,
			static fn( Container $c ): TaskFiltersController => new TaskFiltersController(
				$c->get( StatusRegistry::class ),
				$c->get( PostLinker::class )
			)
		);
		$container->singleton(
			RefsController::class,
			static fn( Container $c ): RefsController => new RefsController( $c->get( TaskRepository::class ) )
		);

		foreach ( $this->children() as $child ) {
			$child->register( $container );
		}
	}

	/**
	 * Hook the status sync, the unlink on trash and the routes.
	 */
	public function boot(): void {
		foreach ( $this->children() as $child ) {
			$child->boot();
		}

		add_action( 'transition_post_status', array( $this, 'transition_post_status' ), 10, 3 );
		add_action( 'wp_trash_post', array( $this, 'post_removed' ), 10, 1 );
		add_action( 'before_delete_post', array( $this, 'post_removed' ), 10, 1 );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		// Before core's post routes (priority 99) so the parameter is part of their schema.
		add_action( 'rest_api_init', array( Tasks\LinkablePosts::class, 'register' ), 5 );
	}

	/**
	 * The child providers, built once.
	 *
	 * @return array<int, ServiceProvider>
	 */
	private function children(): array {
		if ( array() === $this->children ) {
			$this->children = array(
				new Home\HomeServiceProvider(),
				new TaskExtrasServiceProvider(),
				new Comments\CommentsServiceProvider(),
				new TaskListServiceProvider(),
				new PostTransferServiceProvider(),
				new Refs\RefsServiceProvider(),
				new Admin\TaskPageScreen(),
				new Reports\DashboardServiceProvider(),
			);
		}

		return $this->children;
	}

	/**
	 * Nothing to install: the tables come with the schema.
	 */
	public function activate(): void {}

	/**
	 * Nothing to undo.
	 */
	public function deactivate(): void {}

	/**
	 * `transition_post_status`: follow the post's status on its task.
	 *
	 * @param mixed $new_status New post status.
	 * @param mixed $old_status Old post status.
	 * @param mixed $post       Post.
	 */
	public function transition_post_status( $new_status, $old_status, $post ): void {
		$this->container()->get( TaskStatusSync::class )->on_transition( $new_status, $old_status, $post );
	}

	/**
	 * `wp_trash_post` / `before_delete_post`: unlink the task (Plan rule 10).
	 *
	 * @param mixed $post_id Post ID.
	 */
	public function post_removed( $post_id ): void {
		$this->container()->get( PostLinker::class )->on_post_removed( $post_id );
	}

	/**
	 * Register the Plan routes.
	 */
	public function register_routes(): void {
		$container = $this->container();
		$container->get( TasksController::class )->register_routes();
		$container->get( TaskFiltersController::class )->register_routes();
		$container->get( RefsController::class )->register_routes();
	}

	/**
	 * The container.
	 */
	private function container(): Container {
		if ( null === $this->container ) {
			$this->container = \EditorialOrbit\Plugin::instance()->container();
		}

		return $this->container;
	}
}
