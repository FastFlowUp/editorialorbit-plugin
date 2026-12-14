<?php
/**
 * The Plan list's server side (M1-T29, M1-T68): bulk edit with Undo and labels on tasks
 * (every label type as a filter, `label[]` in `GET /tasks`, the Task `labels` field), plus
 * the Details tab's `labels` on `PATCH /tasks/{id}` and its shared field order (M1-T71).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Fields\FieldValues;
use EditorialOrbit\Core\Fields\TaskFields;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Labels\LabelTypeRegistry;
use EditorialOrbit\Core\Labels\ObjectTermsRepository;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Modules\Plan\Campaigns\TaskCampaigns;
use EditorialOrbit\Modules\Plan\Labels\TaskLabels;
use EditorialOrbit\Modules\Plan\Labels\TaskLabelWrites;
use EditorialOrbit\Modules\Plan\Rest\BulkController;
use EditorialOrbit\Modules\Plan\Rest\FieldOrderController;
use EditorialOrbit\Modules\Plan\Tasks\BulkEditService;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskService;
use EditorialOrbit\Modules\Workflows\Gate\PublishGate;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Added by PlanServiceProvider (needs its TaskRepository, TaskService and StatusRegistry, the
 * core Activity provider and, for labels, the core Labels provider). Hook callbacks resolve
 * services from the container when they run.
 */
final class TaskListServiceProvider implements ServiceProvider {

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

		$container->singleton(
			TaskLabels::class,
			static fn( Container $c ): TaskLabels => new TaskLabels( $c->get( LabelTypeRegistry::class ), $c->get( ObjectTermsRepository::class ) )
		);
		$container->singleton(
			BulkEditService::class,
			static function ( Container $c ): BulkEditService {
				$bulk = new BulkEditService(
					$c->get( TaskRepository::class ),
					$c->get( TaskService::class ),
					self::task_labels( $c ),
					$c->get( ActivityLogger::class )
				);
				// Resolved when used: the fields, workflow and jobs providers may load later.
				$bulk->set_fields(
					static fn(): ?array => $c->has( FieldValues::class ) && $c->has( TaskFields::class )
						? array( $c->get( FieldValues::class ), $c->get( TaskFields::class ) )
						: null
				);
				$bulk->set_campaigns( static fn(): ?TaskCampaigns => $c->has( TaskCampaigns::class ) ? $c->get( TaskCampaigns::class ) : null );
				$bulk->set_jobs( static fn(): ?JobScheduler => $c->has( JobScheduler::class ) ? $c->get( JobScheduler::class ) : null );
				$bulk->set_gate( static fn( Task $task ): ?array => self::gate( $c, $task ) );

				return $bulk;
			}
		);
		$container->singleton(
			TaskLabelWrites::class,
			static fn( Container $c ): TaskLabelWrites => new TaskLabelWrites(
				$c->get( TaskLabels::class ),
				$c->get( TaskRepository::class ),
				$c->get( ActivityLogger::class )
			)
		);
		$container->singleton( FieldOrderController::class, static fn(): FieldOrderController => new FieldOrderController() );
		$container->singleton(
			BulkController::class,
			static fn( Container $c ): BulkController => new BulkController(
				$c->get( BulkEditService::class ),
				$c->get( StatusRegistry::class ),
				self::task_labels( $c )
			)
		);
	}

	/**
	 * Hook the routes and the label parts of the task filters, query and shape.
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( BulkEditService::JOB, array( $this, 'run_bulk_job' ) );
		add_filter( 'eorb_task_filters', array( $this, 'task_filters' ), 10, 1 );
		add_filter( 'eorb_task_query_args', array( $this, 'task_query_args' ), 10, 1 );
		add_filter( 'eorb_task_rest_response', array( $this, 'task_rest_response' ), 10, 2 );
		add_filter( 'rest_dispatch_request', array( $this, 'check_label_write' ), 10, 2 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'apply_label_write' ), 10, 3 );
		add_filter( 'eorb_step_required_fields', array( $this, 'step_required_labels' ), 5, 3 );
	}

	/**
	 * `eorb_step_required_fields`: label types required at the step that the task has no
	 * label of become `missing[]` (EO-WF-020; custom fields follow at priority 10). Before
	 * review (any step that isn't an approval) the label types marked "Needed before review"
	 * that apply to the task count too (EO-SET-006, R773).
	 *
	 * @param mixed $required `{labels[], fields[], missing?[]}`.
	 * @param mixed $step     The step.
	 * @param mixed $task     The task.
	 * @return mixed
	 */
	public function step_required_labels( $required, $step = null, $task = null ) {
		if ( ! is_array( $required ) || ! $task instanceof Task ) {
			return $required;
		}

		$labels = self::task_labels( $this->container() );
		if ( null === $labels ) {
			return $required;
		}

		$slugs = isset( $required['labels'] ) && is_array( $required['labels'] )
			? array_values( array_map( 'strval', array_filter( $required['labels'], 'is_scalar' ) ) )
			: array();
		if ( is_object( $step ) && empty( $step->is_approval ) ) {
			$object = null === $task->post_id ? 'task' : $task->post_type;
			foreach ( $labels->types() as $slug => $type ) {
				if ( $type->required && $type->applies_to( $object ) ) {
					$slugs[] = (string) $slug;
				}
			}
		}
		if ( array() === $slugs ) {
			return $required;
		}

		$missing             = isset( $required['missing'] ) && is_array( $required['missing'] ) ? $required['missing'] : array();
		$required['missing'] = array_merge( $missing, $labels->missing( $slugs, $task ) );

		return $required;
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
	 * Register the bulk routes.
	 */
	public function register_routes(): void {
		$this->container()->get( BulkController::class )->register_routes();
		$this->container()->get( FieldOrderController::class )->register_routes();
	}

	/**
	 * `rest_dispatch_request`: check `labels` of `POST /tasks` and `PATCH /tasks/{id}` (M1-T71).
	 *
	 * @param mixed $result  Null to let the route run.
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public function check_label_write( $result, $request ) {
		return null === self::task_labels( $this->container() )
			? $result
			: $this->container()->get( TaskLabelWrites::class )->check_write( $result, $request );
	}

	/**
	 * `rest_request_after_callbacks`: write the checked `labels` once the task change succeeded.
	 *
	 * @param mixed $response Response.
	 * @param mixed $handler  Route handler.
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public function apply_label_write( $response, $handler, $request ) {
		return null === self::task_labels( $this->container() )
			? $response
			: $this->container()->get( TaskLabelWrites::class )->apply_write( $response, $handler, $request );
	}

	/**
	 * `eorb_task_filters`: every label type with its terms (R42, EO-PLAN-007).
	 *
	 * @param mixed $filters What the Plan filter bar offers.
	 * @return mixed
	 */
	public function task_filters( $filters ) {
		$labels = self::task_labels( $this->container() );
		if ( ! is_array( $filters ) || null === $labels ) {
			return $filters;
		}

		$filters['label_types'] = $labels->filter_types();

		return $filters;
	}

	/**
	 * `eorb_task_query_args`: `label[]=type:slug` narrows the query to the tasks with those
	 * labels (any term within a type, every type asked).
	 *
	 * @param mixed $args `GET /tasks` arguments.
	 * @return mixed
	 */
	public function task_query_args( $args ) {
		if ( ! is_array( $args ) || empty( $args['label'] ) ) {
			return $args;
		}

		$labels = self::task_labels( $this->container() );
		$specs  = is_array( $args['label'] ) ? $args['label'] : explode( ',', (string) $args['label'] );
		$ids    = null === $labels ? array() : $labels->matching_task_ids( array_map( 'strval', $specs ) );
		if ( null === $ids ) {
			$ids = array();
		}

		if ( isset( $args['ids'] ) && is_array( $args['ids'] ) ) {
			$ids = array_values( array_intersect( array_map( 'intval', $args['ids'] ), $ids ) );
		}
		$args['ids'] = $ids;

		return $args;
	}

	/**
	 * `eorb_task_rest_response`: the task's labels, `{type: [slug, …]}` (linked posts' terms
	 * come from the term cache the list primes).
	 *
	 * @param mixed $data Task shape.
	 * @param mixed $task The task.
	 * @return mixed
	 */
	public function task_rest_response( $data, $task ) {
		if ( ! is_array( $data ) || ! $task instanceof Task ) {
			return $data;
		}

		$labels = self::task_labels( $this->container() );
		if ( null === $labels ) {
			return $data;
		}

		$data['labels'] = (object) ( $labels->for_tasks( array( $task ) )[ $task->id ] ?? array() );

		return $data;
	}

	/**
	 * `eorb_tasks_bulk_edit`: one batch of a background bulk edit (EO-PLAN-041).
	 *
	 * @param mixed $payload `{job_id}`.
	 */
	public function run_bulk_job( $payload ): void {
		$this->container()->get( BulkEditService::class )->run_job( is_array( $payload ) ? $payload : array() );
	}

	/**
	 * The approval check for scheduling or publishing a task, when Workflows is on: null when
	 * it passes (or doesn't apply), else `{code, message}` (EO-PLAN-041 preview).
	 *
	 * @param Container $container The plugin container.
	 * @param Task      $task      Task.
	 * @return array{code: string, message: string}|null
	 */
	private static function gate( Container $container, Task $task ): ?array {
		if ( null === $task->post_id || ! class_exists( PublishGate::class ) || ! $container->has( PublishGate::class ) ) {
			return null;
		}
		$post = get_post( $task->post_id );
		if ( ! $post instanceof WP_Post ) {
			return null;
		}
		$result = $container->get( PublishGate::class )->evaluate( $post, get_current_user_id(), 'ui' );
		if ( ! $result->applies || $result->passed() ) {
			return null;
		}

		return array(
			'code'    => $result->error_code(),
			'message' => $result->message(),
		);
	}

	/**
	 * The label service, when the core Labels provider is loaded.
	 *
	 * @param Container $container The plugin container.
	 */
	private static function task_labels( Container $container ): ?TaskLabels {
		return $container->has( LabelTypeRegistry::class ) && $container->has( ObjectTermsRepository::class )
			? $container->get( TaskLabels::class )
			: null;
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
