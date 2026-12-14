<?php
/**
 * Keeps a task's status and its linked post's `post_status` aligned (data-model.md §4).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Tasks;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Statuses\PostContentLock;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Support\Dates;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * The task is the source of truth. Task → post: write_status() pushes the matching post
 * status. Post → task: `transition_post_status` (e.g. publishing from the editor sets the task
 * to `published` and `published_at`). Converting core `pending` to `eorb-in-review` belongs to
 * the Workflows module (EO-WF-002), so `pending` is ignored here. A guard stops the two
 * directions from feeding each other.
 */
class TaskStatusSync {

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
	 * Activity log.
	 *
	 * @var ActivityLogger
	 */
	private ActivityLogger $activity;

	/**
	 * Whether this class is writing a post status right now.
	 *
	 * @var bool
	 */
	private bool $pushing = false;

	/**
	 * Build the sync.
	 *
	 * @param TaskRepository $tasks    Storage.
	 * @param StatusRegistry $statuses Status list.
	 * @param ActivityLogger $activity Activity log.
	 */
	public function __construct( TaskRepository $tasks, StatusRegistry $statuses, ActivityLogger $activity ) {
		$this->tasks    = $tasks;
		$this->statuses = $statuses;
		$this->activity = $activity;
	}


	/**
	 * Write a new status on the task, push it to the linked post, log it and announce it.
	 * Callers have already checked the move is allowed.
	 *
	 * @param Task   $task   Task.
	 * @param string $to     New status.
	 * @param string $source Where the change came from.
	 * @param bool   $push   Whether to update the linked post's status.
	 * @param string $why    Optional reason kept in the activity meta.
	 */
	public function write_status( Task $task, string $to, string $source, bool $push = true, string $why = '' ): Task {
		$from    = $task->status;
		$changes = array(
			'status'       => $to,
			'is_sent_back' => 0,
		);
		if ( StatusRegistry::PUBLISHED === $to && null === $task->published_at ) {
			$changes['published_at'] = $this->publish_date( $task );
		}

		$this->tasks->update( $task->id, $changes );
		$updated = $this->tasks->get( $task->id ) ?? $task;

		if ( $push ) {
			$this->push( $updated );
		}

		$meta = array( 'status_label' => $this->statuses->label( $to ) );
		if ( '' !== $why ) {
			$meta['why'] = $why;
		}

		$this->activity->log(
			'task.status_changed',
			'task',
			$task->id,
			array(
				'before' => array(
					'status'       => $from,
					'is_sent_back' => $task->is_sent_back,
				),
				'after'  => array( 'status' => $to ),
				'meta'   => $meta,
			)
		);

		/**
		 * Fires after a task's status changes.
		 *
		 * @param Task   $task       The task, after the change.
		 * @param string $old_status Status before.
		 * @param string $new_status Status after.
		 * @param string $source     Where the change came from.
		 */
		do_action( 'eorb_task_status_changed', $updated, $from, $to, $source );

		return $updated;
	}

	/**
	 * Put the task's status on its linked post, when they differ.
	 *
	 * @param Task $task Task.
	 */
	public function push( Task $task ): void {
		if ( null === $task->post_id ) {
			return;
		}

		$post = get_post( $task->post_id );
		$want = StatusRegistry::post_status_of( $task->status );
		if ( ! $post instanceof WP_Post || $post->post_status === $want ) {
			return;
		}

		$this->pushing = true;
		try {
			// Only the status moves; the stored text isn't re-filtered (R18: kses would change its hash).
			PostContentLock::update(
				array(
					'ID'          => $post->ID,
					'post_status' => $want,
				)
			);
		} finally {
			$this->pushing = false;
		}
	}

	/**
	 * Take the task status from a newly linked post when the post already has one of ours
	 * (e.g. linking a published post makes the task Published).
	 *
	 * @param Task    $task   Task.
	 * @param WP_Post $post   Linked post.
	 * @param string  $source Where the change came from.
	 */
	public function pull( Task $task, WP_Post $post, string $source ): Task {
		$to = $this->statuses->task_status_of( (string) $post->post_status );

		if ( null === $to || $to === $task->status ) {
			return $task;
		}

		return $this->write_status( $task, $to, $source, false, 'post_linked' );
	}

	/**
	 * `transition_post_status`: the post moved; follow it on the task.
	 *
	 * @param mixed $new_status New post status.
	 * @param mixed $old_status Old post status.
	 * @param mixed $post       Post.
	 */
	public function on_transition( $new_status, $old_status, $post ): void {
		if ( $this->pushing || $new_status === $old_status || ! $post instanceof WP_Post || ! is_string( $new_status ) ) {
			return;
		}

		$task = $this->tasks->find_by_post( $post->ID );
		if ( null === $task ) {
			return;
		}

		$to = $this->statuses->task_status_of( $new_status );
		if ( null === $to || $to === $task->status ) {
			return;
		}

		$this->write_status( $task, $to, ActivityLogger::detect_source(), false, 'post_status' );
	}

	/**
	 * The publish date for `published_at`: the linked post's, else now.
	 *
	 * @param Task $task Task.
	 */
	private function publish_date( Task $task ): string {
		$post = null === $task->post_id ? null : get_post( $task->post_id );

		if ( $post instanceof WP_Post && '0000-00-00 00:00:00' !== $post->post_date_gmt && '' !== $post->post_date_gmt ) {
			return $post->post_date_gmt;
		}

		return Dates::now_utc();
	}
}
