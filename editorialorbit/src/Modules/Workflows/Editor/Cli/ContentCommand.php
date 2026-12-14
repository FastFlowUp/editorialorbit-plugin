<?php
/**
 * `wp editorialorbit content sync` (EO-WF-028) and `content detach` (EO-WF-031), codebase.md §5.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Editor\Cli;

use Closure;
use EditorialOrbit\Core\Cli\Command;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Editor\Content;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;
use EditorialOrbit\Modules\Workflows\Editor\ContentService;
use EditorialOrbit\Modules\Workflows\Editor\DetachService;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Writes editor content to its linked post again, like Retry in the editor, and moves a post to
 * WordPress (`content detach`, M1-T90). Registered with the Workflows module (only when WP-CLI runs).
 */
final class ContentCommand extends Command {

	/**
	 * Content rules.
	 *
	 * @var ContentService
	 */
	private ContentService $service;

	/**
	 * Content storage.
	 *
	 * @var ContentRepository
	 */
	private ContentRepository $contents;

	/**
	 * Tasks.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Returns the detach service (resolved when `content detach` runs).
	 *
	 * @var (Closure(): DetachService)|null
	 */
	private ?Closure $detach;

	/**
	 * Build the command.
	 *
	 * @param ContentService    $service  Content rules.
	 * @param ContentRepository $contents Content storage.
	 * @param TaskRepository    $tasks    Tasks.
	 * @param Closure|null      $detach   Returns the detach service.
	 * @phpstan-param (Closure(): DetachService)|null $detach
	 */
	public function __construct( ContentService $service, ContentRepository $contents, TaskRepository $tasks, ?Closure $detach = null ) {
		$this->service  = $service;
		$this->contents = $contents;
		$this->tasks    = $tasks;
		$this->detach   = $detach;
	}

	/**
	 * Move a task's post to WordPress ("Edit in WordPress instead"): EditorialOrbit stops
	 * updating it and it opens in the WordPress editor. Logged with the reason.
	 *
	 * ## OPTIONS
	 *
	 * <task>
	 * : The task ID.
	 *
	 * --reason=<reason>
	 * : Why (10 to 5,000 characters).
	 *
	 * ## EXAMPLES
	 *
	 *     wp editorialorbit content detach 123 --reason="Needs a custom block layout." --user=admin
	 *
	 * @param array<int, string>   $args       The task ID.
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function detach( array $args, array $assoc_args ): void {
		$task_id = isset( $args[0] ) && is_numeric( $args[0] ) ? (int) $args[0] : 0;
		$task    = $task_id > 0 ? $this->tasks->get( $task_id ) : null;
		if ( null === $task || null === $this->detach ) {
			$this->fail( 'No such task.' );
			return;
		}

		try {
			( $this->detach )()->detach( $task, $assoc_args['reason'] ?? '', get_current_user_id() );
		} catch ( RestError $error ) {
			$this->fail( $error->getMessage() );
			return;
		}

		$this->success( sprintf( 'Task %d\'s post is edited in WordPress now.', $task->id ) );
	}

	/**
	 * Sync a task's content to its post, or every content whose last sync failed.
	 *
	 * ## OPTIONS
	 *
	 * [--task=<id>]
	 * : The task to sync.
	 *
	 * [--all-errors]
	 * : Sync every task whose post couldn't be updated.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp editorialorbit content sync --task=123
	 *     wp editorialorbit content sync --all-errors
	 *
	 * @param array<int, string>   $args       Positional arguments (none).
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function sync( array $args, array $assoc_args ): void {
		unset( $args );

		$task_id    = isset( $assoc_args['task'] ) && is_numeric( $assoc_args['task'] ) ? (int) $assoc_args['task'] : 0;
		$all_errors = ! empty( $assoc_args['all-errors'] );
		if ( ( $task_id > 0 ) === $all_errors ) {
			$this->fail( 'Give either --task=<id> or --all-errors.' );
			return;
		}

		$ids = $all_errors ? $this->contents->task_ids_in_sync_state( Content::SYNC_ERROR ) : array( $task_id );
		if ( array() === $ids ) {
			$this->success( 'No content is waiting to sync.' );
			return;
		}

		$rows   = $this->sync_tasks( $ids );
		$failed = count( array_filter( $rows, static fn( array $row ): bool => Content::SYNC_OK !== $row['sync_state'] ) );

		$this->print_items( $assoc_args, $rows, array( 'task_id', 'post_id', 'sync_state', 'warnings', 'message' ) );
		if ( $failed > 0 ) {
			$this->fail( sprintf( '%1$d of %2$d could not be synced.', $failed, count( $rows ) ) );
			return;
		}

		$this->success( sprintf( 'Synced %d.', count( $rows ) ) );
	}

	/**
	 * Sync tasks one by one; a failure doesn't stop the others.
	 *
	 * @param int[] $task_ids Tasks.
	 * @return list<array{task_id: int, post_id: int|null, sync_state: string, warnings: int, message: string}>
	 */
	public function sync_tasks( array $task_ids ): array {
		$rows = array();
		foreach ( $task_ids as $task_id ) {
			$this->tasks->forget( $task_id );
			$task = $this->tasks->get( $task_id );
			if ( null === $task ) {
				$rows[] = self::row( $task_id, null, 'not_found', 0, 'No such task.' );
				continue;
			}
			if ( null === $task->post_id ) {
				$rows[] = self::row( $task_id, null, 'no_post', 0, 'The task has no linked post.' );
				continue;
			}

			try {
				$result = $this->service->resync( $task );
				$rows[] = self::row( $task_id, $task->post_id, $result['sync_state'], count( $result['warnings'] ), (string) $result['error'] );
			} catch ( RestError $error ) {
				$rows[] = self::row( $task_id, $task->post_id, $error->error_code(), 0, $error->getMessage() );
			} catch ( Throwable $error ) {
				$rows[] = self::row( $task_id, $task->post_id, Content::SYNC_ERROR, 0, $error->getMessage() );
			}
		}

		return $rows;
	}

	/**
	 * One output row.
	 *
	 * @param int      $task_id  Task.
	 * @param int|null $post_id  Post.
	 * @param string   $state    Sync state (or why it didn't run).
	 * @param int      $warnings Warnings.
	 * @param string   $message  Error message.
	 * @return array{task_id: int, post_id: int|null, sync_state: string, warnings: int, message: string}
	 */
	private static function row( int $task_id, ?int $post_id, string $state, int $warnings, string $message ): array {
		return array(
			'task_id'    => $task_id,
			'post_id'    => $post_id,
			'sync_state' => $state,
			'warnings'   => $warnings,
			'message'    => $message,
		);
	}
}
