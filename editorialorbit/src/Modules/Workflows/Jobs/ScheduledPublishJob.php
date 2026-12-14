<?php
/**
 * `eorb_scheduled_publish` and the scheduled-post gate on `publish_future_post` (EO-WF-006,
 * jobs.md, hooks.md §3.2).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Jobs;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskStatusSync;
use EditorialOrbit\Modules\Workflows\Gate\GateGuard;
use EditorialOrbit\Modules\Workflows\Gate\GateResult;
use EditorialOrbit\Modules\Workflows\Gate\PublishGate;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Modules\Workflows\Runs\StepRun;
use EditorialOrbit\Modules\Workflows\Runs\WorkflowService;
use EditorialOrbit\Support\Dates;
use Throwable;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * A scheduled gated post is checked again when it goes live, on the `cron` path (the capability
 * check uses the person who scheduled it):
 * - WP-Cron's `publish_future_post` at priority 5, before core's own callback at 10;
 * - this job, queued at `post_date_gmt` + 30 s whenever a gated post enters `future` (covers a
 *   missed WP-Cron run), and the 15-minute audit (ScheduledGateAuditJob).
 *
 * Gate passes: `wp_publish_post()` inside GateGuard::allow(), `gate.passed` logged.
 * Gate fails: the post moves to `eorb-in-review` and the task to In review (an approval that
 * still stood is reset), `gate.refused` and `scheduled.reverted` are logged,
 * `eorb_scheduled_post_reverted` fires, and the author, approvers and scheduler get `publish_blocked`.
 * Either way core's callback then finds no `future` post and does nothing.
 */
class ScheduledPublishJob {

	public const HOOK   = 'eorb_scheduled_publish';
	public const MODULE = 'workflows';

	/**
	 * Seconds after `post_date_gmt` the job runs.
	 */
	public const DELAY = 30;

	/**
	 * Retry delays on a database error, in seconds (2 min, 10 min).
	 *
	 * @var list<int>
	 */
	public const RETRIES = array( 120, 600 );

	public const PUBLISHED = 'published';
	public const REVERTED  = 'reverted';
	public const SKIPPED   = 'skipped';

	/**
	 * The rule.
	 *
	 * @var PublishGate
	 */
	private PublishGate $gate;

	/**
	 * Runs and approval resets.
	 *
	 * @var WorkflowService
	 */
	private WorkflowService $service;

	/**
	 * Tasks.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Task status sync.
	 *
	 * @var TaskStatusSync
	 */
	private TaskStatusSync $sync;

	/**
	 * Runs.
	 *
	 * @var RunRepository
	 */
	private RunRepository $runs;

	/**
	 * Activity log.
	 *
	 * @var ActivityLogger
	 */
	private ActivityLogger $activity;

	/**
	 * Job queue.
	 *
	 * @var JobScheduler
	 */
	private JobScheduler $scheduler;

	/**
	 * Notifications.
	 *
	 * @var Notifier|null
	 */
	private ?Notifier $notifier;

	/**
	 * Build the job.
	 *
	 * @param PublishGate     $gate      The rule.
	 * @param WorkflowService $service   Runs and approval resets.
	 * @param TaskRepository  $tasks     Tasks.
	 * @param TaskStatusSync  $sync      Task status sync.
	 * @param RunRepository   $runs      Runs.
	 * @param ActivityLogger  $activity  Activity log.
	 * @param JobScheduler    $scheduler Job queue.
	 * @param Notifier|null   $notifier  Notifications.
	 */
	public function __construct( PublishGate $gate, WorkflowService $service, TaskRepository $tasks, TaskStatusSync $sync, RunRepository $runs, ActivityLogger $activity, JobScheduler $scheduler, ?Notifier $notifier = null ) {
		$this->gate      = $gate;
		$this->service   = $service;
		$this->tasks     = $tasks;
		$this->sync      = $sync;
		$this->runs      = $runs;
		$this->activity  = $activity;
		$this->scheduler = $scheduler;
		$this->notifier  = $notifier;
	}

	/**
	 * Hook into WordPress.
	 */
	public function register_hooks(): void {
		add_action( 'publish_future_post', array( $this, 'on_publish_future_post' ), 5, 1 );
		add_action( 'transition_post_status', array( $this, 'track_schedule' ), 10, 3 );
	}

	/**
	 * Remove the hooks (tests, module switched off mid-request).
	 */
	public function unregister_hooks(): void {
		remove_action( 'publish_future_post', array( $this, 'on_publish_future_post' ), 5 );
		remove_action( 'transition_post_status', array( $this, 'track_schedule' ), 10 );
	}

	/**
	 * `publish_future_post` p5: WP-Cron is about to publish a scheduled post.
	 *
	 * @param mixed $post_id Post ID.
	 */
	public function on_publish_future_post( $post_id ): void {
		$post = is_numeric( $post_id ) ? get_post( (int) $post_id ) : null;
		if ( ! $post instanceof WP_Post || 'future' !== $post->post_status || ! $this->gate->is_gated( (string) $post->post_type ) ) {
			return;
		}
		if ( strtotime( $post->post_date_gmt . ' GMT' ) > time() ) {
			return; // Not due: core reschedules it.
		}
		if ( GateGuard::publishing_held() ) {
			return; // Safe mode or a copy: GateGuard holds core's publish and tries again in an hour.
		}

		$this->publish_or_revert( $post );
	}

	/**
	 * `transition_post_status` p10: keep one `eorb_scheduled_publish` per scheduled gated post,
	 * at its current date; none once it leaves `future`.
	 *
	 * @param mixed $new_status New status.
	 * @param mixed $old_status Old status.
	 * @param mixed $post       Post.
	 */
	public function track_schedule( $new_status, $old_status, $post ): void {
		if ( ! $post instanceof WP_Post || ( 'future' !== $new_status && 'future' !== $old_status ) || ! $this->gate->is_gated( (string) $post->post_type ) ) {
			return;
		}

		$this->scheduler->unschedule_matching( self::HOOK, array( 'post_id' => $post->ID ), self::MODULE );

		// The safety net may have refused the move already.
		if ( 'future' !== $new_status || 'future' !== get_post_status( $post->ID ) ) {
			return;
		}

		$date = get_post_field( 'post_date_gmt', $post->ID, 'raw' );
		$date = is_string( $date ) ? $date : '';
		$when = strtotime( $date . ' GMT' );
		if ( false === $when ) {
			return;
		}

		$this->scheduler->schedule_single(
			$when + self::DELAY,
			self::HOOK,
			array(
				'post_id'       => $post->ID,
				'expected_date' => $date,
			),
			self::MODULE,
			false
		);
	}

	/**
	 * Run the job.
	 *
	 * @param array<string, mixed> $payload `{post_id, expected_date}` (and `attempt` on a retry).
	 * @return string `published`, `reverted` or `skipped`.
	 * @throws Throwable When the last retry fails too.
	 */
	public function run( array $payload ): string {
		$post_id  = isset( $payload['post_id'] ) && is_numeric( $payload['post_id'] ) ? (int) $payload['post_id'] : 0;
		$expected = isset( $payload['expected_date'] ) && is_string( $payload['expected_date'] ) ? $payload['expected_date'] : '';

		$post = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post instanceof WP_Post || 'future' !== $post->post_status || $post->post_date_gmt !== $expected || ! $this->gate->is_gated( (string) $post->post_type ) ) {
			return self::SKIPPED; // Published, unscheduled or moved to another date (that date has its own job).
		}
		if ( strtotime( $post->post_date_gmt . ' GMT' ) > time() || GateGuard::publishing_held() ) {
			return self::SKIPPED; // JobGate holds this job while publishing is held; never revert then.
		}

		try {
			return $this->publish_or_revert( $post );
		} catch ( Throwable $error ) {
			$attempt = isset( $payload['attempt'] ) && is_numeric( $payload['attempt'] ) ? (int) $payload['attempt'] : 0;
			if ( ! isset( self::RETRIES[ $attempt ] ) ) {
				throw $error;
			}

			$this->scheduler->schedule_single( time() + self::RETRIES[ $attempt ], self::HOOK, array( 'attempt' => $attempt + 1 ) + $payload, self::MODULE, false );

			return self::SKIPPED;
		}
	}

	/**
	 * Check a due scheduled post on the `cron` path: publish it, or send it back to review.
	 *
	 * @param WP_Post $post A `future` post that is due.
	 * @return string `published` or `reverted`.
	 */
	public function publish_or_revert( WP_Post $post ): string {
		$result = $this->check( $post );

		return $result->passed() ? $this->publish( $post, $result ) : $this->revert( $post, $result );
	}

	/**
	 * The gate for a scheduled post, on the `cron` path.
	 *
	 * @param WP_Post $post A `future` post.
	 */
	public function check( WP_Post $post ): GateResult {
		$this->tasks->forget();

		return $this->gate->evaluate( $post, 0, 'cron', 'future' );
	}

	/**
	 * Publish a scheduled post whose gate passed.
	 *
	 * @param WP_Post    $post   Post.
	 * @param GateResult $result The passed result.
	 */
	public function publish( WP_Post $post, GateResult $result ): string {
		return $this->as_system(
			function () use ( $post, $result ): string {
				if ( null !== $result->override && null !== $result->run_id ) {
					$this->runs->consume_override( $result->run_id, $result->override );
				}

				GateGuard::allow( $post->ID, static fn() => wp_publish_post( $post->ID ) );

				$this->tasks->forget();
				$this->service->record_pass( $post, 0, 'cron', $result, $this->tasks->find_by_post( $post->ID )?->id );

				return self::PUBLISHED;
			}
		);
	}

	/**
	 * Send a scheduled post whose gate no longer passes back to review (EO-WF-006).
	 *
	 * @param WP_Post    $post   Post.
	 * @param GateResult $result Why.
	 */
	public function revert( WP_Post $post, GateResult $result ): string {
		return $this->as_system(
			function () use ( $post, $result ): string {
				$this->tasks->forget();
				$task = $this->tasks->find_by_post( $post->ID );

				$this->service->record_refusal( $post, 0, $result, 'cron', $task?->id );

				if ( null === $task ) {
					GateGuard::allow(
						$post->ID,
						static fn() => wp_update_post(
							array(
								'ID'          => $post->ID,
								'post_status' => 'draft',
							)
						)
					);

					return self::REVERTED;
				}

				$scheduler = $this->runs->scheduled_by( $task->id );
				$task      = $this->back_to_review( $task, $post );

				$this->activity->log(
					'scheduled.reverted',
					'task',
					$task->id,
					array(
						'actor_id' => 0,
						'source'   => 'cron',
						'meta'     => array(
							'post_id' => $post->ID,
							'date'    => Dates::to_iso( $post->post_date_gmt ),
							'reasons' => $result->reasons(),
						),
					)
				);

				/**
				 * Fires after a scheduled post was sent back to review at publish time (EO-WF-006).
				 *
				 * @param WP_Post    $post   The post.
				 * @param Task       $task   Its task.
				 * @param GateResult $result Why the gate refused.
				 */
				do_action( 'eorb_scheduled_post_reverted', $post, $task, $result );

				$this->notify_blocked( $task, $post, $scheduler );

				return self::REVERTED;
			}
		);
	}

	/**
	 * Task to In review and the post to `eorb-in-review`. An approval that still stands is reset
	 * (the post needs approval again); otherwise the status follows and the run catches up.
	 *
	 * @param Task    $task Task.
	 * @param WP_Post $post Post.
	 */
	private function back_to_review( Task $task, WP_Post $post ): Task {
		if ( $this->has_standing_approval( $task ) ) {
			return $this->service->reset_approval( $task, 'workflow_changed', 'cron' );
		}

		return GateGuard::allow(
			$post->ID,
			function () use ( $task ): Task {
				if ( StatusRegistry::IN_REVIEW !== $task->status ) {
					return $this->sync->write_status( $task, StatusRegistry::IN_REVIEW, 'cron', true, 'scheduled_reverted' );
				}

				$this->sync->push( $task );

				return $task;
			}
		);
	}

	/**
	 * Whether an approval step of the task's run is still approved.
	 *
	 * @param Task $task Task.
	 */
	private function has_standing_approval( Task $task ): bool {
		$run = $this->runs->open_for_task( $task->id );
		if ( null === $run ) {
			return false;
		}

		$latest = $this->service->latest_step_runs( $run );
		foreach ( $this->service->steps( $run ) as $step ) {
			$row = $latest[ $step->id ] ?? null;
			if ( $step->is_approval && null !== $row && StepRun::APPROVED === $row->status ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * `publish_blocked` to the author, the approvers and the scheduler.
	 *
	 * @param Task     $task      Task.
	 * @param WP_Post  $post      Post.
	 * @param int|null $scheduler Who scheduled it.
	 */
	private function notify_blocked( Task $task, WP_Post $post, ?int $scheduler ): void {
		if ( null === $this->notifier ) {
			return;
		}

		$recipients = array( $task->created_by, (int) $post->post_author );
		if ( null !== $scheduler && $scheduler > 0 ) {
			$recipients[] = $scheduler;
		}

		$run = $this->runs->open_for_task( $task->id );
		if ( null !== $run ) {
			foreach ( $this->service->steps( $run ) as $step ) {
				if ( $step->is_approval ) {
					$recipients = array_merge( $recipients, $this->service->assignee_user_ids( $step, $task ) );
				}
			}
		}

		$this->notifier->notify(
			'publish_blocked',
			array_values( array_unique( array_filter( $recipients ) ) ),
			array(
				'actor_id' => 0,
				'task_id'  => $task->id,
				'source'   => 'cron',
				'vars'     => array( 'task' => $task->title ),
			)
		);
	}

	/**
	 * Run as the system (user 0), as WP-Cron does: activity shows "System".
	 *
	 * @template T
	 * @param callable(): T $work The work.
	 * @return T
	 */
	private function as_system( callable $work ) {
		$previous = get_current_user_id();
		if ( 0 === $previous ) {
			return $work();
		}

		wp_set_current_user( 0 );
		try {
			return $work();
		} finally {
			wp_set_current_user( $previous );
		}
	}
}
