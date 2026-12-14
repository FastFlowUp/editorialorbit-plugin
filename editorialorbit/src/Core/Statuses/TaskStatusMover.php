<?php
/**
 * Moves one task to another status when its status is deleted.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Statuses;

defined( 'ABSPATH' ) || exit;

/**
 * Bound as TaskStatusMover::class. Core binds RepositoryStatusMover; the Plan module rebinds
 * its TaskService so the move also fires the task hooks.
 */
interface TaskStatusMover {

	/**
	 * Put the task (and its linked post) on the new status and log `task.status_changed`.
	 *
	 * @param int    $task_id Task ID.
	 * @param string $from    Current status.
	 * @param string $to      New status (selectable, not gated).
	 * @param string $why     Why, stored in the activity meta (e.g. `status_deleted`).
	 */
	public function move_status( int $task_id, string $from, string $to, string $why ): void;
}
