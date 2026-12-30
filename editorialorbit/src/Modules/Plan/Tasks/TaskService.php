<?php
/**
 * Task rules: create, update, archive, status moves (EO-PLAN-008, Plan rules 2–6, 10).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Tasks;

use DateTimeImmutable;
use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Locale\LocaleDefaults;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Statuses\PostContentLock;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Core\Statuses\TaskStatusMover;
use EditorialOrbit\Support\Dates;
use WP_Post;
use WP_User;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

/**
 * Every write validates first, so a refused request stores nothing. Status moves go through
 * TaskStatusSync. With the Workflows module off (EO-CORE-002), a
 * status change by hand may go to Draft, In review or a custom status (Approved needs
 * `eorb_approve`); Scheduled and Published need `eorb_publish` and go straight to the post.
 * With Workflows on, set_transitioner() hands status changes to
 * `WorkflowService::transition()`, which takes them through the approval check (Plan rule 4).
 */
class TaskService implements TaskStatusMover {

	public const TITLE_MAX = 200;

	/**
	 * Fields `PATCH /tasks/{id}` may change.
	 *
	 * @var list<string>
	 */
	public const PATCHABLE = array( 'title', 'planned_at', 'planned_all_day', 'due_at', 'assignee_id', 'status', 'post_type', 'locale', 'translation_group', 'confirm_past_date', 'expected_updated_at' );

	/**
	 * Storage.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Status list.
	 *
	 * @var StatusRegistry
	 */
	private StatusRegistry $statuses;

	/**
	 * Status sync.
	 *
	 * @var TaskStatusSync
	 */
	private TaskStatusSync $sync;

	/**
	 * Post link.
	 *
	 * @var PostLinker
	 */
	private PostLinker $linker;

	/**
	 * Activity log.
	 *
	 * @var ActivityLogger
	 */
	private ActivityLogger $activity;

	/**
	 * The workflow's status transition (`WorkflowService::transition()`, M1-T31), set by the
	 * Workflows module when it loads. Null when Workflows is off.
	 *
	 * @var (callable(Task, string, string): Task)|null
	 */
	private $transitioner = null;

	/**
	 * The approval check for moving a Scheduled task (EO-PLAN-003, EO-WF-006), set by the
	 * Workflows module. It returns `[]` when the task may stay Scheduled, `['no_publish_cap']`
	 * when only the person's publish right is missing (the date still moves and the task
	 * leaves Scheduled), and throws `403 eorb_publish_gate` for any other reason.
	 *
	 * @var (callable(Task): list<string>)|null
	 */
	private $reschedule_check = null;

	/**
	 * Why the last update took a Scheduled task out of Scheduled, for the response.
	 *
	 * @var array{code: string, reasons: list<string>, message: string}|null
	 */
	private ?array $refusal = null;

	/**
	 * Build the service.
	 *
	 * @param TaskRepository $tasks    Storage.
	 * @param StatusRegistry $statuses Status list.
	 * @param TaskStatusSync $sync     Status sync.
	 * @param PostLinker     $linker   Post link.
	 * @param ActivityLogger $activity Activity log.
	 */
	public function __construct( TaskRepository $tasks, StatusRegistry $statuses, TaskStatusSync $sync, PostLinker $linker, ActivityLogger $activity ) {
		$this->tasks    = $tasks;
		$this->statuses = $statuses;
		$this->sync     = $sync;
		$this->linker   = $linker;
		$this->activity = $activity;
	}

	/**
	 * Route status changes through the workflow (`WorkflowService::transition()`): it starts,
	 * submits, approves and resets steps, and takes Scheduled and Published through the
	 * publish gate. Without it (Workflows off), Scheduled and Published go straight to the
	 * post for anyone who can publish (publish_directly()).
	 *
	 * @param (callable(Task, string, string): Task)|null $transitioner The transition.
	 */
	public function set_transitioner( ?callable $transitioner ): void {
		$this->transitioner = $transitioner;
	}

	/**
	 * Run the approval check when a Scheduled task gets a new date (see `$reschedule_check`).
	 *
	 * @param (callable(Task): list<string>)|null $check The check.
	 */
	public function set_reschedule_check( ?callable $check ): void {
		$this->reschedule_check = $check;
	}

	/**
	 * The refusal of the last update, once: `{code, reasons, message}` when a Scheduled task
	 * was moved by someone the approval check doesn't let keep it Scheduled.
	 *
	 * @return array{code: string, reasons: list<string>, message: string}|null
	 */
	public function take_refusal(): ?array {
		$refusal       = $this->refusal;
		$this->refusal = null;

		return $refusal;
	}

	/**
	 * Create a task, with a linked draft post unless `create_post` is false (EO-PLAN-008).
	 *
	 * @param array<string, mixed> $input `title`, `post_type`, `status`, `planned_at`, `planned_all_day`, `due_at`, `assignee_id`, `create_post`, `locale`, `translation_group`.
	 * @throws RestError `400 rest_invalid_param`, `400 eorb_invalid_locale`, `400 eorb_invalid_translation_group`.
	 */
	public function create( array $input ): Task {
		$errors = array();

		$title = $this->valid_title( $input['title'] ?? null, $errors );

		$post_type = isset( $input['post_type'] ) && is_string( $input['post_type'] ) && '' !== $input['post_type'] ? $input['post_type'] : 'post';
		if ( ! $this->linker->takes_tasks( $post_type ) ) {
			$errors['post_type'] = __( 'Choose a type of content that goes through approval.', 'editorialorbit' );
		}

		$status = isset( $input['status'] ) && is_string( $input['status'] ) && '' !== $input['status'] ? $input['status'] : StatusRegistry::DRAFT;
		if ( ! $this->statuses->is_selectable( $status ) || ! $this->statuses->is_before_review( $status ) ) {
			$errors['status'] = __( 'A new task starts in Draft or a custom status before In review.', 'editorialorbit' );
		}

		$planned_at = $this->valid_date( $input, 'planned_at', $errors );
		$due_at     = $this->valid_date( $input, 'due_at', $errors );
		$assignee   = $this->valid_assignee( $input, $errors );

		if ( array() !== $errors ) {
			self::fail_invalid( $errors );
		}

		// R54d: no locale means the site's locale (TaskRepository::insert()).
		$locale = isset( $input['locale'] ) && '' !== $input['locale'] ? LocaleDefaults::valid_locale( $input['locale'] ) : null;
		$group  = LocaleDefaults::valid_translation_group( $input['translation_group'] ?? null );

		$source = ActivityLogger::detect_source();
		$id     = $this->tasks->insert(
			array(
				'post_type'         => $post_type,
				'title'             => $title,
				'status'            => $status,
				'assignee_id'       => $assignee,
				'created_by'        => get_current_user_id(),
				'planned_at'        => $planned_at,
				'planned_all_day'   => ! empty( $input['planned_all_day'] ) ? 1 : 0,
				'due_at'            => $due_at,
				'origin'            => in_array( $source, array( 'rest', 'agent' ), true ) ? $source : 'ui',
				'locale'            => $locale,
				'translation_group' => $group,
			)
		);

		$task = $this->require_task( $id );

		$this->activity->log(
			'task.created',
			'task',
			$task->id,
			array(
				'after' => array(
					'title'     => $task->title,
					'status'    => $task->status,
					'post_type' => $task->post_type,
				),
			)
		);

		/**
		 * Fires after a task is created.
		 *
		 * @param Task   $task   The task.
		 * @param string $source Where it came from (`ui`, `rest`, `editor`, `import`, …).
		 */
		do_action( 'eorb_task_created', $task, $source );

		if ( ! array_key_exists( 'create_post', $input ) || ! empty( $input['create_post'] ) ) {
			$task = $this->linker->create_post( $task );
		}

		return $task;
	}

	/**
	 * Change a task (`PATCH /tasks/{id}`). Only the keys present in `$input` change.
	 *
	 * @param Task                 $task  Task.
	 * @param array<string, mixed> $input Changes (see PATCHABLE).
	 * @throws RestError `409 eorb_conflict` (stale `expected_updated_at`).
	 * @throws RestError `400 rest_invalid_param`, `400 eorb_invalid_locale`, `400 eorb_invalid_translation_group`; and the refusals of check_locks().
	 */
	public function update( Task $task, array $input ): Task {
		$expected = null;
		if ( array_key_exists( 'expected_updated_at', $input ) && null !== $input['expected_updated_at'] ) {
			$expected = is_string( $input['expected_updated_at'] ) ? Dates::to_utc( $input['expected_updated_at'] ) : null;
			if ( $expected !== $task->updated_at ) {
				self::fail_conflict( $task->updated_at );
			}
		}

		$errors  = array();
		$columns = array();

		if ( array_key_exists( 'title', $input ) ) {
			$columns['title'] = $this->valid_title( $input['title'], $errors );
		}
		if ( array_key_exists( 'planned_at', $input ) ) {
			$columns['planned_at'] = $this->valid_date( $input, 'planned_at', $errors );
		}
		if ( array_key_exists( 'planned_all_day', $input ) ) {
			$columns['planned_all_day'] = ! empty( $input['planned_all_day'] ) ? 1 : 0;
		}
		if ( array_key_exists( 'due_at', $input ) ) {
			$columns['due_at'] = $this->valid_date( $input, 'due_at', $errors );
		}
		if ( array_key_exists( 'assignee_id', $input ) ) {
			$columns['assignee_id'] = $this->valid_assignee( $input, $errors );
		}
		if ( array_key_exists( 'post_type', $input ) ) {
			$type = is_string( $input['post_type'] ) ? $input['post_type'] : '';
			if ( ! $this->linker->takes_tasks( $type ) ) {
				$errors['post_type'] = __( 'Choose a type of content that goes through approval.', 'editorialorbit' );
			}
			$columns['post_type'] = $type;
		}

		$status = null;
		if ( array_key_exists( 'status', $input ) && null !== $input['status'] ) {
			$status = is_string( $input['status'] ) ? $input['status'] : '';
			if ( ! $this->statuses->is_selectable( $status ) ) {
				$errors['status'] = StatusRegistry::NEEDS_CHANGES === $status
					? __( 'Needs changes is set only by Ask for changes.', 'editorialorbit' )
					: __( 'Choose one of the statuses.', 'editorialorbit' );
			}
		}

		if ( array() !== $errors ) {
			self::fail_invalid( $errors );
		}

		// R54d: data only. An unchanged group isn't checked again (its first task may be archived).
		if ( array_key_exists( 'locale', $input ) ) {
			$columns['locale'] = LocaleDefaults::valid_locale( $input['locale'] );
		}
		if ( array_key_exists( 'translation_group', $input ) ) {
			$same = null === $input['translation_group']
				? null === $task->translation_group
				: is_numeric( $input['translation_group'] ) && (int) $input['translation_group'] === $task->translation_group;

			$columns['translation_group'] = $same ? $task->translation_group : LocaleDefaults::valid_translation_group( $input['translation_group'] );
		}

		// Keep only real changes.
		$columns = array_filter(
			$columns,
			static function ( $value, string $column ) use ( $task ): bool {
				$current = $task->{$column};
				if ( is_bool( $current ) ) {
					$current = $current ? 1 : 0;
				}
				return $value !== $current;
			},
			ARRAY_FILTER_USE_BOTH
		);
		if ( $status === $task->status && ! $task->is_sent_back ) {
			$status = null;
		}

		$this->refusal = null;
		$this->check_locks( $task, $columns, $status, ! empty( $input['confirm_past_date'] ) );
		$unschedule = null === $status && null !== $this->refusal;

		if ( array() !== $columns ) {
			if ( null === $expected ) {
				$this->tasks->update( $task->id, $columns );
			} elseif ( ! $this->tasks->update_if_unchanged( $task->id, $columns, $expected ) ) {
				// Another write from the same version landed between the check above and now.
				self::fail_conflict( $this->tasks->get( $task->id )?->updated_at );
			}
			$updated = $this->require_task( $task->id );
			$this->after_columns( $task, $updated, $columns );
			$task = $updated;
		}

		// Moved by someone who can't publish: the date moved with the post; it leaves Scheduled
		// with its approval kept (TC-PLAN-003d).
		if ( $unschedule && StatusRegistry::SCHEDULED === $task->status && null !== $this->transitioner ) {
			$task = ( $this->transitioner )( $task, StatusRegistry::APPROVED, ActivityLogger::detect_source() );
		}

		if ( null !== $status ) {
			if ( null !== $this->transitioner ) {
				$task = ( $this->transitioner )( $task, $status, ActivityLogger::detect_source() );
			} elseif ( in_array( $status, array( StatusRegistry::SCHEDULED, StatusRegistry::PUBLISHED ), true ) ) {
				$task = $this->publish_directly( $task, $status, ActivityLogger::detect_source() );
			} else {
				$task = $this->sync->write_status( $task, $status, ActivityLogger::detect_source() );
			}
		}

		return $task;
	}

	/**
	 * `409 eorb_conflict`: the task changed since the version the person edited.
	 *
	 * @param string|null $updated_at The task's current `updated_at`.
	 * @throws RestError Always.
	 */
	private static function fail_conflict( ?string $updated_at ): never {
		throw new RestError( 'eorb_conflict', __( 'Someone else changed this task. Reload to see their changes.', 'editorialorbit' ), 409, array( 'updated_at' => Dates::to_iso( $updated_at ) ) );
	}

	/**
	 * Schedule or publish the linked post with the Workflows module off (SCR-WF-03, SCR-WF-10
	 * "Module off"): there is no approval check, so the post's date is set (the planned date
	 * when scheduling, else now or its past date) and the status goes to the post. check_locks()
	 * has already checked the linked post, the publish right and the future date.
	 *
	 * @param Task   $task   Task.
	 * @param string $to     `scheduled` or `published`.
	 * @param string $source Where the change came from.
	 * @throws RestError `403 rest_forbidden` when the person can't publish this post.
	 */
	private function publish_directly( Task $task, string $to, string $source ): Task {
		$post = null === $task->post_id ? null : get_post( $task->post_id );
		if ( ! $post instanceof WP_Post || ! current_user_can( 'publish_post', $post->ID ) ) {
			throw new RestError( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'editorialorbit' ), 403 );
		}

		$scheduled = StatusRegistry::SCHEDULED === $to;
		$gmt       = $scheduled ? (string) $task->planned_at : ( '0000-00-00 00:00:00' !== $post->post_date_gmt && $post->post_date_gmt <= Dates::now_utc() ? $post->post_date_gmt : Dates::now_utc() );
		PostContentLock::update(
			array(
				'ID'            => $post->ID,
				'post_date'     => get_date_from_gmt( $gmt ),
				'post_date_gmt' => $gmt,
				'edit_date'     => true,
			)
		);
		if ( $scheduled ) {
			$this->tasks->update( $task->id, array( 'scheduled_by' => get_current_user_id() ) );
		}

		return $this->sync->write_status( $this->require_task( $task->id ), $to, $source );
	}

	/**
	 * Archive a task (`DELETE /tasks/{id}`): it leaves every view; the post stays.
	 *
	 * @param Task   $task   Task.
	 * @param string $reason Optional reason.
	 */
	public function archive( Task $task, string $reason ): Task {
		if ( $task->is_archived() ) {
			return $task;
		}

		$this->tasks->update(
			$task->id,
			array(
				'archived_at'     => Dates::now_utc(),
				'archived_reason' => '' === $reason ? null : $reason,
			)
		);
		$archived = $this->require_task( $task->id );

		$this->activity->log(
			'task.archived',
			'task',
			$task->id,
			array( 'meta' => '' === $reason ? null : array( 'reason' => $reason ) )
		);

		/**
		 * Fires after a task is archived.
		 *
		 * @param Task   $task   The task.
		 * @param string $reason Reason ('' when none).
		 */
		do_action( 'eorb_task_archived', $archived, $reason );

		return $archived;
	}

	/**
	 * Who may archive: `eorb_edit_all_tasks`, or the task's creator while it is still in Draft
	 * or a custom status before In review.
	 *
	 * @param Task $task    Task.
	 * @param int  $user_id User.
	 */
	public function can_archive( Task $task, int $user_id ): bool {
		if ( user_can( $user_id, 'eorb_edit_all_tasks' ) ) {
			return true;
		}

		return $task->created_by === $user_id && $this->statuses->is_before_review( $task->status );
	}

	/**
	 * TaskStatusMover: move a task off a deleted status, with the task hooks.
	 *
	 * @param int    $task_id Task ID.
	 * @param string $from    Current status.
	 * @param string $to      New status.
	 * @param string $why     Why.
	 */
	public function move_status( int $task_id, string $from, string $to, string $why ): void {
		$this->tasks->forget( $task_id );
		$task = $this->tasks->get( $task_id );

		if ( null !== $task && $task->status === $from ) {
			$this->sync->write_status( $task, $to, ActivityLogger::detect_source(), true, $why );
		}
	}

	/**
	 * Refuse changes the task's state doesn't allow.
	 *
	 * @param Task                           $task    Task.
	 * @param array<string, string|int|null> $columns Column changes.
	 * @param string|null                    $status  New status.
	 * @param bool                           $confirm Whether a past date was confirmed.
	 * @throws RestError `409 eorb_published_locked`.
	 * @throws RestError `403 rest_forbidden` (post type of a post the user can't edit; Approved without `eorb_approve`).
	 * @throws RestError `409 eorb_transition_invalid` (Plan rules 4 and 5, clearing a scheduled date).
	 * @throws RestError `403 eorb_no_publish_cap` (Workflows off: moving a scheduled task, or scheduling and publishing without `eorb_publish`); `403 eorb_publish_gate` (approval check).
	 * @throws RestError `409 eorb_confirm_required` / `400 rest_invalid_param` (past dates).
	 */
	private function check_locks( Task $task, array $columns, ?string $status, bool $confirm ): void {
		$published = StatusRegistry::PUBLISHED === $task->status;
		$scheduled = StatusRegistry::SCHEDULED === $task->status;

		if ( $published && ( null !== $status || array_key_exists( 'planned_at', $columns ) || array_key_exists( 'post_type', $columns ) ) ) {
			throw new RestError( 'eorb_published_locked', __( 'This task is published. Its status, date and type can\'t change here.', 'editorialorbit' ), 409 );
		}

		if ( array_key_exists( 'post_type', $columns ) && null !== $task->post_id ) {
			$post = get_post( $task->post_id );
			if ( $post instanceof WP_Post && ! current_user_can( 'edit_post', $post->ID ) ) {
				throw new RestError( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'editorialorbit' ), 403 );
			}
		}

		if ( array_key_exists( 'planned_at', $columns ) ) {
			$planned = $columns['planned_at'];
			if ( $scheduled && null === $planned ) {
				self::fail_transition( __( 'A scheduled task keeps its date. Unschedule it first.', 'editorialorbit' ) );
			}
			if ( $scheduled && null === $this->reschedule_check && ! current_user_can( 'eorb_publish' ) ) {
				throw new RestError( 'eorb_no_publish_cap', __( 'Only people who can publish can move a scheduled task.', 'editorialorbit' ), 403 );
			}
			if ( is_string( $planned ) && $this->is_past( $planned, (bool) ( $columns['planned_all_day'] ?? $task->planned_all_day ) ) ) {
				if ( $scheduled ) {
					self::fail_invalid( array( 'planned_at' => __( 'A scheduled task needs a date in the future.', 'editorialorbit' ) ) );
				}
				if ( ! $confirm ) {
					throw new RestError( 'eorb_confirm_required', __( 'Set a date in the past?', 'editorialorbit' ), 409, array( 'field' => 'planned_at' ) );
				}
			}
			// Re-run the approval check on a reschedule (EO-PLAN-003 AC2, TC-PLAN-003d/e).
			if ( $scheduled && null === $status && null !== $this->reschedule_check ) {
				$reasons = ( $this->reschedule_check )( $task );
				if ( array() !== $reasons ) {
					$this->refusal = array(
						'code'    => 'eorb_publish_gate',
						'reasons' => $reasons,
						'message' => __( 'Needs approval before publishing', 'editorialorbit' ),
					);
				}
			}
		}

		if ( null === $status ) {
			return;
		}

		/**
		 * Filters what a task still needs before its status can change, such as the brief a
		 * post type asks for first (EO-BRF-005). Items are `{type, key, label, message?}`; any
		 * item refuses the change with `409 eorb_transition_invalid` and the first message.
		 *
		 * @param array  $missing What is missing (empty).
		 * @param Task   $task    The task before the change.
		 * @param string $status  The new status.
		 */
		$missing = apply_filters( 'eorb_status_change_missing', array(), $task, $status );
		if ( is_array( $missing ) && array() !== $missing ) {
			$items = array_values( array_filter( $missing, 'is_array' ) );
			$first = $items[0] ?? array();
			self::fail_transition(
				isset( $first['message'] ) && is_string( $first['message'] ) ? $first['message'] : __( 'Fill in what\'s missing first.', 'editorialorbit' ),
				array_map( static fn( array $item ): array => array_diff_key( $item, array( 'message' => true ) ), $items )
			);
		}

		if ( null === $this->transitioner && in_array( $status, array( StatusRegistry::SCHEDULED, StatusRegistry::PUBLISHED ), true ) ) {
			// Workflows off: no approval check, but publishing still needs the right (SCR-WF-03).
			if ( ! current_user_can( 'eorb_publish' ) ) {
				throw new RestError( 'eorb_no_publish_cap', __( 'You don\'t have permission to publish.', 'editorialorbit' ), 403, array( 'reasons' => array( 'no_publish_cap' ) ) );
			}
			$planned = array_key_exists( 'planned_at', $columns ) ? $columns['planned_at'] : $task->planned_at;
			if ( StatusRegistry::SCHEDULED === $status && ( ! is_string( $planned ) || $planned <= Dates::now_utc() ) ) {
				self::fail_transition(
					__( 'Set a publish date in the future to schedule this task.', 'editorialorbit' ),
					array(
						array(
							'type'  => 'field',
							'key'   => 'planned_at',
							'label' => __( 'Publish date', 'editorialorbit' ),
						),
					)
				);
			}
		}

		if ( StatusRegistry::APPROVED === $status && ! current_user_can( 'eorb_approve' ) ) {
			throw new RestError( 'rest_forbidden', __( 'Only approvers can approve a task.', 'editorialorbit' ), 403 );
		}

		if ( null === $task->post_id && ! $this->statuses->is_before_review( $status ) ) {
			self::fail_transition(
				__( 'Link or create a post before moving this task past Draft.', 'editorialorbit' ),
				array(
					array(
						'type'  => 'post',
						'key'   => 'post',
						'label' => __( 'Linked post', 'editorialorbit' ),
					),
				)
			);
		}
	}

	/**
	 * After the columns are written: move a scheduled post's date, change a linked post's
	 * type, log and announce.
	 *
	 * @param Task                           $before  Task before.
	 * @param Task                           $after   Task after.
	 * @param array<string, string|int|null> $columns Column changes.
	 */
	private function after_columns( Task $before, Task $after, array $columns ): void {
		if ( null !== $after->post_id && array_key_exists( 'post_type', $columns ) ) {
			set_post_type( $after->post_id, $after->post_type ); // @phpstan-ignore argument.type
		}

		if ( null !== $after->post_id && StatusRegistry::SCHEDULED === $after->status && is_string( $after->planned_at ) && array_key_exists( 'planned_at', $columns ) ) {
			PostContentLock::update(
				array(
					'ID'            => $after->post_id,
					'post_date'     => get_date_from_gmt( $after->planned_at ),
					'post_date_gmt' => $after->planned_at,
					'edit_date'     => true,
				)
			);
		}

		$changes = array();
		foreach ( array_keys( $columns ) as $column ) {
			$changes[ $column ] = array( $before->{$column}, $after->{$column} );
		}

		$groups = array(
			'task.rescheduled' => array( 'planned_at', 'planned_all_day', 'due_at' ),
			'task.assigned'    => array( 'assignee_id' ),
			'task.updated'     => array( 'title', 'post_type', 'locale', 'translation_group' ),
		);
		foreach ( $groups as $action => $keys ) {
			$part = array_intersect_key( $changes, array_flip( $keys ) );
			if ( array() === $part ) {
				continue;
			}
			$this->activity->log(
				$action,
				'task',
				$after->id,
				array(
					'before' => array_map( static fn( array $pair ) => $pair[0], $part ),
					'after'  => array_map( static fn( array $pair ) => $pair[1], $part ),
				)
			);
		}

		/**
		 * Fires after a task's fields change (status changes fire `eorb_task_status_changed`).
		 *
		 * @param Task   $task    The task, after the change.
		 * @param array  $changes Field => [old, new].
		 * @param string $source  Where the change came from.
		 */
		do_action( 'eorb_task_updated', $after, $changes, ActivityLogger::detect_source() );
	}

	/**
	 * Whether a UTC date is in the past (all-day: before today in the site time zone).
	 *
	 * @param string $utc     UTC database date.
	 * @param bool   $all_day Whether the date has no time.
	 */
	private function is_past( string $utc, bool $all_day ): bool {
		if ( ! $all_day ) {
			return $utc < Dates::now_utc();
		}

		$local = get_date_from_gmt( $utc, 'Y-m-d' );
		$today = ( new DateTimeImmutable( 'now', wp_timezone() ) )->format( 'Y-m-d' );

		return $local < $today;
	}

	/**
	 * A title of 1–200 characters.
	 *
	 * @param mixed                 $value  Raw title.
	 * @param array<string, string> $errors Errors so far.
	 */
	private function valid_title( $value, array &$errors ): string {
		$title = is_string( $value ) ? trim( sanitize_text_field( $value ) ) : '';

		if ( '' === $title || mb_strlen( $title ) > self::TITLE_MAX ) {
			$errors['title'] = __( 'Add a title of 1 to 200 characters.', 'editorialorbit' );
		}

		return $title;
	}

	/**
	 * A date field: null clears it, a string must parse.
	 *
	 * @param array<string, mixed>  $input  Input.
	 * @param string                $key    Field.
	 * @param array<string, string> $errors Errors so far.
	 */
	private function valid_date( array $input, string $key, array &$errors ): ?string {
		$value = $input[ $key ] ?? null;
		if ( null === $value || '' === $value ) {
			return null;
		}

		$utc = is_string( $value ) ? Dates::to_utc( $value ) : null;
		if ( null === $utc ) {
			$errors[ $key ] = __( 'Use a date like 2026-11-12T09:00:00Z.', 'editorialorbit' );
		}

		return $utc;
	}

	/**
	 * An assignee who can view the Plan, or null.
	 *
	 * @param array<string, mixed>  $input  Input.
	 * @param array<string, string> $errors Errors so far.
	 */
	private function valid_assignee( array $input, array &$errors ): ?int {
		$value = $input['assignee_id'] ?? null;
		if ( null === $value || 0 === $value || '' === $value || '0' === $value ) {
			return null;
		}

		$user = is_numeric( $value ) ? get_userdata( (int) $value ) : false;
		if ( ! $user instanceof WP_User || ! user_can( $user, 'eorb_view_plan' ) ) {
			$errors['assignee_id'] = __( 'Choose someone who can see the Plan.', 'editorialorbit' );
			return null;
		}

		return $user->ID;
	}

	/**
	 * Read a task that must exist.
	 *
	 * @param int $id Task ID.
	 * @throws RestError `404 eorb_not_found`.
	 */
	private function require_task( int $id ): Task {
		$task = $this->tasks->get( $id );
		if ( null === $task ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that.', 'editorialorbit' ), 404 );
		}

		return $task;
	}

	/**
	 * `409 eorb_transition_invalid`.
	 *
	 * @param string                           $message Message.
	 * @param array<int, array<string, mixed>> $missing What is missing.
	 * @throws RestError Always.
	 */
	private static function fail_transition( string $message, array $missing = array() ): never {
		throw new RestError( 'eorb_transition_invalid', $message, 409, array( 'missing' => $missing ) );
	}

	/**
	 * A `400 rest_invalid_param` error.
	 *
	 * @param array<string, string> $params Field => message.
	 * @throws RestError Always.
	 */
	private static function fail_invalid( array $params ): never {
		throw new RestError(
			'rest_invalid_param',
			/* translators: %s: comma-separated field names. */
			sprintf( __( 'Invalid parameter(s): %s', 'editorialorbit' ), implode( ', ', array_keys( $params ) ) ),
			400,
			array( 'params' => $params )
		);
	}
}
