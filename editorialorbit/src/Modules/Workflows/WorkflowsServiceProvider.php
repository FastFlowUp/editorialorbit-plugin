<?php
/**
 * The Workflows module (key `workflows`): the engine, runs and the publish gate. Comments are in Plan (R88).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows;

defined( 'ABSPATH' ) || exit;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Instance\InstanceService;
use EditorialOrbit\Core\Capabilities\Lookups\CampaignLookup;
use EditorialOrbit\Core\Capabilities\Lookups\TaskLookup;
use EditorialOrbit\Core\Capabilities\Lookups\TeamMembership;
use EditorialOrbit\Core\Capabilities\MetaCaps;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Database\ReadMemo;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Settings\SettingsRegistry;
use EditorialOrbit\Core\Settings\SettingsRepository;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Modules\Plan\Comments\CommentService;
use EditorialOrbit\Modules\Plan\Comments\Rest\CommentsController;
use EditorialOrbit\Modules\Plan\Rest\TasksController;
use EditorialOrbit\Modules\Plan\Tasks\PostLinker;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskService;
use EditorialOrbit\Modules\Plan\Tasks\TaskStatusSync;
use EditorialOrbit\Core\Labels\LabelTypeRegistry;
use EditorialOrbit\Core\Labels\ObjectTermsRepository;
use EditorialOrbit\Modules\Plan\Labels\TaskLabels;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistRegistry;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistService;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;
use EditorialOrbit\Modules\Workflows\Engine\SingleStepEngine;
use EditorialOrbit\Modules\Workflows\Engine\WorkflowEngine;
use EditorialOrbit\Modules\Workflows\Gate\ApprovalResetWatcher;
use EditorialOrbit\Modules\Workflows\Gate\GateGuard;
use EditorialOrbit\Modules\Workflows\Gate\OverrideService;
use EditorialOrbit\Modules\Workflows\Gate\PostStatusRepository;
use EditorialOrbit\Modules\Workflows\Gate\PublishGate;
use EditorialOrbit\Modules\Workflows\Jobs\DueCheckJob;
use EditorialOrbit\Modules\Workflows\Jobs\ScheduledGateAuditJob;
use EditorialOrbit\Modules\Workflows\Jobs\ScheduledPublishJob;
use EditorialOrbit\Modules\Workflows\Rest\ChecklistController;
use EditorialOrbit\Modules\Workflows\Rest\RunController;
use EditorialOrbit\Modules\Workflows\Rest\WorkflowsController;
use EditorialOrbit\Modules\Workflows\Runs\DueRepository;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Modules\Workflows\Runs\RunTaskLookup;
use EditorialOrbit\Modules\Workflows\Runs\StepRunRepository;
use EditorialOrbit\Modules\Workflows\Runs\WorkflowService;
use EditorialOrbit\Modules\Workflows\Settings\WorkflowsTab;
use EditorialOrbit\Modules\Workflows\Templates\DefaultWorkflowInstaller;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;
use EditorialOrbit\Support\Dates;
use Throwable;

/**
 * Module provider, loaded by the module loader when `workflows` is on (needs `plan`).
 * M1-T31 (engine, templates, runs, status transitions), M1-T33 (publish gate on every path),
 * When the module is off, none of this loads, so the gate is off (WF rule 11). Comments
 * (M1-T38) belong to Plan and keep working without this module (R88).
 */
final class WorkflowsServiceProvider implements ServiceProvider {

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Workflows features with their own providers, registered and booted with the module.
	 * (Providers added to the plugin while modules load would never boot.)
	 *
	 * @var array<int, ServiceProvider>
	 */
	private array $children = array();

	/**
	 * Register the workflow services.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton( WorkflowRepository::class, static fn(): WorkflowRepository => new WorkflowRepository() );
		$container->singleton( RunRepository::class, static fn(): RunRepository => new RunRepository() );
		$container->singleton( StepRunRepository::class, static fn(): StepRunRepository => new StepRunRepository() );
		$container->singleton( PostStatusRepository::class, static fn(): PostStatusRepository => new PostStatusRepository() );
		$container->singleton( DefaultWorkflowInstaller::class, static fn( Container $c ): DefaultWorkflowInstaller => new DefaultWorkflowInstaller( $c->get( WorkflowRepository::class ) ) );

		// Checklist rules (M1-T45, EO-WF-015): a module registers the rules through `eorb_checklist_rules`.
		$container->singleton( ChecklistRegistry::class, static fn(): ChecklistRegistry => new ChecklistRegistry() );
		$container->singleton(
			ChecklistService::class,
			static fn( Container $c ): ChecklistService => new ChecklistService(
				$c->get( ChecklistRegistry::class ),
				$c->get( RunRepository::class ),
				$c->get( WorkflowRepository::class ),
				$c->has( ContentRepository::class ) ? $c->get( ContentRepository::class ) : null,
				$c->has( ActivityLogger::class ) ? $c->get( ActivityLogger::class ) : null,
				static fn( Task $task ): array => $c->has( LabelTypeRegistry::class ) && $c->has( ObjectTermsRepository::class ) && $c->has( TaskLabels::class )
					? ( $c->get( TaskLabels::class )->for_tasks( array( $task ) )[ $task->id ] ?? array() )
					: array()
			)
		);
		$container->singleton(
			ChecklistController::class,
			static fn( Container $c ): ChecklistController => new ChecklistController( $c->get( ChecklistService::class ), $c->get( TaskRepository::class ) )
		);
		$container->singleton(
			WorkflowEngine::class,
			static function (): WorkflowEngine {
				$engine = new SingleStepEngine();

				/**
				 * Filters the workflow engine (MultiStepEngine).
				 *
				 * @param WorkflowEngine $engine The engine.
				 */
				$filtered = apply_filters( 'eorb_workflow_engine', $engine );

				return $filtered instanceof WorkflowEngine ? $filtered : $engine; // @phpstan-ignore ternary.elseUnreachable (a filter may return anything)
			}
		);
		$container->singleton(
			PublishGate::class,
			static fn( Container $c ): PublishGate => new PublishGate(
				$c->get( PostLinker::class ),
				$c->get( TaskRepository::class ),
				$c->get( RunRepository::class ),
				$c->get( StepRunRepository::class ),
				$c->get( WorkflowRepository::class ),
				$c->get( WorkflowEngine::class )
			)
		);
		$container->singleton(
			WorkflowService::class,
			static fn( Container $c ): WorkflowService => new WorkflowService(
				$c->get( WorkflowRepository::class ),
				$c->get( RunRepository::class ),
				$c->get( StepRunRepository::class ),
				$c->get( TaskRepository::class ),
				$c->get( TaskStatusSync::class ),
				$c->get( StatusRegistry::class ),
				$c->get( PostLinker::class ),
				$c->get( PublishGate::class ),
				$c->get( WorkflowEngine::class ),
				$c->get( DefaultWorkflowInstaller::class ),
				$c->get( ActivityLogger::class ),
				$c->has( Notifier::class ) ? $c->get( Notifier::class ) : null,
				$c->has( TeamRepository::class ) ? $c->get( TeamRepository::class ) : null,
				$c->get( ChecklistService::class )
			)
		);
		$container->singleton(
			GateGuard::class,
			static fn( Container $c ): GateGuard => new GateGuard(
				$c->get( PublishGate::class ),
				$c->get( WorkflowService::class ),
				$c->get( TaskRepository::class ),
				$c->get( TaskStatusSync::class ),
				$c->get( StatusRegistry::class ),
				$c->get( RunRepository::class ),
				$c->get( PostStatusRepository::class ),
				$c->get( ActivityLogger::class )
			)
		);

		// Publish without approval (M1-T39, R19).
		$container->singleton(
			OverrideService::class,
			static fn( Container $c ): OverrideService => new OverrideService(
				$c->get( RunRepository::class ),
				$c->get( WorkflowService::class ),
				$c->get( ActivityLogger::class ),
				$c->get( ChecklistService::class )
			)
		);

		// Run routes (M1-T32).
		$container->singleton(
			RunController::class,
			static fn( Container $c ): RunController => new RunController(
				$c->get( WorkflowService::class ),
				$c->get( WorkflowRepository::class ),
				$c->get( TaskRepository::class ),
				$c->get( TasksController::class ),
				$c->get( CommentService::class ),
				$c->has( CommentsController::class ) ? $c->get( CommentsController::class ) : null,
				$c->has( JobScheduler::class ) ? $c->get( JobScheduler::class ) : null,
				$c->get( OverrideService::class ),
				$c->get( ChecklistService::class )
			)
		);

		// Scheduled posts and approval reset (M1-T34).
		$container->singleton(
			ApprovalResetWatcher::class,
			static fn( Container $c ): ApprovalResetWatcher => new ApprovalResetWatcher(
				$c->get( WorkflowService::class ),
				$c->get( TaskRepository::class ),
				$c->get( RunRepository::class )
			)
		);
		$container->singleton(
			ScheduledPublishJob::class,
			static fn( Container $c ): ScheduledPublishJob => new ScheduledPublishJob(
				$c->get( PublishGate::class ),
				$c->get( WorkflowService::class ),
				$c->get( TaskRepository::class ),
				$c->get( TaskStatusSync::class ),
				$c->get( RunRepository::class ),
				$c->get( ActivityLogger::class ),
				$c->has( JobScheduler::class ) ? $c->get( JobScheduler::class ) : new JobScheduler(),
				$c->has( Notifier::class ) ? $c->get( Notifier::class ) : null
			)
		);
		$container->singleton(
			ScheduledGateAuditJob::class,
			static fn( Container $c ): ScheduledGateAuditJob => new ScheduledGateAuditJob( $c->get( ScheduledPublishJob::class ), $c->get( PostLinker::class ) )
		);

		// Due dates and step SLAs (M1-T44).
		$container->singleton( DueRepository::class, static fn(): DueRepository => new DueRepository() );
		$container->singleton(
			DueCheckJob::class,
			static fn( Container $c ): DueCheckJob => new DueCheckJob( $c->get( DueRepository::class ), $c->get( TaskRepository::class ), $c->get( WorkflowService::class ) )
		);

		// Settings › Steps routes (M1-T40).
		$container->singleton(
			WorkflowsController::class,
			static fn( Container $c ): WorkflowsController => new WorkflowsController(
				$c->get( WorkflowRepository::class ),
				$c->get( WorkflowService::class ),
				$c->get( RunRepository::class ),
				$c->get( PostLinker::class ),
				$c->has( SettingsRepository::class ) ? $c->get( SettingsRepository::class ) : null,
				$c->has( TeamRepository::class ) ? $c->get( TeamRepository::class ) : null,
				$c->has( ActivityLogger::class ) ? $c->get( ActivityLogger::class ) : null,
				$c->get( ChecklistRegistry::class )
			)
		);

		// The meta capabilities read run steps through this lookup (capabilities.md §3).
		$container->singleton(
			TaskLookup::class,
			static fn( Container $c ): TaskLookup => new RunTaskLookup(
				$c->get( TaskRepository::class ),
				$c->get( RunRepository::class ),
				$c->get( StepRunRepository::class ),
				$c->get( WorkflowRepository::class )
			)
		);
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

		foreach ( $this->children() as $child ) {
			$child->register( $container );
		}
	}

	/**
	 * The child providers, built once: the editor's content, versions and sync (M1-T78, T83, T85)
	 * and the task's featured image (M1-T132).
	 *
	 * @return array<int, ServiceProvider>
	 */
	private function children(): array {
		if ( array() === $this->children ) {
			$this->children = array(
				new Editor\EditorServiceProvider(),
				new Editor\FeaturedImage\FeaturedImageServiceProvider(),
				new \EditorialOrbit\Modules\Governance\GovernanceServiceProvider(),
			);
		}

		return $this->children;
	}

	/**
	 * Hook runs to task creation and status changes, route task status changes through the
	 * workflow, and enforce the gate.
	 */
	public function boot(): void {
		foreach ( $this->children() as $child ) {
			$child->boot();
		}

		add_action( 'eorb_task_created', array( $this, 'task_created' ), 10, 2 );
		add_action( 'eorb_task_status_changed', array( $this, 'task_status_changed' ), 10, 4 );
		add_filter( 'eorb_task_rest_response', array( $this, 'task_rest_response' ), 5, 3 );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );

		// Settings › Steps saves `eorb_settings_workflows` through `/settings/workflows` (M1-T40).
		$container = $this->container();
		if ( $container->has( SettingsRegistry::class ) ) {
			$container->get( SettingsRegistry::class )->add_schema( new WorkflowsTab( static fn(): WorkflowRepository => $container->get( WorkflowRepository::class ) ) );
		}
		add_action( WorkflowService::FINALIZE_JOB, array( $this, 'finalize_approval' ) );
		add_action( ScheduledPublishJob::HOOK, array( $this, 'run_scheduled_publish' ) );
		add_action( ScheduledGateAuditJob::HOOK, array( $this, 'run_scheduled_gate_audit' ) );
		add_action( DueCheckJob::HOOK, array( $this, 'run_due_check' ) );
		add_action( 'eorb_task_updated', array( $this, 'task_updated' ), 10, 2 );
		add_action( 'action_scheduler_init', array( $this, 'ensure_recurring' ) );
		add_filter( 'eorb_task_filters', array( $this, 'task_filters' ) );

		// Services touch the database when built, so they are wired on `init`, not here.
		if ( did_action( 'init' ) ) {
			$this->wire();
		} else {
			add_action( 'init', array( $this, 'wire' ), 1 );
		}
	}

	/**
	 * `init`: route task status changes through the workflow and enforce the gate.
	 */
	public function wire(): void {
		$container = $this->container();

		$container->get( TaskService::class )->set_transitioner(
			static fn( Task $task, string $to, string $source ): Task => $container->get( WorkflowService::class )->transition( $task, $to, $source )
		);
		$container->get( TaskService::class )->set_reschedule_check(
			static fn( Task $task ): array => $container->get( GateGuard::class )->check_reschedule( $task )
		);
		$container->get( GateGuard::class )->register_hooks();
		// Safe mode and copies (EO-CORE-018): the gate refuses and scheduled posts are held.
		GateGuard::hold_publishing_when(
			static fn(): bool => $container->has( InstanceService::class ) && $container->get( InstanceService::class )->publishing_held()
		);
		if ( false === has_filter( 'eorb_gate_check', array( GateGuard::class, 'filter_gate_check' ) ) ) {
			add_filter( 'eorb_gate_check', array( GateGuard::class, 'filter_gate_check' ), 99 );
			add_filter( 'eorb_safe_mode_request_publishes', array( $this, 'approval_publishes' ), 10, 2 );
		}
		$container->get( ApprovalResetWatcher::class )->register_hooks();
		// Task lists read each task's run several times; a read-only request reads it once.
		ReadMemo::register();
		$container->get( ScheduledPublishJob::class )->register_hooks();
	}

	/**
	 * `eorb_task_filters`: the active workflows with their current steps (`workflows[{id, name,
	 * steps[]}]`, rest-api.md `GET /tasks/filters`), so the Plan and Reports filters offer them.
	 *
	 * @param mixed $filters Filters.
	 * @return mixed
	 */
	public function task_filters( $filters ) {
		if ( ! is_array( $filters ) ) {
			return $filters;
		}
		$repository = $this->container()->get( WorkflowRepository::class );
		$workflows  = array();
		foreach ( $repository->all( true ) as $workflow ) {
			$steps = array();
			foreach ( null === $workflow->current_version_id ? array() : $repository->steps( $workflow->current_version_id ) as $step ) {
				$steps[] = array(
					'key'  => $step->step_key,
					'name' => $step->name,
				);
			}
			$workflows[] = array(
				'id'    => $workflow->id,
				'name'  => $workflow->name,
				'steps' => $steps,
			);
		}
		$filters['workflows'] = $workflows;

		return $filters;
	}

	/**
	 * `eorb_safe_mode_request_publishes`: an approval of a task with a publish time still to
	 * come schedules it on approval (R170), so safe mode refuses it with `423` (TC-CORE-018h).
	 *
	 * @param mixed $publishes Whether the request publishes.
	 * @param mixed $path      Route after `/editorialorbit/v1`.
	 * @return mixed
	 */
	public function approval_publishes( $publishes, $path ) {
		if ( true === $publishes || ! is_string( $path ) || 1 !== preg_match( '#^/tasks/(\d+)/run/(approve|complete)$#', $path, $match ) ) {
			return $publishes;
		}

		$task = $this->container()->get( TaskRepository::class )->get( (int) $match[1] );

		return null !== $task && null !== $task->planned_at && $task->planned_at > Dates::now_utc();
	}

	/**
	 * Job `eorb_scheduled_publish` (`{post_id, expected_date}`, EO-WF-006).
	 *
	 * @param mixed $payload Job payload.
	 */
	public function run_scheduled_publish( $payload ): void {
		$this->container()->get( ScheduledPublishJob::class )->run( is_array( $payload ) ? $payload : array() );
	}

	/**
	 * Job `eorb_scheduled_gate_audit` (`{}`, every 15 minutes, EO-WF-006).
	 *
	 * @param mixed $payload Job payload.
	 */
	public function run_scheduled_gate_audit( $payload = array() ): void {
		$this->container()->get( ScheduledGateAuditJob::class )->run( is_array( $payload ) ? $payload : array() );
	}

	/**
	 * Job `eorb_due_check` (`{}`, hourly): task due dates, then `eorb_due_check_run` (M1-T44).
	 */
	public function run_due_check(): void {
		$this->container()->get( DueCheckJob::class )->run();
	}

	/**
	 * `eorb_task_updated`: a new due date shows Overdue (or stops showing it) at once.
	 *
	 * @param mixed $task    Task.
	 * @param mixed $changes Field => `[before, after]`.
	 */
	public function task_updated( $task, $changes = array() ): void {
		if ( $task instanceof Task && is_array( $changes ) && isset( $changes['due_at'] ) ) {
			$this->container()->get( DueCheckJob::class )->refresh_task( $task->id );
		}
	}

	/**
	 * `action_scheduler_init`: keep the audit scheduled (admin, cron and WP-CLI requests only, like core jobs).
	 */
	public function ensure_recurring(): void {
		if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			$this->schedule_recurring();
		}
	}

	/**
	 * Schedule `eorb_scheduled_gate_audit` and `eorb_due_check` unless they are queued.
	 */
	private function schedule_recurring(): void {
		$container = $this->container();
		$scheduler = $container->has( JobScheduler::class ) ? $container->get( JobScheduler::class ) : new JobScheduler();
		$scheduler->schedule_every( ScheduledGateAuditJob::HOOK, ScheduledGateAuditJob::INTERVAL, ScheduledPublishJob::MODULE );
		$scheduler->schedule_every( DueCheckJob::HOOK, DueCheckJob::INTERVAL, ScheduledPublishJob::MODULE );
	}

	/**
	 * `rest_api_init`: the run routes and the Settings › Steps routes.
	 */
	public function register_routes(): void {
		$this->container()->get( RunController::class )->register_routes();
		$this->container()->get( WorkflowsController::class )->register_routes();
		$this->container()->get( ChecklistController::class )->register_routes();
	}

	/**
	 * Job `eorb_approval_finalize` (`{task_id, run_id, step_run_id}`): close an approval's Undo window (R51e).
	 *
	 * @param mixed $payload Job payload.
	 */
	public function finalize_approval( $payload ): void {
		if ( is_array( $payload ) && isset( $payload['step_run_id'] ) ) {
			$this->container()->get( WorkflowService::class )->finalize_approval( (int) $payload['step_run_id'] );
		}
	}

	/**
	 * Install the built-in workflow (EO-WF-001).
	 */
	public function activate(): void {
		try {
			$this->container()->get( DefaultWorkflowInstaller::class )->install();
			$this->schedule_recurring();
		} catch ( Throwable $error ) {
			// The tables may not exist yet; the workflow is installed on first use instead.
			unset( $error );
		}
	}

	/**
	 * Nothing to undo.
	 */
	public function deactivate(): void {}

	/**
	 * `eorb_task_created`: start the run (EO-WF-001).
	 *
	 * @param mixed $task   Task.
	 * @param mixed $source Source.
	 */
	public function task_created( $task, $source = '' ): void {
		if ( $task instanceof Task ) {
			$this->container()->get( WorkflowService::class )->start_run( $task, is_string( $source ) ? $source : '' );
		}
	}

	/**
	 * `eorb_task_status_changed`: keep the run in step with status changes made elsewhere.
	 *
	 * @param mixed $task       Task.
	 * @param mixed $old_status Old status.
	 * @param mixed $new_status New status.
	 * @param mixed $source     Source.
	 */
	public function task_status_changed( $task, $old_status, $new_status, $source = '' ): void {
		if ( $task instanceof Task && is_string( $old_status ) && is_string( $new_status ) ) {
			$this->container()->get( WorkflowService::class )->on_task_status_changed( $task, $old_status, $new_status );
			$this->container()->get( DueCheckJob::class )->refresh_task( $task->id );
		}
	}

	/**
	 * `eorb_task_rest_response`: the task's run summary and who asked for changes. With
	 * `include[]=run` (the task page's one call, M1-T70) the summary also carries the full
	 * Run fields of `GET /tasks/{id}/run`: `steps`, `gate`, `available_actions`, `undo` …
	 *
	 * @param mixed $data    Response data.
	 * @param mixed $task    Task.
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public function task_rest_response( $data, $task, $request = null ) {
		if ( is_array( $data ) && $task instanceof Task ) {
			$service  = $this->container()->get( WorkflowService::class );
			$include  = $request instanceof \WP_REST_Request ? $request->get_param( 'include' ) : null;
			$with_run = is_array( $include ) && in_array( 'run', $include, true );
			if ( $with_run ) {
				// Like `GET /tasks/{id}/run`: an approval past its undo window opens the gate (R51e).
				$service->finalize_due( $task );
				$started = $service->start_missing( $task );
				if ( $started !== $task ) {
					$task           = $started;
					$data['status'] = $task->status;
				}
			}
			$data['run']                  = $service->run_summary( $task );
			$data['changes_requested_by'] = $service->changes_requested_by( $task );

			if ( is_array( $data['run'] ) && $with_run ) {
				$full = $this->container()->get( RunController::class )->prepare_run( $task );
				if ( null !== $full ) {
					$data['run'] = array_merge( $full, $data['run'] );
				}
			}
		}

		return $data;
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
