<?php
/**
 * Releases a refresh task's held content to its live post (M4-T43, EO-ANA-025, R620).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Editor;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Workflows\Gate\PublishGate;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * A refresh task's content row is created with `hold_sync = 1`, so saves never write the live
 * post (analytics.md §11.5). **Update on site** releases it: on this site's card
 * (`POST /tasks/{id}/content/sync` with `update_live: true`) and on a connected site's card
 * (`POST /tasks/{id}/targets/{target_id}/sync`, whose push sends the post's content). The
 * release needs the task's own approval check to pass for the person pressing the button
 * (`eorb_publish`, approved run, no checklist or pause reason): the post is published, so the
 * gate is evaluated as if it were being published now. Then `hold_sync` is cleared, the post is
 * written, and later saves sync as usual. The post stays published throughout.
 *
 * @phpstan-import-type SyncResult from ContentSync
 */
class HoldRelease {

	/**
	 * Build the release.
	 *
	 * @param ContentRepository $contents Contents.
	 * @param ContentService    $service  Content service (writes the post).
	 * @param ActivityLogger    $activity Activity.
	 * @param callable|null     $gate     `fn(): ?PublishGate` (the Workflows module registers it).
	 */
	public function __construct(
		private ContentRepository $contents,
		private ContentService $service,
		private ActivityLogger $activity,
		private $gate = null
	) {
	}

	/**
	 * Whether the task's content is held back from its post.
	 *
	 * @param Task $task Task.
	 */
	public function is_held( Task $task ): bool {
		$content = $this->contents->find_by_task( $task->id );

		return null !== $content && $content->hold_sync && ! $content->is_detached();
	}

	/**
	 * Clear `hold_sync` and write the content to the post.
	 *
	 * @param Task   $task    Task.
	 * @param int    $user_id Who pressed **Update on site**.
	 * @param string $via     `this_site` or `site:{id}` (activity meta).
	 * @return array|null The sync result, or null when nothing was held.
	 * @phpstan-return SyncResult|null
	 * @throws RestError `403 eorb_publish_gate` / `eorb_no_publish_cap` (with `data.reasons`).
	 */
	public function release( Task $task, int $user_id, string $via = 'this_site' ): ?array {
		$content = $this->contents->find_by_task( $task->id );
		if ( null === $content || ! $content->hold_sync || $content->is_detached() ) {
			return null;
		}

		$this->check( $task, $user_id );

		$this->contents->update( $content->id, array( 'hold_sync' => 0 ) );
		$result = $this->service->resync( $task );

		$this->activity->log(
			'task.refresh_released',
			'task',
			$task->id,
			array(
				'actor_id' => $user_id,
				'meta'     => array(
					'post_id'    => $task->post_id,
					'via'        => $via,
					'sync_state' => $result['sync_state'],
				),
			)
		);

		/**
		 * Fires after a refresh task's held content was released to its live post (M4-T43).
		 *
		 * @param Task  $task    The refresh task.
		 * @param int   $user_id Who pressed **Update on site**.
		 * @param array $result  The sync result.
		 */
		do_action( 'eorb_refresh_released', $task, $user_id, $result );

		return $result;
	}

	/**
	 * The approval check for the release: the gate as if the post were being published now.
	 *
	 * @param Task $task    Task.
	 * @param int  $user_id User.
	 * @throws RestError When it doesn't pass.
	 */
	private function check( Task $task, int $user_id ): void {
		if ( ! user_can( $user_id, 'eorb_publish' ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- sent as JSON.
			throw new RestError( 'eorb_no_publish_cap', __( 'You don\'t have permission to publish', 'editorialorbit' ), 403, array( 'reasons' => array( 'no_publish_cap' ) ) );
		}
		$gate = is_callable( $this->gate ) ? ( $this->gate )() : null;
		$post = null === $task->post_id ? null : get_post( $task->post_id );
		if ( ! $gate instanceof PublishGate || ! $post instanceof WP_Post ) {
			return;
		}
		$result = $gate->evaluate( $post, $user_id, 'rest', 'draft' );
		if ( $result->applies && ! $result->passed() ) {
			throw $result->to_rest_error();
		}
	}
}
