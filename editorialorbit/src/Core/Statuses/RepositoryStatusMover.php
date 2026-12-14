<?php
/**
 * The core status move, used while the Plan module is off.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Statuses;

use EditorialOrbit\Core\Activity\ActivityLogger;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Writes the task row, mirrors the post status and logs the change. Fires no task hooks:
 * those carry a Task, which only the Plan module builds.
 */
final class RepositoryStatusMover implements TaskStatusMover {

	/**
	 * Storage.
	 *
	 * @var StatusRepository
	 */
	private StatusRepository $repository;

	/**
	 * Activity log.
	 *
	 * @var ActivityLogger
	 */
	private ActivityLogger $activity;

	/**
	 * Build the mover.
	 *
	 * @param StatusRepository $repository Storage.
	 * @param ActivityLogger   $activity   Activity log.
	 */
	public function __construct( StatusRepository $repository, ActivityLogger $activity ) {
		$this->repository = $repository;
		$this->activity   = $activity;
	}

	/**
	 * Move one task.
	 *
	 * @param int    $task_id Task ID.
	 * @param string $from    Current status.
	 * @param string $to      New status.
	 * @param string $why     Why.
	 */
	public function move_status( int $task_id, string $from, string $to, string $why ): void {
		$this->repository->set_task_status( $task_id, $to );

		$post_id = $this->repository->post_id_of( $task_id );
		$post    = null === $post_id ? null : get_post( $post_id );
		if ( $post instanceof WP_Post ) {
			PostContentLock::update(
				array(
					'ID'          => $post->ID,
					'post_status' => StatusRegistry::post_status_of( $to ),
				)
			);
		}

		$this->activity->log(
			'task.status_changed',
			'task',
			$task_id,
			array(
				'before' => array( 'status' => $from ),
				'after'  => array( 'status' => $to ),
				'meta'   => array( 'why' => $why ),
			)
		);
	}
}
