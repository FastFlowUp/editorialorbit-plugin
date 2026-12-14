<?php
/**
 * `eorb_sla_check`: step SLAs on the hourly due check (`eorb_due_check_run`; jobs.md, EO-WF-013).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Jobs;

use DateTimeImmutable;
use DateTimeZone;
use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Jobs\DueCheckJob;
use EditorialOrbit\Modules\Workflows\Runs\DueRepository;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Modules\Workflows\Runs\StepRunRepository;
use EditorialOrbit\Modules\Workflows\Runs\WorkflowService;
use EditorialOrbit\Modules\Workflows\Templates\Step;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;
use EditorialOrbit\Modules\Workflows\Sla\SlaCalculator;

defined( 'ABSPATH' ) || exit;

/**
 * For each open step of an active run with a due date:
 * - due within 24 hours: "due soon" to its assignees, once (`due_soon_notified_at`);
 * - past due: the task shows Overdue (`eorb_tasks.is_overdue`) and "overdue" goes to its
 *   assignees, once (`overdue_notified_at`);
 * - past due by the step's escalation delay (business days when the set counts them):
 *   "escalated" to the step's escalation people and teams, once (`escalated_at`).
 *
 * A stamp older than the step's current due date counts as unsent, so a due date that moves
 * later warns again. Each warning is claimed before it is sent.
 */
class SlaCheckJob {

	/**
	 * Job name (no queue of its own: it runs inside `eorb_due_check`).
	 */
	public const HOOK = 'eorb_sla_check';

	/**
	 * Build the job.
	 *
	 * @param DueRepository       $due        Due-date SQL.
	 * @param WorkflowService     $workflows  Assignees and notifications.
	 * @param WorkflowRepository  $templates  Steps and version settings.
	 * @param RunRepository       $runs       Runs.
	 * @param StepRunRepository   $step_runs  Step runs.
	 * @param TaskRepository      $tasks      Tasks.
	 * @param TeamRepository|null $teams      Teams, for team escalation.
	 * @param SlaCalculator|null  $calculator Due maths; the site's timezone when null.
	 */
	public function __construct(
		private DueRepository $due,
		private WorkflowService $workflows,
		private WorkflowRepository $templates,
		private RunRepository $runs,
		private StepRunRepository $step_runs,
		private TaskRepository $tasks,
		private ?TeamRepository $teams = null,
		private ?SlaCalculator $calculator = null
	) {}

	/**
	 * Run the check.
	 *
	 * @param DateTimeImmutable $now The due check's "now".
	 * @return array{flagged: int, due_soon: list<int>, overdue: list<int>, escalated: list<int>} Step run IDs warned.
	 */
	public function run( DateTimeImmutable $now ): array {
		$now   = $now->setTimezone( new DateTimeZone( 'UTC' ) );
		$stamp = $now->format( 'Y-m-d H:i:s' );
		$until = gmdate( 'Y-m-d H:i:s', $now->getTimestamp() + DueCheckJob::SOON );

		$done = array(
			'flagged'   => $this->due->flag_overdue_steps( $stamp ),
			'due_soon'  => array(),
			'overdue'   => array(),
			'escalated' => array(),
		);
		$this->tasks->forget();

		foreach ( $this->due->steps_to_warn( $stamp, $until ) as $item ) {
			$task = $this->tasks->get( $item['task_id'] );
			$run  = $this->runs->find( $item['run_id'] );
			$row  = $this->step_runs->find( $item['id'] );
			$step = null === $run ? null : $this->step( $run->workflow_version_id, $item['step_id'] );
			if ( null === $task || null === $run || null === $row || null === $step ) {
				continue;
			}

			$vars = array(
				'step' => $step->name,
				'due'  => DueCheckJob::day( $item['due_at'] ),
			);

			if ( $item['due_at'] > $stamp ) {
				if ( $this->due->claim_step( $item['id'], 'due_soon_notified_at', $stamp ) ) {
					$this->workflows->notify( 'due_soon', $this->workflows->assignee_user_ids( $step, $task, $row ), $task, $vars + array( 'relative' => DueCheckJob::relative( $item['due_at'], $now ) ), 'cron', 0 );
					$done['due_soon'][] = $item['id'];
				}
				continue;
			}

			if ( $this->due->claim_step( $item['id'], 'overdue_notified_at', $stamp ) ) {
				$this->workflows->notify( 'overdue', $this->workflows->assignee_user_ids( $step, $task, $row ), $task, $vars, 'cron', 0 );
				$done['overdue'][] = $item['id'];
			}

			$people = $this->escalation_user_ids( $step );
			if ( array() === $people ) {
				continue;
			}
			$business = (bool) ( $this->templates->version_settings( $run->workflow_version_id )['business_days'] ?? false );
			$at       = $this->calculator()->escalate_at( $item['due_at'], $step->escalation_delay_days, $business );
			if ( $stamp >= $at && $this->due->claim_step( $item['id'], 'escalated_at', $stamp ) ) {
				$names = array_filter( array_map( static fn( array $who ): string => (string) ( $who['name'] ?? '' ), $this->workflows->named_assignees( $step, $task, $row ) ) );
				$this->workflows->notify(
					'escalated',
					$people,
					$task,
					$vars + array(
						'n'        => $this->calculator()->days_overdue( $item['due_at'], $now ),
						'assignee' => implode( ', ', $names ),
					),
					'cron',
					0
				);
				$done['escalated'][] = $item['id'];
			}
		}

		$this->tasks->forget();

		return $done;
	}

	/**
	 * The people a step escalates to: each person, and every member of each team.
	 *
	 * @param Step $step The step.
	 * @return list<int>
	 */
	public function escalation_user_ids( Step $step ): array {
		$ids = array();
		foreach ( $step->escalate_to as $entry ) {
			$type  = $entry['type'] ?? '';
			$value = $entry['value'] ?? null;
			if ( ! is_numeric( $value ) ) {
				continue;
			}
			if ( 'user' === $type ) {
				$ids[] = (int) $value;
			} elseif ( 'team' === $type && null !== $this->teams ) {
				$ids = array_merge( $ids, $this->teams->member_ids( (int) $value ) );
			}
		}

		return array_values( array_unique( array_filter( $ids, static fn( int $id ): bool => $id > 0 ) ) );
	}

	/**
	 * One step of a version.
	 *
	 * @param int $version_id Version.
	 * @param int $step_id    Step.
	 */
	private function step( int $version_id, int $step_id ): ?Step {
		foreach ( $this->templates->steps( $version_id ) as $step ) {
			if ( $step->id === $step_id ) {
				return $step;
			}
		}

		return null;
	}

	/**
	 * The calculator.
	 */
	private function calculator(): SlaCalculator {
		$this->calculator ??= SlaCalculator::for_site();

		return $this->calculator;
	}
}
