<?php
/**
 * The Briefs module (key `briefs`): task briefs, their history and the brief routes.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Briefs;

use EditorialOrbit\Core\Activity\ActivityAccess;
use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Capabilities\MetaCaps;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Modules\Briefs\Editor\DetachedBriefSidebar;
use EditorialOrbit\Modules\Briefs\Rest\BriefsController;
use EditorialOrbit\Modules\Briefs\Rest\BriefTemplatesController;
use EditorialOrbit\Modules\Plan\Rest\TasksController;
use EditorialOrbit\Modules\Plan\Tasks\PostLinker;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Module provider, loaded by the module loader when `briefs` is on (M1-T47; templates M1-T48;
 * start drafting, "Ask for a brief first" and the detached-post sidebar M1-T49). Needs Plan (the
 * task repository) and the core Activity provider. When the module is off its routes, caps and
 * fields are simply not there; stored briefs are kept (BRF rule 5).
 */
final class BriefsServiceProvider implements ServiceProvider {

	/**
	 * Meta capability: read a task's brief (capabilities.md §3).
	 */
	public const VIEW_BRIEF = 'eorb_view_brief';

	/**
	 * Meta capability: write a task's brief (capabilities.md §3).
	 */
	public const EDIT_BRIEF = 'eorb_edit_brief';

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Register the brief services.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton( BriefRepository::class, static fn(): BriefRepository => new BriefRepository() );
		$container->singleton( BriefTemplates::class, static fn(): BriefTemplates => new BriefTemplates() );
		$container->singleton(
			BriefService::class,
			static fn( Container $c ): BriefService => new BriefService(
				$c->get( BriefRepository::class ),
				$c->get( BriefTemplates::class ),
				$c->get( TaskRepository::class ),
				$c->get( ActivityLogger::class )
			)
		);
		$container->singleton( RequireBrief::class, static fn(): RequireBrief => new RequireBrief() );
		$container->singleton(
			StartDrafting::class,
			static fn( Container $c ): StartDrafting => new StartDrafting(
				$c->get( BriefRepository::class ),
				$c->get( BriefTemplates::class ),
				$c->get( TaskRepository::class ),
				$c->get( PostLinker::class ),
				$c->get( ActivityLogger::class ),
				$c->has( Notifier::class ) ? $c->get( Notifier::class ) : null
			)
		);
		$container->singleton(
			BriefsController::class,
			static fn( Container $c ): BriefsController => new BriefsController(
				$c->get( BriefService::class ),
				$c->get( BriefTemplates::class ),
				$c->get( TaskRepository::class ),
				$c->get( StartDrafting::class ),
				$c->has( TasksController::class ) ? $c->get( TasksController::class ) : null
			)
		);
		$container->singleton(
			BriefTemplatesController::class,
			static fn( Container $c ): BriefTemplatesController => new BriefTemplatesController(
				$c->get( BriefTemplates::class ),
				$c->get( ActivityLogger::class )
			)
		);
		$container->singleton(
			DetachedBriefSidebar::class,
			static fn( Container $c ): DetachedBriefSidebar => new DetachedBriefSidebar(
				$c->get( TaskRepository::class ),
				$c->has( AssetLoader::class ) ? $c->get( AssetLoader::class ) : null
			)
		);
	}

	/**
	 * Hook the capabilities, the task shape, the history rule and the routes.
	 */
	public function boot(): void {
		add_filter( 'map_meta_cap', array( $this, 'map_meta_cap' ), 10, 4 );
		add_filter( 'eorb_task_rest_response', array( $this, 'task_rest_response' ), 10, 3 );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'eorb_step_required_fields', array( $this, 'step_required_fields' ), 20, 3 );
		add_filter( 'eorb_status_change_missing', array( $this, 'status_change_missing' ), 10, 3 );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_block_editor_assets' ) );
		$this->register_activity_rule();
	}

	/**
	 * Nothing to install: the table comes with the schema.
	 */
	public function activate(): void {}

	/**
	 * Nothing to undo: briefs are kept when the module is off (BRF rule 5).
	 */
	public function deactivate(): void {}

	/**
	 * `map_meta_cap`: `eorb_view_brief` follows `eorb_view_task` and `eorb_edit_brief` follows
	 * `eorb_edit_task` (capabilities.md §3, R91). Deleting is checked by BriefService::can_delete().
	 *
	 * @param mixed $caps    Primitive capabilities so far.
	 * @param mixed $cap     Capability being checked.
	 * @param mixed $user_id User ID.
	 * @param mixed $args    Extra arguments; `$args[0]` is the task ID.
	 * @return mixed
	 */
	public function map_meta_cap( $caps, $cap, $user_id, $args ) {
		if ( self::VIEW_BRIEF !== $cap && self::EDIT_BRIEF !== $cap ) {
			return $caps;
		}

		$task_id = is_array( $args ) && isset( $args[0] ) && is_numeric( $args[0] ) ? (int) $args[0] : 0;
		$user_id = is_numeric( $user_id ) ? (int) $user_id : 0;

		if ( self::VIEW_BRIEF === $cap ) {
			return map_meta_cap( MetaCaps::VIEW_TASK, $user_id, $task_id );
		}

		return map_meta_cap( MetaCaps::EDIT_TASK, $user_id, $task_id );
	}

	/**
	 * `eorb_task_rest_response`: `brief_summary` for people who can read the brief, and the brief
	 * itself for `include[]=brief` (rest-api.md §2).
	 *
	 * @param mixed $data    Task shape.
	 * @param mixed $task    Task.
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public function task_rest_response( $data, $task, $request ) {
		if ( ! is_array( $data ) || ! $task instanceof Task || ! current_user_can( self::VIEW_BRIEF, $task->id ) ) {
			return $data;
		}

		$container = $this->container();
		$brief     = $task->has_brief ? $container->get( BriefRepository::class )->find_by_task( $task->id ) : null;

		$data['brief_summary'] = null === $brief ? null : BriefService::summary( $brief );

		$include = $request instanceof \WP_REST_Request ? $request->get_param( 'include' ) : null;
		if ( is_array( $include ) && in_array( 'brief', $include, true ) ) {
			$data['brief'] = null === $brief ? null : $container->get( BriefsController::class )->prepare_brief( $brief, $task );
		}

		return $data;
	}

	/**
	 * Register the brief and brief template routes.
	 */
	public function register_routes(): void {
		$this->container()->get( BriefsController::class )->register_routes();
		$this->container()->get( BriefTemplatesController::class )->register_routes();
	}

	/**
	 * `eorb_step_required_fields`: "Ask for a brief first" (EO-BRF-005).
	 *
	 * @param mixed $required Requirements.
	 * @param mixed $step     Step.
	 * @param mixed $task     Task.
	 * @return mixed
	 */
	public function step_required_fields( $required, $step, $task ) {
		return $this->container()->get( RequireBrief::class )->step_required_fields( $required, $step, $task );
	}

	/**
	 * `eorb_status_change_missing`: "Ask for a brief first" (EO-BRF-005).
	 *
	 * @param mixed $missing Missing so far.
	 * @param mixed $task    Task.
	 * @param mixed $status  New status.
	 * @return mixed
	 */
	public function status_change_missing( $missing, $task, $status ) {
		return $this->container()->get( RequireBrief::class )->status_change_missing( $missing, $task, $status );
	}

	/**
	 * `enqueue_block_editor_assets`: the Brief in the EditorialOrbit sidebar of a detached
	 * post (EO-BRF-002 AC1, TC-BRF-002k).
	 */
	public function enqueue_block_editor_assets(): void {
		$this->container()->get( DetachedBriefSidebar::class )->enqueue();
	}

	/**
	 * `GET /activity?object_type=brief`: whoever may read the task's history reads its brief's.
	 */
	private function register_activity_rule(): void {
		$container = $this->container();
		if ( ! $container->has( ActivityAccess::class ) ) {
			return;
		}

		$container->get( ActivityAccess::class )->register(
			'brief',
			static function ( int $user_id, int $brief_id ) use ( $container ): ?bool {
				$brief = $container->get( BriefRepository::class )->find( $brief_id );
				if ( null === $brief || null === $brief->task_id ) {
					return null;
				}

				return user_can( $user_id, ActivityAccess::VIEW_TASK_ACTIVITY, $brief->task_id );
			}
		);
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
