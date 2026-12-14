<?php
/**
 * Approval reset when approved content changes (R18, R68b, hooks.md §3.4).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Gate;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Modules\Workflows\Runs\WorkflowService;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * An Approved or Scheduled task whose content changes goes back to In review (R18):
 * the approval steps restart, the gate state becomes `reset`, a scheduled post moves to
 * `eorb-in-review` (so its `eorb_scheduled_publish` is unscheduled), `approval.reset` is logged,
 * `eorb_approval_reset` fires and the approvers, the author and the scheduler get `approval_reset`
 * (all in WorkflowService::reset_approval()).
 *
 * What counts as a change:
 * - the linked post's `sha256( title \0 content \0 excerpt )` differs from the run's
 *   `approved_content_hash` (checked on `wp_after_insert_post`; autosaves and revisions skipped);
 * - its featured image is set, replaced or removed (`_thumbnail_id`), or that image's alt text
 *   or file changes (R68b). Changes made during a post save are handled once the save ends.
 *
 * The EditorialOrbit editor (M1-T78, `ContentService`) calls reset_if_changed() with its own
 * `eorb_contents.content_hash` and featured_image_changed() on every save, and writes the linked
 * post inside without_watching() so the sync isn't checked a second time.
 */
class ApprovalResetWatcher {

	/**
	 * Attachment meta whose change changes a featured image (alt text, a cropped or edited file).
	 *
	 * @var list<string>
	 */
	private const IMAGE_META = array( '_wp_attachment_image_alt', '_wp_attached_file' );

	/**
	 * Posts not watched right now: post ID => depth.
	 *
	 * @var array<int, int>
	 */
	private static array $paused = array();

	/**
	 * Posts being saved right now (between `pre_post_update` and `wp_after_insert_post`).
	 *
	 * @var array<int, true>
	 */
	private array $saving = array();

	/**
	 * Posts whose featured image changed during their save.
	 *
	 * @var array<int, true>
	 */
	private array $image_changed = array();

	/**
	 * Posts being deleted in this request.
	 *
	 * @var array<int, true>
	 */
	private array $deleting = array();

	/**
	 * Runs and approval resets.
	 *
	 * @var WorkflowService
	 */
	private WorkflowService $service;

	/**
	 * Tasks.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Runs.
	 *
	 * @var RunRepository
	 */
	private RunRepository $runs;

	/**
	 * Build the watcher.
	 *
	 * @param WorkflowService $service Runs and approval resets.
	 * @param TaskRepository  $tasks   Tasks.
	 * @param RunRepository   $runs    Runs.
	 */
	public function __construct( WorkflowService $service, TaskRepository $tasks, RunRepository $runs ) {
		$this->service = $service;
		$this->tasks   = $tasks;
		$this->runs    = $runs;
	}

	/**
	 * `sha256( post_title \0 post_content \0 post_excerpt )` (R18, data-model.md `approved_content_hash`).
	 *
	 * @param WP_Post $post Post.
	 */
	public static function post_hash( WP_Post $post ): string {
		return hash( 'sha256', $post->post_title . "\0" . $post->post_content . "\0" . $post->post_excerpt );
	}

	/**
	 * Run a callback without watching one post (the editor's sync to its linked post).
	 *
	 * @template T
	 * @param int           $post_id Post ID.
	 * @param callable(): T $work    The work.
	 * @return T
	 */
	public static function without_watching( int $post_id, callable $work ) {
		self::$paused[ $post_id ] = ( self::$paused[ $post_id ] ?? 0 ) + 1;
		try {
			return $work();
		} finally {
			--self::$paused[ $post_id ];
			if ( self::$paused[ $post_id ] <= 0 ) {
				unset( self::$paused[ $post_id ] );
			}
		}
	}

	/**
	 * Hook into WordPress.
	 */
	public function register_hooks(): void {
		add_action( 'pre_post_update', array( $this, 'save_started' ), 10, 1 );
		add_action( 'before_delete_post', array( $this, 'delete_started' ), 10, 1 );
		add_action( 'wp_after_insert_post', array( $this, 'post_saved' ), 10, 2 );
		add_action( 'added_post_meta', array( $this, 'meta_changed' ), 10, 3 );
		add_action( 'updated_post_meta', array( $this, 'meta_changed' ), 10, 3 );
		add_action( 'deleted_post_meta', array( $this, 'meta_changed' ), 10, 3 );
	}

	/**
	 * Remove the hooks (tests, module switched off mid-request).
	 */
	public function unregister_hooks(): void {
		remove_action( 'pre_post_update', array( $this, 'save_started' ), 10 );
		remove_action( 'before_delete_post', array( $this, 'delete_started' ), 10 );
		remove_action( 'wp_after_insert_post', array( $this, 'post_saved' ), 10 );
		remove_action( 'added_post_meta', array( $this, 'meta_changed' ), 10 );
		remove_action( 'updated_post_meta', array( $this, 'meta_changed' ), 10 );
		remove_action( 'deleted_post_meta', array( $this, 'meta_changed' ), 10 );
	}

	/**
	 * `pre_post_update`: a save of an existing post has started.
	 *
	 * @param mixed $post_id Post ID.
	 */
	public function save_started( $post_id ): void {
		if ( is_numeric( $post_id ) && (int) $post_id > 0 ) {
			$this->saving[ (int) $post_id ] = true;
		}
	}

	/**
	 * `before_delete_post`: a post being deleted loses its meta; that isn't an edit.
	 *
	 * @param mixed $post_id Post ID.
	 */
	public function delete_started( $post_id ): void {
		if ( is_numeric( $post_id ) && (int) $post_id > 0 ) {
			$this->deleting[ (int) $post_id ] = true;
		}
	}

	/**
	 * `wp_after_insert_post`: compare the saved title, content and excerpt with the approved ones.
	 *
	 * @param mixed $post_id Post ID.
	 * @param mixed $post    Post.
	 */
	public function post_saved( $post_id, $post ): void {
		$post_id = is_numeric( $post_id ) ? (int) $post_id : 0;
		unset( $this->saving[ $post_id ] );
		$image = isset( $this->image_changed[ $post_id ] );
		unset( $this->image_changed[ $post_id ] );

		if ( ! $post instanceof WP_Post || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) || isset( self::$paused[ $post_id ] ) ) {
			return;
		}

		$task = $this->watched_task( $post_id );
		if ( null === $task ) {
			return;
		}

		$source = ActivityLogger::detect_source();
		if ( $image ) {
			$this->featured_image_changed( $task, $source );
			return;
		}

		$this->reset_if_changed( $task, self::post_hash( $post ), $source );
	}

	/**
	 * `added_post_meta` / `updated_post_meta` / `deleted_post_meta`: the featured image of a
	 * post, or the alt text or file of an image used as one, changed (R68b).
	 *
	 * @param mixed $meta_id   Meta ID(s).
	 * @param mixed $object_id Post ID.
	 * @param mixed $meta_key  Meta key.
	 */
	public function meta_changed( $meta_id, $object_id, $meta_key ): void {
		unset( $meta_id );
		if ( ! is_numeric( $object_id ) || ! is_string( $meta_key ) ) {
			return;
		}

		if ( '_thumbnail_id' === $meta_key ) {
			$this->image_changed_on( (int) $object_id );
			return;
		}

		if ( in_array( $meta_key, self::IMAGE_META, true ) ) {
			foreach ( $this->posts_using_image( (int) $object_id ) as $post_id ) {
				$this->image_changed_on( $post_id );
			}
		}
	}

	/**
	 * Reset the approval when the content hash differs from the approved one (R18). Called on
	 * every save of the linked post, and by the editor's `ContentService` with its content hash.
	 *
	 * @param Task   $task   Task.
	 * @param string $hash   Hash of the content as saved.
	 * @param string $source Where the change came from.
	 * @return bool Whether the approval was reset.
	 */
	public function reset_if_changed( Task $task, string $hash, string $source = '' ): bool {
		$run = $this->approved_run( $task );
		if ( null === $run || null === $run->approved_content_hash || hash_equals( $run->approved_content_hash, $hash ) ) {
			return false;
		}

		return $this->reset( $task, $run, $source );
	}

	/**
	 * Reset the approval because the featured image changed (R68b). Called by the meta watch,
	 * and by the editor's featured image service.
	 *
	 * @param Task   $task   Task.
	 * @param string $source Where the change came from.
	 * @return bool Whether the approval was reset.
	 */
	public function featured_image_changed( Task $task, string $source = '' ): bool {
		$run = $this->approved_run( $task );

		return null !== $run && $this->reset( $task, $run, $source );
	}

	/**
	 * A post's featured image changed: reset now, or when its save ends.
	 *
	 * @param int $post_id Post ID.
	 */
	private function image_changed_on( int $post_id ): void {
		if ( $post_id <= 0 || isset( self::$paused[ $post_id ] ) || isset( $this->deleting[ $post_id ] ) ) {
			return;
		}
		if ( isset( $this->saving[ $post_id ] ) ) {
			$this->image_changed[ $post_id ] = true;
			return;
		}

		$task = $this->watched_task( $post_id );
		if ( null !== $task ) {
			$this->featured_image_changed( $task, ActivityLogger::detect_source() );
		}
	}

	/**
	 * The task of a post when it is Approved or Scheduled (the states R18 resets), or Published
	 * and reopened (EO-WF-022: edits after a reopen reset the approval).
	 *
	 * @param int $post_id Post ID.
	 */
	private function watched_task( int $post_id ): ?Task {
		if ( $post_id <= 0 ) {
			return null;
		}

		$this->tasks->forget();
		$task = $this->tasks->find_by_post( $post_id );

		return null !== $task && $this->watches( $task ) ? $task : null;
	}

	/**
	 * The task's run when the task is Approved or Scheduled, or Published and reopened.
	 *
	 * @param Task $task Task.
	 */
	private function approved_run( Task $task ): ?Run {
		$this->tasks->forget( $task->id );
		$fresh = $this->tasks->get( $task->id );
		if ( null === $fresh || ! $this->watches( $fresh ) ) {
			return null;
		}

		$run = $this->runs->open_for_task( $fresh->id );
		if ( null !== $run && StatusRegistry::PUBLISHED === $fresh->status && Run::ACTIVE !== $run->status ) {
			return null; // The reopened run finished again.
		}

		return $run;
	}

	/**
	 * Whether a task's approval resets on edit now.
	 *
	 * @param Task $task Task.
	 */
	private function watches( Task $task ): bool {
		if ( in_array( $task->status, array( StatusRegistry::APPROVED, StatusRegistry::SCHEDULED ), true ) ) {
			return true;
		}

		return StatusRegistry::PUBLISHED === $task->status && ! $this->service->is_settled_published( $task );
	}

	/**
	 * Reset unless the workflow keeps approvals on edit (`eorb_reset_approval_on_edit`, Pro).
	 *
	 * @param Task   $task   Task.
	 * @param Run    $run    Run.
	 * @param string $source Source.
	 */
	private function reset( Task $task, Run $run, string $source ): bool {
		$post = null === $task->post_id ? null : get_post( $task->post_id );
		if ( ! $post instanceof WP_Post ) {
			return false;
		}

		/**
		 * Filters whether editing approved content resets the approval (R18). Free: always.
		 *
		 * @param bool    $reset Whether to reset.
		 * @param Run     $run   The run.
		 * @param WP_Post $post  The linked post.
		 */
		if ( true !== apply_filters( 'eorb_reset_approval_on_edit', true, $run, $post ) ) {
			return false;
		}

		$this->service->reset_approval( $task, 'content_changed', $source );

		return true;
	}

	/**
	 * Approved or scheduled gated posts whose featured image is an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return list<int>
	 */
	private function posts_using_image( int $attachment_id ): array {
		if ( 'attachment' !== get_post_type( $attachment_id ) ) {
			return array();
		}

		$ids = get_posts(
			array(
				'post_type'   => 'any',
				'post_status' => array( StatusRegistry::post_status_of( StatusRegistry::APPROVED ), 'future' ),
				'meta_key'    => '_thumbnail_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- only on an image's alt text or file change.
				'meta_value'  => (string) $attachment_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- as above.
				'fields'      => 'ids',
				'numberposts' => 100,
			)
		);

		return array_values( array_map( 'intval', $ids ) );
	}
}
