<?php
/**
 * Step due dates, SLA warnings and escalation (EO-WF-013, M1-T44).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Sla;

use DateTimeImmutable;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Runs\DueRepository;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Modules\Workflows\Runs\StepRun;
use EditorialOrbit\Modules\Workflows\Runs\StepRunRepository;
use EditorialOrbit\Modules\Workflows\Runs\WorkflowService;
use EditorialOrbit\Modules\Workflows\Templates\Step;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;
use EditorialOrbit\Modules\Workflows\Jobs\SlaCheckJob;

defined( 'ABSPATH' ) || exit;

/**
 * Part of MultiStepExtension (like BuilderFeature).
 *
 * - `eorb_step_due_at`: a starting step's due date from SlaCalculator (due mode, business days,
 *   site timezone).
 * - `eorb_due_check_run`: SlaCheckJob (`eorb_sla_check`) in the hourly due check.
 * - `eorb_step_started`, `eorb_run_completed`, `eorb_task_status_changed`: the task's Overdue
 *   flag follows its current step at once.
 * - `eorb_task_updated`: a new planned date moves a "before the planned date" step's due date.
 *
 * boot() only adds hooks; services are resolved when the hooks run.
 */
final class SlaFeature {

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Register the job.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton(
			SlaCheckJob::class,
			static fn( Container $c ): SlaCheckJob => new SlaCheckJob(
				$c->get( DueRepository::class ),
				$c->get( WorkflowService::class ),
				$c->get( WorkflowRepository::class ),
				$c->get( RunRepository::class ),
				$c->get( StepRunRepository::class ),
				$c->get( TaskRepository::class ),
				$c->has( TeamRepository::class ) ? $c->get( TeamRepository::class ) : null
			)
		);
	}

	/**
	 * Hook the due maths, the hourly check and the flag refreshes.
	 */
	public function boot(): void {
		add_filter( 'eorb_step_due_at', array( $this, 'step_due_at' ), 10, 4 );
		add_action( 'eorb_due_check_run', array( $this, 'run_check' ) );
		add_action( 'eorb_step_started', array( $this, 'step_started' ), 20 );
		add_action( 'eorb_run_completed', array( $this, 'run_completed' ), 20 );
		add_action( 'eorb_task_status_changed', array( $this, 'task_changed' ), 20 );
		add_action( 'eorb_task_updated', array( $this, 'task_updated' ), 20, 2 );
	}

	/**
	 * `eorb_step_due_at`: the due date by the step's mode and the set's business-days setting.
	 *
	 * @param mixed $due_at     Free's due date.
	 * @param mixed $step       Step.
	 * @param mixed $task       Task.
	 * @param mixed $started_at When it starts, UTC.
	 * @return mixed
	 */
	public function step_due_at( $due_at, $step = null, $task = null, $started_at = '' ) {
		if ( ! $step instanceof Step || ! $task instanceof Task || ! is_string( $started_at ) || '' === $started_at ) {
			return $due_at;
		}

		return $this->due_for( $step, $task, $started_at );
	}

	/**
	 * `eorb_due_check_run`: the step SLA check.
	 *
	 * @param mixed $now The due check's "now".
	 */
	public function run_check( $now = null ): void {
		$this->container()->get( SlaCheckJob::class )->run( $now instanceof DateTimeImmutable ? $now : new DateTimeImmutable( 'now' ) );
	}

	/**
	 * `eorb_step_started`: the task's flag follows its new step.
	 *
	 * @param mixed $step_run Step run.
	 */
	public function step_started( $step_run ): void {
		if ( $step_run instanceof StepRun ) {
			$this->refresh( $step_run->task_id );
		}
	}

	/**
	 * `eorb_run_completed`: no open step is overdue any more.
	 *
	 * @param mixed $run Run.
	 */
	public function run_completed( $run ): void {
		if ( $run instanceof Run ) {
			$this->refresh( $run->task_id );
		}
	}

	/**
	 * `eorb_task_status_changed`: put back the step flag Free's own refresh cleared.
	 *
	 * @param mixed $task Task.
	 */
	public function task_changed( $task ): void {
		if ( $task instanceof Task ) {
			$this->refresh( $task->id );
		}
	}

	/**
	 * `eorb_task_updated`: a new planned date moves the open step's due date when it counts back
	 * from the planned date; a new due date keeps the step flag.
	 *
	 * @param mixed $task    Task.
	 * @param mixed $changes Field => `[before, after]`.
	 */
	public function task_updated( $task, $changes = array() ): void {
		if ( ! $task instanceof Task || ! is_array( $changes ) ) {
			return;
		}

		if ( array_key_exists( 'planned_at', $changes ) && null !== $task->current_run_id ) {
			$this->move_planned_due( $task );
		}
		if ( array_key_exists( 'planned_at', $changes ) || array_key_exists( 'due_at', $changes ) ) {
			$this->refresh( $task->id );
		}
	}

	/**
	 * Recompute the open "before the planned date" step's due date of a task.
	 *
	 * @param Task $task Task.
	 */
	private function move_planned_due( Task $task ): void {
		$container = $this->container();
		$service   = $container->get( WorkflowService::class );
		$run       = $service->run_for_task( $task );
		$step      = null === $run ? null : $service->current_step( $run );
		$row       = null === $run || null === $step ? null : ( $service->latest_step_runs( $run )[ $step->id ] ?? null );
		if ( null === $step || null === $row || StepRun::IN_PROGRESS !== $row->status || 'before_planned' !== $step->due_mode || null === $row->started_at ) {
			return;
		}

		$due = $this->due_for( $step, $task, $row->started_at );
		if ( $due !== $row->due_at ) {
			$container->get( StepRunRepository::class )->update( $row->id, array( 'due_at' => $due ) );
		}
	}

	/**
	 * A step's due date for a task.
	 *
	 * @param Step   $step       Step.
	 * @param Task   $task       Task.
	 * @param string $started_at When it started, UTC.
	 */
	private function due_for( Step $step, Task $task, string $started_at ): ?string {
		$settings = $this->container()->get( WorkflowRepository::class )->version_settings( $step->workflow_version_id );

		return SlaCalculator::for_site()->due_at( $step->due_offset_days, $step->due_mode, (bool) ( $settings['business_days'] ?? false ), $started_at, $task->planned_at );
	}

	/**
	 * Recompute one task's Overdue flag: its own due date, then its current step's.
	 *
	 * @param int $task_id Task.
	 */
	private function refresh( int $task_id ): void {
		$container = $this->container();
		$due       = $container->get( DueRepository::class );
		$now       = gmdate( 'Y-m-d H:i:s' );

		$changed = $due->refresh_task_flags( $now, $task_id ) + $due->flag_overdue_steps( $now, $task_id );
		if ( $changed > 0 ) {
			$container->get( TaskRepository::class )->forget( $task_id );
		}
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
