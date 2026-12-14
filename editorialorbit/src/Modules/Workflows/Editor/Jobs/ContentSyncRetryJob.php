<?php
/**
 * `eorb_content_sync_retry`: try a failed sync to the post again (EO-WF-028, jobs.md).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Editor\Jobs;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Editor\Content;
use EditorialOrbit\Modules\Workflows\Editor\ContentService;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * The sync normally runs inline in the save. When it fails (`eorb_content_sync_failed`), a
 * retry is queued for that task, `{task_id, attempt}`, 2 minutes later; a failed retry queues
 * the next one after 10 minutes, then 1 hour. After the third the content stays in `error` and
 * the editor keeps showing "Couldn't update the post" (Retry calls `POST …/content/sync`).
 *
 * One retry per task: Action Scheduler's unique flag is per hook and group, so each retry is
 * queued with `unique = false` after the task's pending one is cancelled. A successful sync
 * from anywhere (save, Retry, WP-CLI) cancels the pending retry. The job exits without
 * writing when the content is already synced or the post was detached.
 */
class ContentSyncRetryJob {

	public const HOOK   = 'eorb_content_sync_retry';
	public const MODULE = 'workflows';

	/**
	 * Delay before each retry, in seconds: 2 min, 10 min, 1 h.
	 *
	 * @var list<int>
	 */
	public const DELAYS = array( 120, 600, 3600 );

	public const SYNCED  = 'synced';
	public const FAILED  = 'failed';
	public const SKIPPED = 'skipped';

	/**
	 * Content rules.
	 *
	 * @var ContentService
	 */
	private ContentService $service;

	/**
	 * Tasks.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Job queue.
	 *
	 * @var JobScheduler
	 */
	private JobScheduler $scheduler;

	/**
	 * The retry running now: task ID => attempt.
	 *
	 * @var array<int, int>
	 */
	private array $running = array();

	/**
	 * Build the job.
	 *
	 * @param ContentService $service   Content rules.
	 * @param TaskRepository $tasks     Tasks.
	 * @param JobScheduler   $scheduler Job queue.
	 */
	public function __construct( ContentService $service, TaskRepository $tasks, JobScheduler $scheduler ) {
		$this->service   = $service;
		$this->tasks     = $tasks;
		$this->scheduler = $scheduler;
	}

	/**
	 * `eorb_content_sync_failed`: queue the next retry (the first after a save or a manual
	 * retry, the next one after a failed retry), or none after the last.
	 *
	 * @param Content $content The content that couldn't be written.
	 */
	public function sync_failed( Content $content ): void {
		$this->schedule_next( $content->task_id, $this->running[ $content->task_id ] ?? 0 );
	}

	/**
	 * `eorb_content_synced`: a content that was in error is fine now; cancel its pending retry.
	 *
	 * @param Content $content The content as it was before the sync.
	 */
	public function synced( Content $content ): void {
		if ( Content::SYNC_ERROR !== $content->sync_state ) {
			return;
		}

		$this->scheduler->unschedule_matching( self::HOOK, array( 'task_id' => $content->task_id ), self::MODULE );
	}

	/**
	 * Run one retry.
	 *
	 * @param array<string, mixed> $payload `{task_id, attempt}`.
	 * @return string `synced`, `failed` or `skipped`.
	 */
	public function run( array $payload ): string {
		$task_id = isset( $payload['task_id'] ) && is_numeric( $payload['task_id'] ) ? (int) $payload['task_id'] : 0;
		$attempt = isset( $payload['attempt'] ) && is_numeric( $payload['attempt'] ) ? max( 1, (int) $payload['attempt'] ) : 1;

		$content = $task_id > 0 ? $this->service->find( $task_id ) : null;
		if ( null === $content || $content->is_detached() || Content::SYNC_OK === $content->sync_state ) {
			return self::SKIPPED;
		}

		$this->tasks->forget( $task_id );
		$task = $this->tasks->get( $task_id );
		if ( null === $task || null === $task->post_id ) {
			return self::SKIPPED;
		}

		$this->running[ $task_id ] = $attempt;
		try {
			$result = $this->service->resync( $task );
		} catch ( RestError $error ) {
			return self::SKIPPED; // Detached meanwhile.
		} catch ( Throwable $error ) {
			// Failed before the sync could record it (no `eorb_content_sync_failed`): queue the next one here.
			unset( $this->running[ $task_id ] );
			$this->schedule_next( $task_id, $attempt );
			return self::FAILED;
		} finally {
			unset( $this->running[ $task_id ] );
		}

		return Content::SYNC_OK === $result['sync_state'] ? self::SYNCED : self::FAILED;
	}

	/**
	 * Queue retry number `$done + 1`, replacing the task's pending one; nothing after the last.
	 *
	 * @param int $task_id Task.
	 * @param int $done    Retries already made.
	 */
	private function schedule_next( int $task_id, int $done ): void {
		if ( ! isset( self::DELAYS[ $done ] ) ) {
			return;
		}

		$this->scheduler->unschedule_matching( self::HOOK, array( 'task_id' => $task_id ), self::MODULE );
		$this->scheduler->schedule_single(
			time() + self::DELAYS[ $done ],
			self::HOOK,
			array(
				'task_id' => $task_id,
				'attempt' => $done + 1,
			),
			self::MODULE,
			false
		);
	}
}
