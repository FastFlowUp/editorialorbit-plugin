<?php
/**
 * Ask for changes to any step and skip (EO-WF-011, EO-WF-012; M1-T43), and switch workflow
 * ("Change steps", EO-WF-023; M1-T97).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Runs;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Modules\Plan\Comments\CommentService;
use EditorialOrbit\Modules\Plan\Comments\Rest\CommentsController;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Rest\RunController;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Runs\StepRun;
use EditorialOrbit\Modules\Workflows\Runs\StepRunRepository;
use EditorialOrbit\Modules\Workflows\Runs\WorkflowService;
use EditorialOrbit\Modules\Workflows\Templates\Step;

defined( 'ABSPATH' ) || exit;

/**
 * Part of MultiStepExtension (like SnapshotsFeature):
 *
 * - `rest_api_init` (after the free routes): `POST /tasks/{id}/run/send-back`, `…/run/skip` and
 *   `…/run/switch` replace the free plugin's `403 eorb_requires_pro` answers;
 * - `eorb_run_actions`: the Run shape lists `send_back`, `skip` and `switch_workflow` for who
 *   may use them, so the Steps panel offers "Send it back to" in Ask for changes, Skip step and
 *   Change steps.
 *
 * boot() only adds hooks; services are resolved when the hooks run.
 */
final class StepActionsFeature {

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Register the service and the routes' controller.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton(
			StepActions::class,
			static fn( Container $c ): StepActions => new StepActions(
				$c->get( WorkflowService::class ),
				$c->get( StepRunRepository::class ),
				$c->get( TaskRepository::class ),
				$c->get( ActivityLogger::class )
			)
		);
		$container->singleton(
			StepActionsController::class,
			static fn( Container $c ): StepActionsController => new StepActionsController(
				$c->get( StepActions::class ),
				$c->get( RunController::class ),
				$c->get( TaskRepository::class ),
				$c->get( CommentService::class ),
				$c->has( CommentsController::class ) ? $c->get( CommentsController::class ) : null
			)
		);
		$container->singleton(
			SwitchController::class,
			static fn( Container $c ): SwitchController => new SwitchController(
				$c->get( WorkflowService::class ),
				$c->get( RunController::class ),
				$c->get( TaskRepository::class )
			)
		);
	}

	/**
	 * Hook the routes and the actions list.
	 */
	public function boot(): void {
		// After the free Workflows module's routes (priority 10), so `override` replaces them.
		add_action( 'rest_api_init', array( $this, 'register_routes' ), 20 );
		add_filter( 'eorb_run_actions', array( $this, 'run_actions' ), 10, 5 );
	}

	/**
	 * `rest_api_init`: send back, skip and switch.
	 */
	public function register_routes(): void {
		if ( ! $this->container()->has( RunController::class ) ) {
			return; // The Workflows module is off.
		}

		$this->container()->get( StepActionsController::class )->register_routes();
		$this->container()->get( SwitchController::class )->register_routes();
	}

	/**
	 * `eorb_run_actions`: add `send_back`, `skip` and `switch_workflow`.
	 *
	 * @param mixed $actions Action keys.
	 * @param mixed $task    Task.
	 * @param mixed $run     Run.
	 * @param mixed $current Current step.
	 * @param mixed $row     Its latest step run.
	 * @return mixed
	 */
	public function run_actions( $actions, $task = null, $run = null, $current = null, $row = null ) {
		if ( ! is_array( $actions ) || ! $task instanceof Task || ! $run instanceof Run ) {
			return $actions;
		}

		$actions = $this->container()->get( StepActions::class )->available(
			array_values( array_filter( $actions, 'is_string' ) ),
			$task,
			$run,
			$current instanceof Step ? $current : null,
			$row instanceof StepRun ? $row : null
		);
		if ( SwitchController::may_switch( $task ) ) {
			$actions[] = 'switch_workflow'; // "Change steps" (EO-WF-023).
		}

		return $actions;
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
