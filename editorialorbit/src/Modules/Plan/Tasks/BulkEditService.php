<?php
/**
 * Bulk edit in the list, with a 30-second Undo (EO-PLAN-006, EO-PLAN-041; `POST /tasks/bulk`,
 * `POST /tasks/bulk/preview`, `GET /tasks/bulk/jobs/{job_id}`, `POST /tasks/bulk/undo`).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Tasks;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Fields\FieldValues;
use EditorialOrbit\Core\Fields\TaskFields;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Modules\Plan\Campaigns\TaskCampaigns;
use EditorialOrbit\Modules\Plan\Labels\TaskLabels;
use EditorialOrbit\Support\Dates;
use WP_Error;
use WP_Post;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON.

/**
 * Each task is changed through TaskService (so the workflow, the approval check and the date
 * rules apply, Plan rule 4) and on its own: a task that fails a rule is reported with why, the
 * others are saved. What each task looked like before is kept for 30 seconds under an undo
 * token that only the same person can use.
 *
 * EO-PLAN-041 adds `labels_set` (categories, tags and any other label type), `author_id` (the
 * linked post's author), `fields` (custom field values, through the fields service) and
 * Scheduled and Published as statuses (never Approved): a task that hasn't passed the approval
 * check is reported "Needs approval before publishing" and left as it was. More than
 * SYNC_LIMIT tasks run in the background (`eorb_tasks_bulk_edit`), BATCH at a time, and Undo
 * starts when the last batch is done.
 *
 * `campaign_id` (set, or `null` to clear) is allowed while the campaigns module is on (it adds
 * the key through `eorb_bulk_edit_changes`): the campaign must be live and visible to the person
 * (`eorb_view_campaign`), as for one task; it is written through TaskCampaigns, so Campaign
 * History and health follow, and Undo puts the old campaign back.
 *
 * @phpstan-type Changes array{assignee_id?: int|null, shift_days?: int, labels_add?: array<string, list<string>>, labels_remove?: array<string, list<string>>, labels_set?: array<string, list<string>>, campaign_id?: int|null, status?: string, author_id?: int, fields?: array<string, mixed>}
 * @phpstan-type Failure array{id: int, code: string, message: string}
 * @phpstan-type Job array{id: string, user_id: int, ids: list<int>, changes: array<string, mixed>, cursor: int, updated: list<int>, failed: list<Failure>, snapshot: array<int, array<string, mixed>>, status: string, created_at: int, finished_at: int|null, undo_token: string|null, undo_expires_at: string|null}
 */
final class BulkEditService {

	/**
	 * Most tasks in one bulk edit (rest-api.md §3).
	 */
	public const MAX_IDS = 500;

	/**
	 * Largest date shift in days, either way.
	 */
	public const MAX_SHIFT_DAYS = 365;

	/**
	 * How long Undo works, in seconds (EO-PLAN-006).
	 */
	public const UNDO_SECONDS = 30;

	/**
	 * Above this many tasks the edit runs in the background (EO-PLAN-041).
	 */
	public const SYNC_LIMIT = 50;

	/**
	 * Tasks changed per background run.
	 */
	public const BATCH = 25;

	/**
	 * The background job (jobs.md, group `editorialorbit-plan`).
	 */
	public const JOB = 'eorb_tasks_bulk_edit';

	/**
	 * Statuses bulk edit never sets: approving is a person's decision on one task (EO-PLAN-041
	 * narrows EO-PLAN-006, R910).
	 *
	 * @var list<string>
	 */
	public const BLOCKED_STATUSES = array( StatusRegistry::APPROVED );

	/**
	 * Statuses that need `eorb_publish` and pass the approval check per task.
	 *
	 * @var list<string>
	 */
	public const PUBLISH_STATUSES = array( StatusRegistry::SCHEDULED, StatusRegistry::PUBLISHED );

	/**
	 * Changes every site understands; the campaigns module adds `campaign_id` through
	 * `eorb_bulk_edit_changes`.
	 *
	 * @var list<string>
	 */
	public const CHANGES = array( 'assignee_id', 'shift_days', 'labels_add', 'labels_remove', 'labels_set', 'status', 'author_id', 'fields' );

	/**
	 * Transient prefix of undo snapshots.
	 */
	private const UNDO_PREFIX = 'eorb_bulk_undo_';

	/**
	 * Transient prefix of background jobs.
	 */
	private const JOB_PREFIX = 'eorb_bulk_job_';

	/**
	 * Storage.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Task rules.
	 *
	 * @var TaskService
	 */
	private TaskService $service;

	/**
	 * Labels on tasks (null while the Labels part isn't loaded).
	 *
	 * @var TaskLabels|null
	 */
	private ?TaskLabels $labels;

	/**
	 * Activity log.
	 *
	 * @var ActivityLogger
	 */
	private ActivityLogger $activity;

	/**
	 * Current Unix time (replaceable in tests).
	 *
	 * @var callable(): int
	 */
	private $clock;

	/**
	 * The fields service, when custom fields are loaded: `[FieldValues, TaskFields]` or null.
	 *
	 * @var (callable(): ?array{0: FieldValues, 1: TaskFields})|null
	 */
	private $fields = null;

	/**
	 * The approval check for one task, when Workflows is on: null when it passes, else
	 * `{code, message}`.
	 *
	 * @var (callable(Task): ?array{code: string, message: string})|null
	 */
	private $gate = null;

	/**
	 * Campaigns on tasks, when the campaigns module is on.
	 *
	 * @var (callable(): ?TaskCampaigns)|null
	 */
	private $campaigns = null;

	/**
	 * Queues background runs (null in tests that don't need it).
	 *
	 * @var (callable(): ?JobScheduler)|null
	 */
	private $jobs = null;

	/**
	 * Build the service.
	 *
	 * @param TaskRepository  $tasks    Storage.
	 * @param TaskService     $service  Task rules.
	 * @param TaskLabels|null $labels   Labels on tasks.
	 * @param ActivityLogger  $activity Activity log.
	 * @param callable|null   $clock    Current Unix time.
	 */
	public function __construct( TaskRepository $tasks, TaskService $service, ?TaskLabels $labels, ActivityLogger $activity, ?callable $clock = null ) {
		$this->tasks    = $tasks;
		$this->service  = $service;
		$this->labels   = $labels;
		$this->activity = $activity;
		$this->clock    = $clock ?? static fn(): int => time();
	}

	/**
	 * Replace the clock (tests).
	 *
	 * @param callable(): int $clock Current Unix time.
	 */
	public function set_clock( callable $clock ): void {
		$this->clock = $clock;
	}

	/**
	 * Where the fields service comes from (EO-PLAN-041 `fields`).
	 *
	 * @param (callable(): ?array{0: FieldValues, 1: TaskFields})|null $fields Resolver.
	 */
	public function set_fields( ?callable $fields ): void {
		$this->fields = $fields;
	}

	/**
	 * The approval check used by the preview (the real change goes through TaskService).
	 *
	 * @param (callable(Task): ?array{code: string, message: string})|null $gate Check.
	 */
	public function set_gate( ?callable $gate ): void {
		$this->gate = $gate;
	}

	/**
	 * Where campaign changes are written (`campaign_id`).
	 *
	 * @param (callable(): ?TaskCampaigns)|null $campaigns Resolver.
	 */
	public function set_campaigns( ?callable $campaigns ): void {
		$this->campaigns = $campaigns;
	}

	/**
	 * The campaigns service, or null while the campaigns module is off.
	 */
	public function campaigns_service(): ?TaskCampaigns {
		return null === $this->campaigns ? null : ( $this->campaigns )();
	}

	/**
	 * Where background runs are queued.
	 *
	 * @param (callable(): ?JobScheduler)|null $jobs Resolver.
	 */
	public function set_jobs( ?callable $jobs ): void {
		$this->jobs = $jobs;
	}

	/**
	 * The fields service, or null.
	 *
	 * @return array{0: FieldValues, 1: TaskFields}|null
	 */
	public function fields_service(): ?array {
		return null === $this->fields ? null : ( $this->fields )();
	}

	/**
	 * The change keys allowed on this site.
	 *
	 * @return list<string>
	 */
	public function allowed_changes(): array {
		/**
		 * Filters the bulk edit changes the site allows (the campaigns module adds `campaign_id`).
		 *
		 * @param list<string> $allowed_changes Change keys.
		 */
		$allowed = (array) apply_filters( 'eorb_bulk_edit_changes', self::CHANGES );
		if ( null === $this->fields_service() ) {
			$allowed = array_diff( $allowed, array( 'fields' ) );
		}
		if ( null === $this->campaigns_service() ) {
			$allowed = array_diff( $allowed, array( 'campaign_id' ) );
		}

		return array_values( array_filter( $allowed, 'is_string' ) );
	}

	/**
	 * Whether these IDs run in the background.
	 *
	 * @param int[] $ids Task IDs.
	 */
	public function runs_in_background( array $ids ): bool {
		return count( $ids ) > self::SYNC_LIMIT && null !== $this->scheduler();
	}

	/**
	 * Apply the changes to each task the user may edit.
	 *
	 * @param int[]                $ids     Task IDs (1–500).
	 * @param array<string, mixed> $changes Changes (already validated by the route).
	 * @phpstan-param Changes $changes
	 * @return array{updated: list<int>, failed: list<Failure>, undo_token: string|null, undo_expires_at: string|null}
	 */
	public function apply( array $ids, array $changes ): array {
		$ids    = self::unique_ids( $ids );
		$result = $this->apply_many( $ids, $changes, count( $ids ) );
		$undo   = $this->remember( get_current_user_id(), $result['snapshot'] );

		return array(
			'updated'         => $result['updated'],
			'failed'          => $result['failed'],
			'undo_token'      => $undo['token'],
			'undo_expires_at' => $undo['expires_at'],
		);
	}

	/**
	 * What a bulk edit would do, without changing anything (EO-PLAN-041 "preview").
	 *
	 * @param int[]                $ids     Task IDs.
	 * @param array<string, mixed> $changes Changes (validated by the route).
	 * @return array{total: int, will_change: int, unchanged: int, blocked: int, needs_approval: int, background: bool, failed: list<Failure>}
	 */
	public function preview( array $ids, array $changes ): array {
		$ids     = self::unique_ids( $ids );
		$allowed = $this->allowed_changes();
		$changes = array_intersect_key( $changes, array_flip( $allowed ) );
		$change  = 0;
		$same    = 0;
		$failed  = array();
		$gated   = 0;

		foreach ( $ids as $id ) {
			$task = $this->tasks->get( $id );
			$why  = $this->access_failure( $id, $task );
			if ( null === $why && null !== $task ) {
				$why = $this->would_fail( $task, $changes );
			}
			if ( null !== $why ) {
				$failed[] = $why;
				if ( 'eorb_publish_gate' === $why['code'] ) {
					++$gated;
				}
				continue;
			}
			if ( null !== $task && $this->would_change( $task, $changes ) ) {
				++$change;
			} else {
				++$same;
			}
		}

		return array(
			'total'          => count( $ids ),
			'will_change'    => $change,
			'unchanged'      => $same,
			'blocked'        => count( $failed ),
			'needs_approval' => $gated,
			'background'     => $this->runs_in_background( $ids ),
			'failed'         => $failed,
		);
	}

	/**
	 * Start a background bulk edit: store the job and queue its first batch.
	 *
	 * @param int[]                $ids     Task IDs.
	 * @param array<string, mixed> $changes Changes (validated by the route).
	 * @return array<string, mixed> The job's public shape.
	 */
	public function queue( array $ids, array $changes ): array {
		$job = array(
			'id'              => wp_generate_password( 20, false ),
			'user_id'         => get_current_user_id(),
			'ids'             => self::unique_ids( $ids ),
			'changes'         => $changes,
			'cursor'          => 0,
			'updated'         => array(),
			'failed'          => array(),
			'snapshot'        => array(),
			'status'          => 'queued',
			'created_at'      => ( $this->clock )(),
			'finished_at'     => null,
			'undo_token'      => null,
			'undo_expires_at' => null,
		);
		$this->save_job( $job );
		$this->schedule( $job['id'] );

		return self::job_shape( $job );
	}

	/**
	 * One background job, for the person who started it.
	 *
	 * @param string $job_id Job ID.
	 * @return array<string, mixed>
	 * @throws RestError `404 eorb_not_found`; `403 rest_forbidden` (someone else's job).
	 */
	public function job( string $job_id ): array {
		$job = $this->load_job( $job_id );
		if ( null === $job ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find this bulk edit.', 'editorialorbit' ), 404 );
		}
		if ( get_current_user_id() !== $job['user_id'] ) {
			throw new RestError( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'editorialorbit' ), 403 );
		}

		return self::job_shape( $job );
	}

	/**
	 * Run a background job's batch now when its queued run is late (WP-Cron doesn't run on
	 * every site), so the progress moves while the person watches.
	 *
	 * @param string $job_id Job ID.
	 * @param int    $late   Seconds a queued run may wait.
	 */
	public function nudge( string $job_id, int $late = 3 ): void {
		$job = $this->load_job( $job_id );
		if ( null === $job || ! in_array( $job['status'], array( 'queued', 'running' ), true ) ) {
			return;
		}
		$jobs = $this->scheduler();
		if ( null !== $jobs ) {
			$overdue = array() === $jobs->pending( self::JOB, array( 'job_id' => $job_id ), 'plan' );
			foreach ( $jobs->pending( self::JOB, array( 'job_id' => $job_id ), 'plan' ) as $action ) {
				if ( $action['timestamp'] <= time() - $late ) {
					$overdue = true;
				}
			}
			if ( ! $overdue ) {
				return;
			}
			$jobs->unschedule_matching( self::JOB, array( 'job_id' => $job_id ), 'plan' );
		}
		$this->run_job( array( 'job_id' => $job_id ) );
	}

	/**
	 * `eorb_tasks_bulk_edit`: change the next BATCH tasks as the person who started the job,
	 * then queue the next batch or finish (Undo starts now).
	 *
	 * @param array<string, mixed> $payload `{job_id}`.
	 */
	public function run_job( array $payload ): void {
		$job_id = isset( $payload['job_id'] ) && is_string( $payload['job_id'] ) ? $payload['job_id'] : '';
		$job    = $this->load_job( $job_id );
		if ( null === $job || in_array( $job['status'], array( 'done', 'failed' ), true ) ) {
			return;
		}

		$lock = 'eorb_bulk_lock_' . $job_id;
		if ( ! add_option( $lock, (string) time(), '', false ) ) {
			if ( time() - (int) get_option( $lock, 0 ) < 120 ) {
				return;
			}
			update_option( $lock, (string) time(), false );
		}

		$previous = get_current_user_id();
		try {
			wp_set_current_user( $job['user_id'] );
			$batch  = array_slice( $job['ids'], $job['cursor'], self::BATCH );
			$result = $this->apply_many( $batch, $job['changes'], count( $job['ids'] ) );

			$job['status']   = 'running';
			$job['cursor']  += count( $batch );
			$job['updated']  = array_values( array_merge( $job['updated'], $result['updated'] ) );
			$job['failed']   = array_values( array_merge( $job['failed'], $result['failed'] ) );
			$job['snapshot'] = $job['snapshot'] + $result['snapshot'];

			if ( $job['cursor'] >= count( $job['ids'] ) ) {
				$undo                   = $this->remember( $job['user_id'], $job['snapshot'] );
				$job['status']          = 'done';
				$job['finished_at']     = ( $this->clock )();
				$job['undo_token']      = $undo['token'];
				$job['undo_expires_at'] = $undo['expires_at'];
				$job['snapshot']        = array();
				$this->save_job( $job );
			} else {
				$this->save_job( $job );
				$this->schedule( $job_id );
			}
		} finally {
			wp_set_current_user( $previous );
			delete_option( $lock );
		}
	}

	/**
	 * Put every task of a bulk edit back as it was.
	 *
	 * @param string $token Undo token.
	 * @return array{restored: list<int>, failed: list<Failure>}
	 * @throws RestError `410 eorb_undo_expired`; `403 rest_forbidden` (someone else's edit).
	 */
	public function undo( string $token ): array {
		$key   = self::UNDO_PREFIX . md5( $token );
		$saved = '' === $token ? false : get_transient( $key );

		if ( ! is_array( $saved ) || ! isset( $saved['tasks'], $saved['created_at'] ) || ( $this->clock )() - (int) $saved['created_at'] > self::UNDO_SECONDS ) {
			throw new RestError( 'eorb_undo_expired', __( 'It\'s too late to undo these changes.', 'editorialorbit' ), 410 );
		}
		if ( (int) ( $saved['user_id'] ?? 0 ) !== get_current_user_id() ) {
			throw new RestError( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'editorialorbit' ), 403 );
		}

		delete_transient( $key );

		$restored = array();
		$failed   = array();
		foreach ( (array) $saved['tasks'] as $id => $before ) {
			$task = $this->tasks->get( (int) $id );
			if ( null === $task || ! is_array( $before ) || ! current_user_can( 'eorb_edit_task', (int) $id ) ) {
				$failed[] = self::failure( (int) $id, 'eorb_not_found', __( 'We couldn\'t find this task.', 'editorialorbit' ) );
				continue;
			}

			try {
				$this->restore_one( $task, $before );
			} catch ( RestError $error ) {
				$failed[] = self::failure( (int) $id, $error->error_code(), $error->to_wp_error()->get_error_message() );
				continue;
			}

			$restored[] = (int) $id;
			$this->activity->log( 'task.bulk_undone', 'task', (int) $id, array( 'after' => $before ) );
		}

		return array(
			'restored' => $restored,
			'failed'   => $failed,
		);
	}

	/**
	 * Change several tasks.
	 *
	 * @param int[]                $ids     Task IDs.
	 * @param array<string, mixed> $changes Changes.
	 * @param int                  $count   Tasks in the whole edit (for the log).
	 * @return array{updated: list<int>, failed: list<Failure>, snapshot: array<int, array<string, mixed>>}
	 */
	private function apply_many( array $ids, array $changes, int $count ): array {
		$allowed  = $this->allowed_changes();
		$ignored  = array_diff( array_keys( $changes ), $allowed );
		$changes  = array_intersect_key( $changes, array_flip( $allowed ) );
		$updated  = array();
		$failed   = array();
		$snapshot = array();

		foreach ( $ids as $id ) {
			$task = $this->tasks->get( $id );
			$why  = $this->access_failure( $id, $task );
			if ( null !== $why || null === $task ) {
				$failed[] = $why ?? self::failure( $id, 'eorb_not_found', __( 'We couldn\'t find this task.', 'editorialorbit' ) );
				continue;
			}

			foreach ( $ignored as $key ) {
				if ( 'campaign_id' === $key ) {
					$failed[] = self::failure( $id, 'eorb_module_off', __( 'Campaigns are turned off on this site.', 'editorialorbit' ) );
				} elseif ( 'fields' === $key ) {
					$failed[] = self::failure( $id, 'eorb_module_off', __( 'Custom fields are turned off on this site.', 'editorialorbit' ) );
				}
			}

			$before = array();
			try {
				$this->apply_one( $task, $changes, $before );
			} catch ( RestError $error ) {
				$failed[] = self::failure( $id, $error->error_code(), self::message_for( $error ) );
				if ( array() === $before ) {
					continue;
				}
			}

			if ( array() === $before ) {
				continue;
			}

			$updated[]       = $id;
			$snapshot[ $id ] = $before;
			$this->activity->log(
				'task.bulk_edited',
				'task',
				$id,
				array(
					'before' => $before,
					'after'  => $changes,
					'meta'   => array( 'count' => $count ),
				)
			);
		}

		return array(
			'updated'  => $updated,
			'failed'   => $failed,
			'snapshot' => $snapshot,
		);
	}

	/**
	 * Store an undo snapshot for 30 seconds.
	 *
	 * @param int                              $user_id  Who may undo.
	 * @param array<int, array<string, mixed>> $snapshot Task ID → before.
	 * @return array{token: string|null, expires_at: string|null}
	 */
	private function remember( int $user_id, array $snapshot ): array {
		if ( array() === $snapshot ) {
			return array(
				'token'      => null,
				'expires_at' => null,
			);
		}

		$now   = ( $this->clock )();
		$token = wp_generate_password( 32, false );
		set_transient(
			self::UNDO_PREFIX . md5( $token ),
			array(
				'user_id'    => $user_id,
				'created_at' => $now,
				'tasks'      => $snapshot,
			),
			self::UNDO_SECONDS * 4
		);

		return array(
			'token'      => $token,
			'expires_at' => gmdate( 'Y-m-d\TH:i:s\Z', $now + self::UNDO_SECONDS ),
		);
	}

	/**
	 * Why a task can't be changed at all by this person, or null.
	 *
	 * @param int       $id   Task ID.
	 * @param Task|null $task Task.
	 * @return Failure|null
	 */
	private function access_failure( int $id, ?Task $task ): ?array {
		if ( null === $task || null !== $task->archived_at || ! current_user_can( 'eorb_view_task', $id ) ) {
			return self::failure( $id, 'eorb_not_found', __( 'We couldn\'t find this task.', 'editorialorbit' ) );
		}
		if ( ! current_user_can( 'eorb_edit_task', $id ) ) {
			return self::failure( $id, 'rest_forbidden', __( 'You can\'t edit this task.', 'editorialorbit' ) );
		}

		return null;
	}

	/**
	 * Change one task. `$before` collects what it looked like before, also when a later part
	 * of the change is refused (the earlier parts stay saved and can be undone).
	 *
	 * @param Task                 $task    Task.
	 * @param array<string, mixed> $changes Changes.
	 * @param array<string, mixed> $before  What it looked like before (by reference).
	 * @throws RestError A rule refused the change.
	 */
	private function apply_one( Task $task, array $changes, array &$before ): void {
		// Refuse a task before writing anything when a part can't apply, so a task changes
		// as a whole or not at all.
		$why = isset( $changes['author_id'] ) && is_int( $changes['author_id'] ) ? $this->author_failure( $task, $changes['author_id'] ) : null;
		if ( null === $why && isset( $changes['fields'] ) && is_array( $changes['fields'] ) && array() !== $changes['fields'] ) {
			$values = array();
			$why    = $this->fields_failure( $task, $changes['fields'], $values );
		}
		if ( null === $why && array_key_exists( 'campaign_id', $changes ) ) {
			$why = $this->campaign_failure( $task, $changes['campaign_id'] );
		}
		if ( null !== $why ) {
			throw new RestError( $why['code'], $why['message'], 'rest_forbidden' === $why['code'] ? 403 : 409 );
		}

		$input = array();

		if ( array_key_exists( 'assignee_id', $changes ) && $changes['assignee_id'] !== $task->assignee_id ) {
			$input['assignee_id']  = $changes['assignee_id'];
			$before['assignee_id'] = $task->assignee_id;
		}

		$shift = (int) ( $changes['shift_days'] ?? 0 );
		if ( 0 !== $shift && null !== $task->planned_at ) {
			$moved = strtotime( $task->planned_at . ' UTC' );
			if ( false !== $moved ) {
				$input['planned_at']        = gmdate( 'Y-m-d\TH:i:s\Z', $moved + $shift * DAY_IN_SECONDS );
				$input['confirm_past_date'] = true;
				$before['planned_at']       = $task->planned_at;
			}
		}

		if ( isset( $changes['status'] ) && is_string( $changes['status'] ) && ( $changes['status'] !== $task->status || $task->is_sent_back ) ) {
			$input['status']        = $changes['status'];
			$before['status']       = $task->status;
			$before['is_sent_back'] = $task->is_sent_back;
		}

		if ( array() !== $input ) {
			try {
				$task = $this->service->update( $task, $input );
			} catch ( RestError $error ) {
				$before = array();
				throw $error;
			}
		}

		if ( null !== $this->labels && ( ! empty( $changes['labels_add'] ) || ! empty( $changes['labels_remove'] ) || ! empty( $changes['labels_set'] ) ) ) {
			[ $add, $remove ] = $this->label_changes( $task, $changes );
			$changed          = $this->labels->change( $task, $add, $remove );
			if ( array() !== $changed['added'] ) {
				$before['labels_added'] = $changed['added'];
			}
			if ( array() !== $changed['removed'] ) {
				$before['labels_removed'] = $changed['removed'];
			}
		}

		if ( isset( $changes['author_id'] ) && is_int( $changes['author_id'] ) ) {
			$old = $this->set_author( $task, $changes['author_id'] );
			if ( null !== $old ) {
				$before['author_id'] = $old;
			}
		}

		if ( isset( $changes['fields'] ) && is_array( $changes['fields'] ) && array() !== $changes['fields'] ) {
			$old = $this->set_fields_on( $task, $changes['fields'] );
			if ( array() !== $old ) {
				$before['fields'] = $old;
			}
		}

		$campaigns = $this->campaigns_service();
		if ( array_key_exists( 'campaign_id', $changes ) && null !== $campaigns ) {
			$campaign = is_int( $changes['campaign_id'] ) ? $changes['campaign_id'] : null;
			$before  += $campaigns->save_for_bulk( $task, array( 'campaign_id' => $campaign ) );
		}
	}

	/**
	 * Why a task's campaign can't be set, or null: the campaign must be live and visible to
	 * the person (`eorb_view_campaign`); `null` clears it.
	 *
	 * @param Task  $task        Task.
	 * @param mixed $campaign_id New campaign, or null.
	 * @return Failure|null
	 */
	private function campaign_failure( Task $task, $campaign_id ): ?array {
		$campaigns = $this->campaigns_service();
		if ( null === $campaigns ) {
			return self::failure( $task->id, 'eorb_module_off', __( 'Campaigns are turned off on this site.', 'editorialorbit' ) );
		}
		if ( null !== $campaign_id && ( ! is_int( $campaign_id ) || ! $campaigns->can_use( $campaign_id ) ) ) {
			return self::failure( $task->id, 'eorb_campaign_invalid', __( 'Choose a campaign that exists.', 'editorialorbit' ) );
		}

		return null;
	}

	/**
	 * The terms to add and remove on one task: `labels_set` replaces a type's terms, then
	 * `labels_add` and `labels_remove` apply.
	 *
	 * @param Task                 $task    Task.
	 * @param array<string, mixed> $changes Changes.
	 * @return array{0: array<string, list<string>>, 1: array<string, list<string>>}
	 */
	private function label_changes( Task $task, array $changes ): array {
		$add    = (array) ( $changes['labels_add'] ?? array() );
		$remove = (array) ( $changes['labels_remove'] ?? array() );
		$set    = (array) ( $changes['labels_set'] ?? array() );
		if ( array() === $set || null === $this->labels ) {
			return array( $add, $remove );
		}

		$have = $this->labels->for_tasks( array( $task ) )[ $task->id ] ?? array();
		foreach ( $set as $type => $slugs ) {
			$slugs           = array_values( (array) $slugs );
			$add[ $type ]    = array_values( array_unique( array_merge( (array) ( $add[ $type ] ?? array() ), $slugs ) ) );
			$remove[ $type ] = array_values( array_unique( array_merge( (array) ( $remove[ $type ] ?? array() ), array_diff( $have[ $type ] ?? array(), $slugs ) ) ) );
		}

		return array( $add, $remove );
	}

	/**
	 * Why the linked post's author can't change, or null.
	 *
	 * @param Task $task      Task.
	 * @param int  $author_id New author.
	 * @return Failure|null
	 */
	private function author_failure( Task $task, int $author_id ): ?array {
		$post = null === $task->post_id ? null : get_post( $task->post_id );
		if ( ! $post instanceof WP_Post ) {
			return self::failure( $task->id, 'eorb_no_post', __( 'This task has no post yet, so it has no author to change.', 'editorialorbit' ) );
		}

		$type = get_post_type_object( $post->post_type );
		if ( null === $type || ! current_user_can( 'edit_post', $post->ID ) ) {
			return self::failure( $task->id, 'rest_forbidden', __( 'You can\'t change the author of this post.', 'editorialorbit' ) );
		}
		$others = (string) ( $type->cap->edit_others_posts ?? 'edit_others_posts' );
		if ( get_current_user_id() !== $author_id && ! current_user_can( $others ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the post type's capability.
			return self::failure( $task->id, 'rest_forbidden', __( 'You can\'t give this post to someone else.', 'editorialorbit' ) );
		}
		$writes = (string) ( $type->cap->edit_posts ?? 'edit_posts' );
		if ( ! user_can( $author_id, $writes ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the post type's capability.
			return self::failure( $task->id, 'eorb_author_invalid', __( 'This person can\'t write posts of this type.', 'editorialorbit' ) );
		}

		return null;
	}

	/**
	 * Set the linked post's author; returns the old author, or null when nothing changed.
	 *
	 * @param Task $task      Task.
	 * @param int  $author_id New author.
	 * @throws RestError When the change isn't allowed.
	 */
	private function set_author( Task $task, int $author_id ): ?int {
		$post = get_post( (int) $task->post_id );
		$old  = $post instanceof WP_Post ? (int) $post->post_author : 0;
		if ( $old === $author_id ) {
			return null;
		}

		$result = wp_update_post(
			array(
				'ID'          => (int) $task->post_id,
				'post_author' => $author_id,
			),
			true
		);
		if ( $result instanceof WP_Error ) {
			throw new RestError( 'eorb_author_failed', __( 'The author couldn\'t be changed. Try again.', 'editorialorbit' ), 500 );
		}

		return $old;
	}

	/**
	 * Why custom field values can't be set on a task, or null; `$values` gets the checked values.
	 *
	 * @param Task                 $task   Task.
	 * @param array<string, mixed> $input  Key → value.
	 * @param array<string, mixed> $values Checked values (by reference).
	 * @return Failure|null
	 */
	private function fields_failure( Task $task, array $input, array &$values ): ?array {
		$service = $this->fields_service();
		if ( null === $service ) {
			return self::failure( $task->id, 'eorb_module_off', __( 'Custom fields are turned off on this site.', 'editorialorbit' ) );
		}

		$checked = $service[0]->check( $input, 'task', $task->post_type );
		if ( array() !== $checked['errors'] ) {
			return self::failure( $task->id, 'eorb_field_invalid', (string) reset( $checked['errors'] ) );
		}
		$values = $checked['values'];

		return null;
	}

	/**
	 * Set custom field values through the fields service; returns the old values of the keys
	 * that changed.
	 *
	 * @param Task                 $task  Task.
	 * @param array<string, mixed> $input Key → value.
	 * @return array<string, mixed>
	 * @throws RestError When a field isn't used on this task.
	 */
	private function set_fields_on( Task $task, array $input ): array {
		$values = array();
		$why    = $this->fields_failure( $task, $input, $values );
		$fields = $this->fields_service();
		if ( null !== $why || null === $fields ) {
			throw new RestError( $why['code'] ?? 'eorb_module_off', $why['message'] ?? '', 409 );
		}

		$changes = $fields[1]->save_task( $task, $values );

		return array_map( static fn( array $pair ) => $pair[0], $changes );
	}

	/**
	 * Put one task back.
	 *
	 * @param Task                 $task   Task.
	 * @param array<string, mixed> $before What it looked like before.
	 * @throws RestError A rule refused the change.
	 */
	private function restore_one( Task $task, array $before ): void {
		// Custom fields first: they are post meta kept with revisions, so a revision the post or
		// author change below makes holds the restored values, not the undone ones.
		$fields = $this->fields_service();
		if ( isset( $before['fields'] ) && is_array( $before['fields'] ) && null !== $fields ) {
			$fields[1]->save_task( $task, $before['fields'] );
		}

		$input = array();
		if ( array_key_exists( 'assignee_id', $before ) ) {
			$input['assignee_id'] = $before['assignee_id'];
		}
		if ( array_key_exists( 'planned_at', $before ) ) {
			$input['planned_at']        = Dates::to_iso( is_string( $before['planned_at'] ) ? $before['planned_at'] : null );
			$input['confirm_past_date'] = true;
		}
		if ( isset( $before['status'] ) && is_string( $before['status'] ) && ( $before['status'] !== $task->status || ! empty( $before['is_sent_back'] ) !== $task->is_sent_back ) ) {
			$input['status'] = $before['status'];
		}

		if ( array() !== $input ) {
			$task = $this->service->update( $task, $input );
		}

		if ( null !== $this->labels && ( ! empty( $before['labels_added'] ) || ! empty( $before['labels_removed'] ) ) ) {
			$this->labels->change( $task, (array) ( $before['labels_removed'] ?? array() ), (array) ( $before['labels_added'] ?? array() ) );
		}

		if ( isset( $before['author_id'] ) && null !== $task->post_id ) {
			wp_update_post(
				array(
					'ID'          => $task->post_id,
					'post_author' => (int) $before['author_id'],
				)
			);
		}

		$campaigns = $this->campaigns_service();
		$change    = array();
		if ( array_key_exists( 'campaign_id', $before ) ) {
			$change['campaign_id'] = is_numeric( $before['campaign_id'] ) && (int) $before['campaign_id'] > 0 ? (int) $before['campaign_id'] : null;
		}
		if ( isset( $before['linked_campaign_ids'] ) && is_array( $before['linked_campaign_ids'] ) ) {
			$change['linked_campaign_ids'] = array_values( array_map( 'intval', $before['linked_campaign_ids'] ) );
		}
		if ( array() !== $change && null !== $campaigns ) {
			$campaigns->save_for_bulk( $task, $change );
		}
	}

	/**
	 * Why a change would be refused for one task (preview), or null.
	 *
	 * @param Task                 $task    Task.
	 * @param array<string, mixed> $changes Changes.
	 * @return Failure|null
	 */
	private function would_fail( Task $task, array $changes ): ?array {
		$published = StatusRegistry::PUBLISHED === $task->status;
		$status    = isset( $changes['status'] ) && is_string( $changes['status'] ) ? $changes['status'] : null;

		if ( $published && ( ( null !== $status && $status !== $task->status ) || ( ! empty( $changes['shift_days'] ) && null !== $task->planned_at ) ) ) {
			return self::failure( $task->id, 'eorb_published_locked', __( 'This task is published. Its status, date and type can\'t change here.', 'editorialorbit' ) );
		}

		if ( null !== $status && $status !== $task->status ) {
			if ( null === $task->post_id && in_array( $status, array_merge( self::PUBLISH_STATUSES, array( StatusRegistry::IN_REVIEW ) ), true ) ) {
				return self::failure( $task->id, 'eorb_transition_invalid', __( 'Link or create a post before moving this task past Draft.', 'editorialorbit' ) );
			}
			if ( in_array( $status, self::PUBLISH_STATUSES, true ) ) {
				if ( StatusRegistry::SCHEDULED === $status && ( null === $task->planned_at || $task->planned_at <= Dates::now_utc() ) ) {
					return self::failure( $task->id, 'eorb_transition_invalid', __( 'Set a publish date in the future to schedule this task.', 'editorialorbit' ) );
				}
				$gate = null === $this->gate ? null : ( $this->gate )( $task );
				if ( null !== $gate ) {
					return self::failure( $task->id, $gate['code'], $gate['message'] );
				}
			}
		}

		if ( isset( $changes['author_id'] ) && is_int( $changes['author_id'] ) ) {
			$why = $this->author_failure( $task, $changes['author_id'] );
			if ( null !== $why ) {
				return $why;
			}
		}

		if ( isset( $changes['fields'] ) && is_array( $changes['fields'] ) && array() !== $changes['fields'] ) {
			$values = array();
			$why    = $this->fields_failure( $task, $changes['fields'], $values );
			if ( null !== $why ) {
				return $why;
			}
		}

		if ( array_key_exists( 'campaign_id', $changes ) ) {
			return $this->campaign_failure( $task, $changes['campaign_id'] );
		}

		return null;
	}

	/**
	 * Whether the change would change anything on a task (preview).
	 *
	 * @param Task                 $task    Task.
	 * @param array<string, mixed> $changes Changes.
	 */
	private function would_change( Task $task, array $changes ): bool {
		if ( array_key_exists( 'assignee_id', $changes ) && $changes['assignee_id'] !== $task->assignee_id ) {
			return true;
		}
		if ( ! empty( $changes['shift_days'] ) && null !== $task->planned_at ) {
			return true;
		}
		if ( isset( $changes['status'] ) && ( $changes['status'] !== $task->status || $task->is_sent_back ) ) {
			return true;
		}
		if ( null !== $this->labels && ( ! empty( $changes['labels_add'] ) || ! empty( $changes['labels_remove'] ) || ! empty( $changes['labels_set'] ) ) ) {
			$have             = $this->labels->for_tasks( array( $task ) )[ $task->id ] ?? array();
			[ $add, $remove ] = $this->label_changes( $task, $changes );
			foreach ( $add as $type => $slugs ) {
				if ( array() !== array_diff( (array) $slugs, $have[ $type ] ?? array() ) ) {
					return true;
				}
			}
			foreach ( $remove as $type => $slugs ) {
				if ( array() !== array_intersect( (array) $slugs, $have[ $type ] ?? array() ) ) {
					return true;
				}
			}
		}
		if ( isset( $changes['author_id'] ) && null !== $task->post_id ) {
			$post = get_post( $task->post_id );
			if ( $post instanceof WP_Post && (int) $post->post_author !== $changes['author_id'] ) {
				return true;
			}
		}
		$fields = $this->fields_service();
		if ( ! empty( $changes['fields'] ) && is_array( $changes['fields'] ) && null !== $fields ) {
			$checked = $fields[0]->check( $changes['fields'], 'task', $task->post_type );
			$current = $fields[0]->values_for( 'task', $task->id, $task->post_type, $task->post_id );
			foreach ( $checked['values'] as $key => $value ) {
				if ( ( $current[ $key ] ?? null ) !== $value ) {
					return true;
				}
			}
		}
		if ( array_key_exists( 'campaign_id', $changes ) && $changes['campaign_id'] !== $task->campaign_id ) {
			return true;
		}

		return false;
	}

	/**
	 * The plain message of a refusal; the approval check reads "Needs approval before publishing".
	 *
	 * @param RestError $error Refusal.
	 */
	private static function message_for( RestError $error ): string {
		$message = $error->to_wp_error()->get_error_message();
		if ( 'eorb_publish_gate' === $error->error_code() && '' === $message ) {
			return __( 'Needs approval before publishing', 'editorialorbit' );
		}

		return $message;
	}

	/**
	 * The job scheduler, or null.
	 */
	private function scheduler(): ?JobScheduler {
		return null === $this->jobs ? null : ( $this->jobs )();
	}

	/**
	 * Queue a job's next batch.
	 *
	 * @param string $job_id Job ID.
	 */
	private function schedule( string $job_id ): void {
		$this->scheduler()?->schedule_single( time(), self::JOB, array( 'job_id' => $job_id ), 'plan', false );
	}

	/**
	 * A stored job, or null.
	 *
	 * @param string $job_id Job ID.
	 * @return Job|null
	 */
	private function load_job( string $job_id ): ?array {
		if ( 1 !== preg_match( '/^[A-Za-z0-9]{20}$/', $job_id ) ) {
			return null;
		}
		$job = get_transient( self::JOB_PREFIX . $job_id );

		return is_array( $job ) && isset( $job['id'], $job['user_id'], $job['ids'] ) ? $job : null; // @phpstan-ignore return.type
	}

	/**
	 * Store a job for a day.
	 *
	 * @param array<string, mixed> $job Job.
	 */
	private function save_job( array $job ): void {
		set_transient( self::JOB_PREFIX . $job['id'], $job, DAY_IN_SECONDS );
	}

	/**
	 * The public shape of a job.
	 *
	 * @param array<string, mixed> $job Job.
	 * @return array<string, mixed>
	 */
	private static function job_shape( array $job ): array {
		return array(
			'job_id'          => $job['id'],
			'status'          => $job['status'],
			'total'           => count( (array) $job['ids'] ),
			'done'            => min( (int) $job['cursor'], count( (array) $job['ids'] ) ),
			'updated'         => $job['updated'],
			'failed'          => $job['failed'],
			'undo_token'      => $job['undo_token'],
			'undo_expires_at' => $job['undo_expires_at'],
		);
	}

	/**
	 * Positive, unique task IDs in order.
	 *
	 * @param array<int|string, mixed> $ids IDs.
	 * @return list<int>
	 */
	private static function unique_ids( array $ids ): array {
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
	}

	/**
	 * One `failed` entry.
	 *
	 * @param int    $id      Task ID.
	 * @param string $code    Error code.
	 * @param string $message Why, in plain words.
	 * @return Failure
	 */
	private static function failure( int $id, string $code, string $message ): array {
		return array(
			'id'      => $id,
			'code'    => $code,
			'message' => $message,
		);
	}
}
