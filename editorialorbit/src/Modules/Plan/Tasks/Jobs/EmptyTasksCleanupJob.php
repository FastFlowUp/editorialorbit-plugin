<?php
/**
 * `eorb_empty_tasks_cleanup`: delete empty Add New tasks and their drafts after 7 days (R231).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Tasks\Jobs;

use EditorialOrbit\Modules\Plan\Tasks\TaskMaintenanceRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Posts › Add New creates a draft post and its "Untitled" task at once (EO-WF-018). Like
 * WordPress deleting auto-drafts after 7 days (`wp_delete_auto_drafts()`), this deletes the
 * pairs nobody used: still a draft, still empty, unchanged and without any activity beyond
 * creation for 7 days (TaskMaintenanceRepository::empty_add_new_tasks()). Each one is checked
 * again right before it is deleted; the task goes first, so deleting the post unlinks nothing.
 * Nothing is logged per task. Batches within the 20 s budget; the rest waits for the next day.
 */
class EmptyTasksCleanupJob {

	/**
	 * Action Scheduler hook.
	 */
	public const HOOK = 'eorb_empty_tasks_cleanup';

	/**
	 * Daily run time (site time); off-peak and clear of the other daily jobs (jobs.md §3).
	 */
	public const TIME = '03:10';

	/**
	 * Job group module.
	 */
	public const MODULE = 'workflows';

	/**
	 * Days a task must stay empty and untouched.
	 */
	public const DAYS = 7;

	/**
	 * Tasks per batch.
	 */
	public const BATCH = 100;

	/**
	 * Seconds per run at most (jobs.md §1).
	 */
	private const SECONDS_BUDGET = 20;

	/**
	 * Build the job.
	 *
	 * @param TaskMaintenanceRepository $repository Empty tasks.
	 * @param TaskRepository            $tasks      Tasks (cache).
	 */
	public function __construct( private TaskMaintenanceRepository $repository, private TaskRepository $tasks ) {}

	/**
	 * Run one clean-up.
	 *
	 * @param array<string, mixed> $payload Empty (`{}`).
	 * @param int|null             $now     Unix time (tests); time() when null.
	 * @return int Tasks deleted.
	 */
	public function run( array $payload = array(), ?int $now = null ): int {
		unset( $payload );

		$before   = gmdate( 'Y-m-d H:i:s', ( $now ?? time() ) - self::DAYS * DAY_IN_SECONDS );
		$deadline = microtime( true ) + self::SECONDS_BUDGET;
		$total    = 0;

		do {
			$deleted = 0;
			foreach ( $this->repository->empty_add_new_tasks( $before, self::BATCH ) as $pair ) {
				if ( $this->delete_if_still_empty( $pair['task_id'], $pair['post_id'], $before ) ) {
					++$deleted;
				}
			}
			$total += $deleted;
		} while ( $deleted > 0 && microtime( true ) < $deadline );

		return $total;
	}

	/**
	 * Check one task and its draft again, then delete both.
	 *
	 * @param int    $task_id Task.
	 * @param int    $post_id Its draft post.
	 * @param string $before  UTC cut-off.
	 */
	private function delete_if_still_empty( int $task_id, int $post_id, string $before ): bool {
		if ( array() === $this->repository->empty_add_new_tasks( $before, 1, $task_id ) ) {
			return false;
		}

		clean_post_cache( $post_id );
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || 'draft' !== $post->post_status || '' !== $post->post_title || '' !== $post->post_content || '' !== $post->post_excerpt ) {
			return false;
		}

		$this->repository->delete_task( $task_id );
		$this->tasks->forget( $task_id );
		wp_delete_post( $post_id, true );

		return true;
	}
}
