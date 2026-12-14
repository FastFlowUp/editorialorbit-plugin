<?php
/**
 * Home's back end (M1-T76, M1-T30) and gated posts always having a task (M1-T36).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Home;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Onboarding\OnboardingService;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Modules\Plan\Rest\HomeController;
use EditorialOrbit\Modules\Plan\Rest\TasksController;
use EditorialOrbit\Modules\Plan\Tasks\GatedPostTasks;
use EditorialOrbit\Modules\Plan\Tasks\PostLinker;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Registered by PlanServiceProvider (after its own services, which this one uses). Hook
 * callbacks resolve services from the container when they run.
 */
final class HomeServiceProvider implements ServiceProvider {

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Register the Home services and the gated-post hooks.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton( HomeQuery::class, static fn(): HomeQuery => new HomeQuery() );
		$container->singleton(
			RecentlyViewed::class,
			static fn( Container $c ): RecentlyViewed => new RecentlyViewed( $c->get( TaskRepository::class ), $c->get( HomeQuery::class ) )
		);
		$container->singleton(
			HomeController::class,
			static fn( Container $c ): HomeController => new HomeController(
				$c->get( HomeQuery::class ),
				$c->get( RecentlyViewed::class ),
				$c->get( TaskRepository::class ),
				$c->get( TasksController::class ),
				$c->get( StatusRegistry::class ),
				$c->has( TeamRepository::class ) ? $c->get( TeamRepository::class ) : null,
				$c->has( OnboardingService::class ) ? $c->get( OnboardingService::class ) : null
			)
		);
		$container->singleton(
			GatedPostTasks::class,
			static fn( Container $c ): GatedPostTasks => new GatedPostTasks( $c->get( PostLinker::class ), $c->get( TaskRepository::class ), $c->get( ActivityLogger::class ) )
		);
	}

	/**
	 * Hook the routes, the `my_tasks`/`team` filters of `GET /tasks` and the gated-post hooks.
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'eorb_task_query_args', array( $this, 'task_query_args' ), 5, 1 );
		add_action( 'wp_after_insert_post', array( $this, 'after_insert_post' ), 10, 2 );
		add_filter( 'wp_insert_post_data', array( $this, 'insert_post_data' ), 10, 1 );
		add_action( 'load-post-new.php', array( $this, 'post_new' ), 1, 0 );
	}

	/**
	 * Nothing to install.
	 */
	public function activate(): void {}

	/**
	 * Nothing to undo.
	 */
	public function deactivate(): void {}

	/**
	 * Register `GET /home` and `POST /me/recent`.
	 */
	public function register_routes(): void {
		$this->container()->get( HomeController::class )->register_routes();
	}

	/**
	 * `eorb_task_query_args`: `my_tasks=1` (EO-PLAN-010) and `team=1` (EO-PLAN-038) become
	 * the task IDs of those Home tabs (`ids`), so `GET /tasks` and `GET /home` list the same rows.
	 *
	 * @param mixed $args `GET /tasks` arguments.
	 * @return mixed
	 */
	public function task_query_args( $args ) {
		if ( ! is_array( $args ) ) {
			return $args;
		}

		$tabs = array();
		if ( self::flag( $args['my_tasks'] ?? false ) ) {
			$tabs[] = 'my_work';
		}
		if ( self::flag( $args['team'] ?? false ) ) {
			$tabs[] = 'team';
		}
		if ( array() === $tabs ) {
			return $args;
		}

		$home = $this->container()->get( HomeController::class );
		$ids  = $home->tab_ids( array_shift( $tabs ), get_current_user_id() );
		foreach ( $tabs as $tab ) {
			$ids = array_values( array_intersect( $ids, $home->tab_ids( $tab, get_current_user_id() ) ) );
		}
		if ( isset( $args['ids'] ) && is_array( $args['ids'] ) ) {
			$ids = array_values( array_intersect( $ids, array_map( 'intval', $args['ids'] ) ) );
		}

		$args['ids'] = $ids;

		return $args;
	}

	/**
	 * `wp_after_insert_post`.
	 *
	 * @param mixed $post_id Post ID.
	 * @param mixed $post    Post.
	 */
	public function after_insert_post( $post_id, $post ): void {
		$this->container()->get( GatedPostTasks::class )->after_insert_post( $post_id, $post );
	}

	/**
	 * `wp_insert_post_data`.
	 *
	 * @param mixed $data Post data.
	 * @return mixed
	 */
	public function insert_post_data( $data ) {
		return $this->container()->get( GatedPostTasks::class )->convert_pending( $data );
	}

	/**
	 * `load-post-new.php`.
	 */
	public function post_new(): void {
		$this->container()->get( GatedPostTasks::class )->on_post_new();
	}

	/**
	 * A boolean flag (`1`, `true`, `"true"`).
	 *
	 * @param mixed $value Raw value.
	 */
	private static function flag( $value ): bool {
		return in_array( $value, array( true, 1, '1', 'true' ), true );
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
