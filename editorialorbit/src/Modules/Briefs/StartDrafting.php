<?php
/**
 * "Start drafting" from a brief (`POST /tasks/{id}/brief/start-drafting`, EO-BRF-004).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Briefs;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Capabilities\MetaCaps;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Modules\Plan\Tasks\PostLinker;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

/**
 * The handoff from brief to draft: the status stays Draft (R51a), the brief version is
 * recorded (`eorb_tasks.brief_version_at_draft`, which also starts "Updated since you
 * started", EO-BRF-007), a linked post is created if there isn't one, `drafting.started` is
 * logged, the brief's author is told (`brief_started`) and `eorb_drafting_started` fires.
 *
 * Refused with `409 eorb_brief_incomplete` and `data.missing[]` when there is no brief or a
 * required section is empty, and `409 eorb_transition_invalid` when the task isn't in Draft or
 * drafting has already started.
 */
class StartDrafting {

	/**
	 * Build the service.
	 *
	 * @param BriefRepository $briefs    Briefs.
	 * @param BriefTemplates  $templates Templates.
	 * @param TaskRepository  $tasks     Tasks.
	 * @param PostLinker      $linker    Creates the linked post.
	 * @param ActivityLogger  $activity  History.
	 * @param Notifier|null   $notifier  Notifications (absent in unit tests).
	 */
	public function __construct(
		private BriefRepository $briefs,
		private BriefTemplates $templates,
		private TaskRepository $tasks,
		private PostLinker $linker,
		private ActivityLogger $activity,
		private ?Notifier $notifier = null
	) {}

	/**
	 * Whether the user may start drafting the task: `eorb_edit_all_tasks`, the current step's
	 * assignee (`eorb_act_on_step`), or the task's assignee who can edit it.
	 *
	 * @param Task $task    Task.
	 * @param int  $user_id User.
	 */
	public function can_start( Task $task, int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}

		if ( user_can( $user_id, 'eorb_edit_all_tasks' ) || user_can( $user_id, MetaCaps::ACT_ON_STEP, $task->id ) ) {
			return true;
		}

		return $task->assignee_id === $user_id && user_can( $user_id, MetaCaps::EDIT_TASK, $task->id );
	}

	/**
	 * Whether drafting has started (the brief version is recorded).
	 *
	 * @param Task $task Task.
	 */
	public function started( Task $task ): bool {
		return null !== $this->briefs->version_at_draft( $task->id );
	}

	/**
	 * What stops drafting now, as `missing[]` items: the brief itself, or its empty required
	 * sections.
	 *
	 * @param Task       $task  Task.
	 * @param Brief|null $brief Its brief.
	 * @return list<array{type: string, key: string, label: string}>
	 */
	public function missing( Task $task, ?Brief $brief ): array {
		if ( null === $brief ) {
			return array( RequireBrief::item() );
		}

		$template = $this->templates->get( $brief->template_key ) ?? $this->templates->for_post_type( $task->post_type );

		return $this->templates->missing_required( $template, $brief );
	}

	/**
	 * Start drafting.
	 *
	 * @param Task $task    Task.
	 * @param int  $user_id Who starts it.
	 * @return Task The task after the change.
	 * @throws RestError `409 eorb_transition_invalid`; `409 eorb_brief_incomplete`; the linked post's own errors.
	 */
	public function start( Task $task, int $user_id ): Task {
		if ( StatusRegistry::DRAFT !== $task->status ) {
			throw new RestError( 'eorb_transition_invalid', __( 'Writing starts while the task is in Draft.', 'editorialorbit' ), 409, array( 'missing' => array() ) );
		}

		$brief = $this->briefs->find_by_task( $task->id );
		if ( null !== $brief && $this->started( $task ) ) {
			throw new RestError( 'eorb_transition_invalid', __( 'Writing has already started.', 'editorialorbit' ), 409, array( 'missing' => array() ) );
		}

		$missing = $this->missing( $task, $brief );
		if ( null === $brief || array() !== $missing ) {
			throw new RestError(
				'eorb_brief_incomplete',
				null === $brief ? RequireBrief::message() : __( 'Fill in the brief\'s required sections first.', 'editorialorbit' ),
				409,
				array( 'missing' => $missing )
			);
		}

		if ( null === $task->post_id ) {
			$task = $this->linker->create_post( $task );
		}

		if ( ! $this->briefs->start_drafting( $task->id, $brief->version ) ) {
			throw new RestError( 'eorb_transition_invalid', __( 'Writing has already started.', 'editorialorbit' ), 409, array( 'missing' => array() ) );
		}
		$this->tasks->forget( $task->id );
		$task = $this->tasks->get( $task->id ) ?? $task;

		$this->activity->log(
			'drafting.started',
			'task',
			$task->id,
			array(
				'meta' => array( 'brief_version' => $brief->version ),
			)
		);

		if ( null !== $this->notifier && $brief->author_id > 0 ) {
			$this->notifier->notify(
				'brief_started',
				array( $brief->author_id ),
				array(
					'task_id'  => $task->id,
					'actor_id' => $user_id,
					'vars'     => array( 'task' => $task->title ),
				)
			);
		}

		/**
		 * Fires after drafting starts from a brief (EO-BRF-004).
		 *
		 * @param Task $task    The task.
		 * @param int  $user_id Who started it.
		 */
		do_action( 'eorb_drafting_started', $task, $user_id );

		return $task;
	}
}
