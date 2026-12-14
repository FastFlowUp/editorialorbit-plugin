<?php
/**
 * Pro extension of the Workflows module (overview.md §2.1).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Modules\Workflows\ActivityLog\ActivityLogFeature;
use EditorialOrbit\Modules\Workflows\Builder\BuilderFeature;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistFeature;
use EditorialOrbit\Modules\Workflows\Reviewers\ReviewerEvaluator;
use EditorialOrbit\Modules\Workflows\Reviewers\ReviewersFeature;
use EditorialOrbit\Modules\Workflows\Rules\RulesFeature;
use EditorialOrbit\Modules\Workflows\Rules\StepRules;
use EditorialOrbit\Modules\Workflows\Runs\SnapshotsFeature;
use EditorialOrbit\Modules\Workflows\Runs\StepActionsFeature;
use EditorialOrbit\Modules\Workflows\Sla\SlaFeature;

defined( 'ABSPATH' ) || exit;

/**
 * Loaded by the free module loader with `workflows` when Pro is entitled. Swaps in the
 * MultiStepEngine (`eorb_workflow_engine`, EO-WF-008) and adds the site-wide Activity log
 * (EO-WF-017, M1-T46: ActivityLogFeature) and the vertical steps builder (EO-WF-008, EO-WF-021,
 * M1-T41: BuilderFeature), per-post-type sets and "Apply to in-flight tasks" (EO-WF-009,
 * EO-WF-014, M1-T42: SnapshotsFeature), and Ask for changes to any step and skip (EO-WF-011,
 * EO-WF-012, M1-T43: StepActionsFeature), checklist gates (EO-WF-015, M1-T45: ChecklistFeature) and
 * step due dates, SLA warnings and escalation (EO-WF-013, M1-T44: SlaFeature), and several
 * reviewers on one approval step (EO-WF-036, M1-T114: ReviewersFeature) and rules on steps and
 * reviewers (EO-WF-037, M1-T116: RulesFeature).
 */
final class MultiStepExtension implements ServiceProvider {

	/**
	 * The Activity log's routes, export type and Settings section.
	 *
	 * @var ActivityLogFeature
	 */
	private ActivityLogFeature $activity_log;

	/**
	 * The steps builder: body checks and the Settings script.
	 *
	 * @var BuilderFeature
	 */
	private BuilderFeature $builder;

	/**
	 * Per-post-type sets, per-version "Re-approve after edits" and moving running tasks.
	 *
	 * @var SnapshotsFeature
	 */
	private SnapshotsFeature $snapshots;

	/**
	 * Send back to an earlier step and skip.
	 *
	 * @var StepActionsFeature
	 */
	private StepActionsFeature $step_actions;

	/**
	 * Checklist rules and the "before publish" gate.
	 *
	 * @var ChecklistFeature
	 */
	private ChecklistFeature $checklist;

	/**
	 * Step due dates, SLA warnings and escalation.
	 *
	 * @var SlaFeature
	 */
	private SlaFeature $sla;

	/**
	 * Several reviewers on one approval step.
	 *
	 * @var ReviewersFeature
	 */
	private ReviewersFeature $reviewers;

	/**
	 * Rules on steps and reviewers.
	 *
	 * @var RulesFeature
	 */
	private RulesFeature $rules;

	/**
	 * The plugin container (for the engine's reviewer evaluator).
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Build the extension.
	 */
	public function __construct() {
		$this->activity_log = new ActivityLogFeature();
		$this->builder      = new BuilderFeature();
		$this->snapshots    = new SnapshotsFeature();
		$this->step_actions = new StepActionsFeature();
		$this->checklist    = new ChecklistFeature();
		$this->reviewers    = new ReviewersFeature();
		$this->rules        = new RulesFeature();
		$this->sla          = new SlaFeature();
	}

	/**
	 * Register the services.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->activity_log->register( $container );
		$this->builder->register( $container );
		$this->snapshots->register( $container );
		$this->step_actions->register( $container );
		$this->checklist->register( $container );
		$this->reviewers->register( $container );
		$this->rules->register( $container );
		$this->container = $container;
		$this->sla->register( $container );
	}

	/**
	 * Only hooks: services (and the database) are resolved inside the callbacks.
	 */
	public function boot(): void {
		add_filter( 'eorb_workflow_engine', array( $this, 'workflow_engine' ) );
		$this->activity_log->boot();
		$this->builder->boot();
		$this->snapshots->boot();
		$this->step_actions->boot();
		$this->checklist->boot();
		$this->reviewers->boot();
		$this->rules->boot();
		$this->sla->boot();
	}

	/**
	 * `eorb_workflow_engine`: any number of steps in order (EO-WF-008).
	 *
	 * @param mixed $engine Free's engine.
	 * @return mixed
	 */
	public function workflow_engine( $engine ) {
		// Several reviewers decide when their step counts as approved (EO-WF-036); rules on
		// steps decide which step comes next (EO-WF-037).
		return new MultiStepEngine( $this->container?->get( ReviewerEvaluator::class ), $this->container?->get( StepRules::class ) );
	}

	/**
	 * Nothing to install: the tables come with the free plugin's schema.
	 */
	public function activate(): void {}

	/**
	 * Workflows and activity entries stay when Pro is off.
	 */
	public function deactivate(): void {}
}
