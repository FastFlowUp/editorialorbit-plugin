<?php
/**
 * Several reviewers on one approval step: data, runner and gate (EO-WF-036, R54c; M1-T114).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Reviewers;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Capabilities\MetaCaps;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Rest\RunController;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Modules\Workflows\Runs\StepRun;
use EditorialOrbit\Modules\Workflows\Runs\StepRunRepository;
use EditorialOrbit\Modules\Workflows\Templates\Step;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Part of MultiStepExtension (like StepActionsFeature). Hooks into the free run:
 *
 * - `eorb_step_started`: a step with reviewers gets one `eorb_step_reviews` row per reviewer;
 * - `eorb_approval_completes_step` and `eorb_before_changes_requested` / `eorb_changes_requested`:
 *   Approve and Ask for changes act on one reviewer row (`reviewer_key`);
 * - `eorb_step_sent_back`, `eorb_task_withdrawn`, `eorb_approval_reset`, `eorb_approval_undone`:
 *   approvals go back to Waiting;
 * - `map_meta_cap` (after the free mapping): reviewers of the current step can view the task
 *   and pass `eorb_approve_task` (never on their own work unless Administrator, WF rule 6);
 * - `eorb_run_actions` and `eorb_run_shape`: the Run shape lists `reviews` (M1-T115's Steps panel);
 * - `rest_api_init`: `GET /tasks/{id}/reviews`.
 *
 * MultiStepEngine asks ReviewerEvaluator whether a step counts as approved, so the publish gate
 * and R18 read the same rows. boot() only adds hooks; services are resolved when they run.
 */
final class ReviewersFeature {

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

		$container->singleton( StepReviewRepository::class, static fn(): StepReviewRepository => new StepReviewRepository() );
		$container->singleton( ReviewerEvaluator::class, static fn( Container $c ): ReviewerEvaluator => new ReviewerEvaluator( $c->get( StepReviewRepository::class ) ) );
		$container->singleton(
			ReviewService::class,
			static fn( Container $c ): ReviewService => new ReviewService(
				$c->get( StepReviewRepository::class ),
				$c->get( RunRepository::class ),
				$c->get( StepRunRepository::class ),
				$c->get( WorkflowRepository::class ),
				$c->get( TaskRepository::class ),
				$c->get( ActivityLogger::class ),
				$c->has( TeamRepository::class ) ? $c->get( TeamRepository::class ) : null
			)
		);
		$container->singleton(
			ReviewsController::class,
			static fn( Container $c ): ReviewsController => new ReviewsController( $c->get( ReviewService::class ), $c->get( RunController::class ), $c->get( TaskRepository::class ) )
		);
	}

	/**
	 * Hook into the run.
	 */
	public function boot(): void {
		add_action( 'eorb_step_started', array( $this, 'step_started' ), 10, 2 );
		add_filter( 'eorb_approval_completes_step', array( $this, 'approval_completes_step' ), 10, 8 );
		add_action( 'eorb_before_changes_requested', array( $this, 'before_changes_requested' ), 10, 5 );
		add_action( 'eorb_changes_requested', array( $this, 'changes_requested' ), 10, 4 );
		add_action( 'eorb_step_sent_back', array( $this, 'step_sent_back' ), 10, 5 );
		add_action( 'eorb_task_withdrawn', array( $this, 'task_withdrawn' ), 10, 1 );
		add_action( 'eorb_approval_reset', array( $this, 'approval_reset' ), 10, 1 );
		add_action( 'eorb_approval_undone', array( $this, 'approval_undone' ), 10, 3 );
		add_filter( 'map_meta_cap', array( $this, 'map_meta_cap' ), 20, 4 );
		// Before StepActionsFeature (10), which offers send back when request_changes is listed.
		add_filter( 'eorb_run_actions', array( $this, 'run_actions' ), 5, 5 );
		add_filter( 'eorb_run_shape', array( $this, 'run_shape' ), 10, 3 );
		add_action( 'rest_api_init', array( $this, 'register_routes' ), 20 );
	}

	/**
	 * `rest_api_init`: `GET /tasks/{id}/reviews`.
	 */
	public function register_routes(): void {
		if ( $this->container()->has( RunController::class ) ) {
			$this->container()->get( ReviewsController::class )->register_routes();
		}
	}

	/**
	 * `eorb_step_started`.
	 *
	 * @param mixed $step_run Step run.
	 * @param mixed $run      Run.
	 */
	public function step_started( $step_run, $run = null ): void {
		if ( $step_run instanceof StepRun && $run instanceof Run ) {
			$this->service()->step_started( $step_run, $run );
		}
	}

	/**
	 * `eorb_approval_completes_step`.
	 *
	 * @param mixed $completes    Whether the step completes.
	 * @param mixed $row          Step run.
	 * @param mixed $step         Step.
	 * @param mixed $task         Task.
	 * @param mixed $user_id      Approver.
	 * @param mixed $own          Self-approval.
	 * @param mixed $reviewer_key Row asked for.
	 * @param mixed $source       Source.
	 * @return mixed
	 */
	public function approval_completes_step( $completes, $row = null, $step = null, $task = null, $user_id = 0, $own = false, $reviewer_key = null, $source = '' ) {
		if ( true !== $completes || ! $row instanceof StepRun || ! $step instanceof Step || ! $task instanceof Task || ! $step->has_reviewers() ) {
			return $completes;
		}

		return $this->service()->approve( $row, $step, $task, (int) $user_id, (bool) $own, is_string( $reviewer_key ) ? $reviewer_key : null, (string) $source );
	}

	/**
	 * `eorb_before_changes_requested`.
	 *
	 * @param mixed $row          Step run.
	 * @param mixed $step         Step.
	 * @param mixed $task         Task.
	 * @param mixed $user_id      Who asks.
	 * @param mixed $reviewer_key Row asked for.
	 */
	public function before_changes_requested( $row, $step = null, $task = null, $user_id = 0, $reviewer_key = null ): void {
		if ( $row instanceof StepRun && $step instanceof Step && $task instanceof Task ) {
			$this->service()->before_changes( $row, $step, $task, (int) $user_id, is_string( $reviewer_key ) ? $reviewer_key : null );
		}
	}

	/**
	 * `eorb_changes_requested`.
	 *
	 * @param mixed $step_run   Step run.
	 * @param mixed $run        Run.
	 * @param mixed $user_id    Who asked.
	 * @param mixed $comment_id Comment.
	 */
	public function changes_requested( $step_run, $run = null, $user_id = 0, $comment_id = 0 ): void {
		if ( $step_run instanceof StepRun && $run instanceof Run ) {
			$this->service()->changes_requested( $step_run, $run, (int) $user_id, (int) $comment_id );
		}
	}

	/**
	 * `eorb_step_sent_back`.
	 *
	 * @param mixed $from       The attempt that asked.
	 * @param mixed $to         The restarted attempt.
	 * @param mixed $run        Run.
	 * @param mixed $user_id    Who asked.
	 * @param mixed $comment_id Comment.
	 */
	public function step_sent_back( $from, $to = null, $run = null, $user_id = 0, $comment_id = 0 ): void {
		if ( $from instanceof StepRun && $to instanceof StepRun && $run instanceof Run ) {
			$this->service()->sent_back( $from, $to, $run, (int) $user_id, (int) $comment_id );
		}
	}

	/**
	 * `eorb_task_withdrawn`.
	 *
	 * @param mixed $task Task.
	 */
	public function task_withdrawn( $task ): void {
		$run = $task instanceof Task ? $this->container()->get( RunRepository::class )->open_for_task( $task->id ) : null;
		if ( null !== $run ) {
			$this->service()->reset_run( $run );
		}
	}

	/**
	 * `eorb_approval_reset` (R18 and other resets).
	 *
	 * @param mixed $run Run.
	 */
	public function approval_reset( $run ): void {
		if ( $run instanceof Run ) {
			$this->service()->reset_run( $run );
		}
	}

	/**
	 * `eorb_approval_undone` (R51e).
	 *
	 * @param mixed $step_run Step run as approved.
	 * @param mixed $run      Run.
	 * @param mixed $user_id  Who undid it.
	 */
	public function approval_undone( $step_run, $run = null, $user_id = 0 ): void {
		if ( $step_run instanceof StepRun && $run instanceof Run ) {
			$this->service()->approval_undone( $step_run, $run, (int) $user_id );
		}
	}

	/**
	 * `map_meta_cap` (priority 20): `eorb_view_task` and `eorb_approve_task` for reviewers of
	 * the task's current step that the free mapping refused (it only knows the step run's
	 * first person, team and role).
	 *
	 * @param mixed $caps    Required caps.
	 * @param mixed $cap     Meta cap.
	 * @param mixed $user_id User.
	 * @param mixed $args    `[task ID]`.
	 * @return mixed
	 */
	public function map_meta_cap( $caps, $cap = '', $user_id = 0, $args = array() ) {
		if ( array( 'do_not_allow' ) !== $caps || ! in_array( $cap, array( MetaCaps::VIEW_TASK, MetaCaps::APPROVE_TASK ), true ) || ! is_array( $args ) || ! is_numeric( $args[0] ?? null ) ) {
			return $caps;
		}

		$user_id = (int) $user_id;
		$task    = $user_id > 0 ? $this->container()->get( TaskRepository::class )->get( (int) $args[0] ) : null;
		if ( null === $task || ! $this->service()->is_current_reviewer( $user_id, $task ) ) {
			return $caps;
		}
		if ( MetaCaps::VIEW_TASK === $cap ) {
			return array( 'eorb_view_plan' );
		}
		if ( self::is_own_work( $user_id, $task ) && ! user_can( $user_id, 'manage_options' ) ) {
			return $caps; // WF rule 6: never on your own work unless Administrator.
		}

		return array( 'eorb_approve' );
	}

	/**
	 * `eorb_run_actions`: on a step with several reviewers, Approve and Ask for changes are
	 * listed only while one of the user's rows is open to them.
	 *
	 * @param mixed $actions Action keys.
	 * @param mixed $task    Task.
	 * @param mixed $run     Run.
	 * @param mixed $current Current step.
	 * @param mixed $row     Its latest attempt.
	 * @return mixed
	 */
	public function run_actions( $actions, $task = null, $run = null, $current = null, $row = null ) {
		if ( ! is_array( $actions ) || ! $task instanceof Task || ! $current instanceof Step || ! $current->has_reviewers() ) {
			return $actions;
		}
		unset( $run, $row );

		$can = $this->service()->can( $task, get_current_user_id() );
		if ( null === $can ) {
			return $actions;
		}

		$drop = array();
		if ( ! $can['approve'] ) {
			$drop[] = 'approve';
		}
		if ( ! $can['changes'] ) {
			$drop[] = 'request_changes';
		}

		return array_values( array_diff( $actions, $drop ) );
	}

	/**
	 * `eorb_run_shape`: add `reviews`.
	 *
	 * @param mixed $shape Run shape.
	 * @param mixed $task  Task.
	 * @param mixed $run   Run.
	 * @return mixed
	 */
	public function run_shape( $shape, $task = null, $run = null ) {
		if ( ! is_array( $shape ) || ! $task instanceof Task || ! $run instanceof Run ) {
			return $shape;
		}

		return $this->service()->run_shape( $shape, $task, $run, get_current_user_id() );
	}

	/**
	 * Whether the user created the task or wrote its linked post (WF rule 6).
	 *
	 * @param int  $user_id User.
	 * @param Task $task    Task.
	 */
	private static function is_own_work( int $user_id, Task $task ): bool {
		return $task->created_by === $user_id || ( null !== $task->post_id && (int) get_post_field( 'post_author', $task->post_id ) === $user_id );
	}

	/**
	 * The review service.
	 */
	private function service(): ReviewService {
		return $this->container()->get( ReviewService::class );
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
