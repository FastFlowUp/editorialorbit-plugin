<?php
/**
 * Rules on steps and reviewers: the evaluator and what it does to runs (EO-WF-037, M1-T116).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Rules;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Modules\Workflows\Runs\StepRun;
use EditorialOrbit\Modules\Workflows\Runs\StepRunRepository;
use EditorialOrbit\Modules\Workflows\Templates\Step;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;
use EditorialOrbit\Modules\Workflows\Reviewers\StepReviewRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Part of MultiStepExtension. MultiStepEngine asks StepRules in next_step(); the hooks:
 *
 * - `eorb_step_completed`, `eorb_step_approved`, `eorb_step_skipped` (before next_step() runs):
 *   later steps whose rule doesn't match are recorded as skipped (`step.skipped_by_rule`);
 * - `eorb_reviewer_rule_result` / `eorb_reviewer_rule_reason`: reviewer rows by rule;
 * - `eorb_task_updated` and `set_object_terms` (categories): a reviewer row that starts
 *   matching before its step completes is added and its people told;
 * - `eorb_notification_recipients`: people only in rows that aren't needed aren't told;
 * - `eorb_run_shape`: `steps[].run.skipped_by_rule`;
 * - `eorb_activity_labels`, and `GET /workflows/rule-schema`.
 *
 * boot() only adds hooks; services are resolved when they run.
 */
final class RulesFeature {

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

		$container->singleton( SiteRuleCatalog::class, static fn( Container $c ): SiteRuleCatalog => new SiteRuleCatalog( $c ) );
		$container->singleton( ConditionEvaluator::class, static fn( Container $c ): ConditionEvaluator => new ConditionEvaluator( $c->get( SiteRuleCatalog::class ) ) );
		$container->singleton( TaskFactsReader::class, static fn( Container $c ): TaskFactsReader => new TaskFactsReader( $c ) );
		$container->singleton( StepRules::class, static fn( Container $c ): StepRules => new StepRules( $c->get( ConditionEvaluator::class ), $c->get( TaskFactsReader::class ) ) );
		$container->singleton(
			RuleRunner::class,
			static fn( Container $c ): RuleRunner => new RuleRunner(
				$c->get( StepRules::class ),
				$c->get( WorkflowRepository::class ),
				$c->get( RunRepository::class ),
				$c->get( StepRunRepository::class ),
				$c->get( StepReviewRepository::class ),
				$c->get( TaskRepository::class ),
				$c->get( ActivityLogger::class ),
				$c
			)
		);
		$container->singleton(
			RuleSchema::class,
			static fn( Container $c ): RuleSchema => new RuleSchema( $c->get( SiteRuleCatalog::class ), $c->get( ConditionEvaluator::class ), $c->get( WorkflowRepository::class ), $c )
		);
		$container->singleton( RulesController::class, static fn( Container $c ): RulesController => new RulesController( $c->get( RuleSchema::class ) ) );
	}

	/**
	 * Hook into the run.
	 */
	public function boot(): void {
		// Before the free service asks next_step(), and before other listeners read the run.
		add_action( 'eorb_step_completed', array( $this, 'step_finished' ), 5, 2 );
		add_action( 'eorb_step_approved', array( $this, 'step_finished' ), 5, 2 );
		add_action( 'eorb_step_skipped', array( $this, 'step_finished' ), 5, 2 );
		add_filter( 'eorb_reviewer_rule_result', array( $this, 'reviewer_rule_result' ), 10, 4 );
		add_filter( 'eorb_reviewer_rule_reason', array( $this, 'reviewer_rule_reason' ), 10, 4 );
		add_action( 'eorb_task_updated', array( $this, 'task_updated' ), 20, 3 );
		add_action( 'set_object_terms', array( $this, 'object_terms_set' ), 20, 4 );
		add_filter( 'eorb_notification_recipients', array( $this, 'recipients' ), 10, 3 );
		add_filter( 'eorb_run_shape', array( $this, 'run_shape' ), 20, 3 );
		add_filter( 'eorb_activity_labels', array( $this, 'activity_labels' ) );
		add_action( 'rest_api_init', array( $this, 'register_routes' ), 20 );
	}

	/**
	 * `rest_api_init`: `GET /workflows/rule-schema`.
	 */
	public function register_routes(): void {
		if ( $this->container()->has( WorkflowRepository::class ) ) {
			$this->container()->get( RulesController::class )->register_routes();
		}
	}

	/**
	 * A step finished: record the later steps its run passes over.
	 *
	 * @param mixed $step_run Step run.
	 * @param mixed $run      Run.
	 */
	public function step_finished( $step_run, $run = null ): void {
		if ( $step_run instanceof StepRun && $run instanceof Run ) {
			$this->runner()->skip_ahead( $step_run, $run );
		}
	}

	/**
	 * `eorb_reviewer_rule_result`.
	 *
	 * @param mixed $result   Result so far.
	 * @param mixed $reviewer Reviewer row.
	 * @param mixed $step     Step.
	 * @param mixed $task     Task.
	 * @return mixed
	 */
	public function reviewer_rule_result( $result, $reviewer = null, $step = null, $task = null ) {
		if ( ! is_string( $result ) || ! is_array( $reviewer ) || ! $step instanceof Step || ! $task instanceof Task ) {
			return $result;
		}

		return $this->runner()->reviewer_result( $result, $reviewer, $step, $task );
	}

	/**
	 * `eorb_reviewer_rule_reason`.
	 *
	 * @param mixed $reason   Reason so far.
	 * @param mixed $reviewer Reviewer row.
	 * @param mixed $step     Step.
	 * @param mixed $task     Task.
	 * @return mixed
	 */
	public function reviewer_rule_reason( $reason, $reviewer = null, $step = null, $task = null ) {
		if ( null !== $reason || ! is_array( $reviewer ) || ! $task instanceof Task ) {
			return $reason;
		}

		return $this->runner()->reviewer_reason( $reviewer, $task );
	}

	/**
	 * `eorb_task_updated`: labels, fields, campaign or content type may have changed.
	 *
	 * @param mixed $task    Task.
	 * @param mixed $changes Changes.
	 * @param mixed $source  Source.
	 */
	public function task_updated( $task, $changes = array(), $source = '' ): void {
		if ( $task instanceof Task ) {
			$this->runner()->recheck_reviewers( $task, is_string( $source ) ? $source : '' );
		}
	}

	/**
	 * `set_object_terms`: a linked post's categories changed.
	 *
	 * @param mixed $object_id Post ID.
	 * @param mixed $terms     Terms.
	 * @param mixed $tt_ids    Term taxonomy IDs.
	 * @param mixed $taxonomy  Taxonomy.
	 */
	public function object_terms_set( $object_id, $terms = array(), $tt_ids = array(), $taxonomy = '' ): void {
		if ( 'category' !== $taxonomy || ! is_numeric( $object_id ) || ! $this->container()->has( TaskRepository::class ) ) {
			return;
		}

		$task = $this->container()->get( TaskRepository::class )->find_by_post( (int) $object_id );
		if ( null !== $task ) {
			$this->runner()->recheck_reviewers( $task );
		}
	}

	/**
	 * `eorb_notification_recipients`.
	 *
	 * @param mixed $ids     Recipients.
	 * @param mixed $event   Event key.
	 * @param mixed $context Context.
	 * @return mixed
	 */
	public function recipients( $ids, $event = '', $context = array() ) {
		if ( ! is_array( $ids ) || ! is_string( $event ) || ! is_array( $context ) ) {
			return $ids;
		}

		return $this->runner()->recipients( array_values( array_map( 'intval', $ids ) ), $event, $context );
	}

	/**
	 * `eorb_run_shape`.
	 *
	 * @param mixed $shape Run shape.
	 * @param mixed $task  Task.
	 * @param mixed $run   Run.
	 * @return mixed
	 */
	public function run_shape( $shape, $task = null, $run = null ) {
		if ( ! is_array( $shape ) || ! $run instanceof Run ) {
			return $shape;
		}

		return $this->runner()->run_shape( $shape, $run );
	}

	/**
	 * `eorb_activity_labels`.
	 *
	 * @param mixed $labels Action => label.
	 * @return mixed
	 */
	public function activity_labels( $labels ) {
		if ( ! is_array( $labels ) ) {
			return $labels;
		}

		return array_merge(
			$labels,
			array(
				'step.skipped_by_rule'        => __( 'Skipped by a rule', 'editorialorbit' ),
				'step.reviewer_added_by_rule' => __( 'Reviewer added by a rule', 'editorialorbit' ),
			)
		);
	}

	/**
	 * The runner.
	 */
	private function runner(): RuleRunner {
		return $this->container()->get( RuleRunner::class );
	}

	/**
	 * The container given to register().
	 *
	 * @throws \LogicException When boot runs before register.
	 */
	private function container(): Container {
		if ( null === $this->container ) {
			throw new \LogicException( 'RulesFeature::register() must run first.' );
		}

		return $this->container;
	}
}
