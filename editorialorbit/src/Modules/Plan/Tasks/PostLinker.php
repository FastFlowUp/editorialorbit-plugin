<?php
/**
 * The task ↔ post link: create, link, unlink, and one task per gated post (R13, Plan rule 2).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Tasks;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Database\DatabaseException;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use WP_Post;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

/**
 * A task has at most one post and a post at most one task (`eorb_tasks.post_id` unique). The
 * reverse link is post meta `_eorb_task_id`. Trashing or deleting a linked post unlinks it
 * and keeps the task (Plan rule 10).
 */
class PostLinker {

	public const META_TASK_ID = '_eorb_task_id';

	/**
	 * Post statuses that never get a task (EO-WF-018): auto-drafts, revisions, the bin, posts
	 * already published or scheduled, and preview copies (`eorb-preview`, M1-T93).
	 *
	 * @var list<string>
	 */
	public const NO_TASK_STATUSES = array( 'auto-draft', 'inherit', 'trash', 'publish', 'future', 'private', StatusRegistry::PREVIEW );

	/**
	 * Storage.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Status sync.
	 *
	 * @var TaskStatusSync
	 */
	private TaskStatusSync $sync;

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
	 * Whether this class is inserting a post right now (so EO-WF-018's auto-create skips it).
	 *
	 * @var bool
	 */
	private bool $creating = false;

	/**
	 * Build the linker.
	 *
	 * @param TaskRepository $tasks    Storage.
	 * @param TaskStatusSync $sync     Status sync.
	 * @param StatusRegistry $statuses Status list.
	 * @param ActivityLogger $activity Activity log.
	 */
	public function __construct( TaskRepository $tasks, TaskStatusSync $sync, StatusRegistry $statuses, ActivityLogger $activity ) {
		$this->tasks    = $tasks;
		$this->sync     = $sync;
		$this->statuses = $statuses;
		$this->activity = $activity;
	}


	/**
	 * Post types that go through the workflow (`eorb_settings_workflows.gated_post_types`,
	 * none until an administrator chooses them in setup or Settings › Steps (R1002), filtered by
	 * `eorb_gated_post_types`).
	 *
	 * @return list<string>
	 */
	public function gated_post_types(): array {
		$settings = get_option( 'eorb_settings_workflows', array() );
		$types    = is_array( $settings ) && isset( $settings['gated_post_types'] ) && is_array( $settings['gated_post_types'] )
			? $settings['gated_post_types']
			: array();

		/**
		 * Filters the post types that go through the workflow.
		 *
		 * @param string[] $post_types Post types.
		 */
		$types = apply_filters( 'eorb_gated_post_types', $types );

		$valid = array();
		foreach ( (array) $types as $type ) {
			if ( is_string( $type ) && 'attachment' !== $type && post_type_exists( $type ) ) {
				$valid[] = $type;
			}
		}

		return array_values( array_unique( $valid ) );
	}

	/**
	 * Whether a post type is gated.
	 *
	 * @param string $post_type Post type.
	 */
	public function is_gated( string $post_type ): bool {
		return in_array( $post_type, $this->gated_post_types(), true );
	}

	/**
	 * Post types a task can be for: posts, and every type that goes through the workflow. A task
	 * for a type without review steps has no run and no approval check; WordPress's own screens
	 * stay as they are for its post (R1002).
	 *
	 * @return list<string>
	 */
	public function task_post_types(): array {
		return array_values( array_unique( array_merge( post_type_exists( 'post' ) ? array( 'post' ) : array(), $this->gated_post_types() ) ) );
	}

	/**
	 * Whether a task can be for a post type.
	 *
	 * @param string $post_type Post type.
	 */
	public function takes_tasks( string $post_type ): bool {
		return in_array( $post_type, $this->task_post_types(), true );
	}

	/**
	 * Whether this class is inserting a post right now.
	 */
	public function is_creating(): bool {
		return $this->creating;
	}

	/**
	 * Create a draft post for the task and link it ("Create linked post", EO-PLAN-008).
	 *
	 * @param Task $task Task without a post.
	 * @throws RestError `409 eorb_post_already_linked`.
	 * @throws RestError `400 eorb_post_type_not_gated`.
	 * @throws RestError `500 eorb_post_create_failed`.
	 */
	public function create_post( Task $task ): Task {
		if ( null !== $task->post_id ) {
			self::fail_already_linked();
		}

		if ( ! $this->takes_tasks( $task->post_type ) ) {
			self::fail_not_gated();
		}

		$this->creating = true;
		try {
			$post_id = wp_insert_post(
				array(
					'post_type'   => $task->post_type,
					'post_title'  => $task->title,
					'post_status' => StatusRegistry::post_status_of( $task->status ),
					'post_author' => get_current_user_id() > 0 ? get_current_user_id() : $task->created_by,
				),
				true
			);
		} finally {
			$this->creating = false;
		}

		if ( is_wp_error( $post_id ) ) {
			throw new RestError( 'eorb_post_create_failed', __( 'We couldn\'t create the post. Try again.', 'editorialorbit' ), 500 );
		}

		return $this->attach( $task, (int) $post_id );
	}

	/**
	 * Link an existing post ("Link existing post").
	 *
	 * @param Task   $task    Task without a post.
	 * @param int    $post_id Post to link.
	 * @param string $source  Where the change came from.
	 * @throws RestError `404 eorb_not_found`.
	 * @throws RestError `403 rest_forbidden`.
	 * @throws RestError `400 eorb_post_type_not_gated`.
	 * @throws RestError `409 eorb_post_already_linked`.
	 */
	public function link( Task $task, int $post_id, string $source ): Task {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that post.', 'editorialorbit' ), 404 );
		}

		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			throw new RestError( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'editorialorbit' ), 403 );
		}

		if ( ! $this->takes_tasks( $post->post_type ) ) {
			self::fail_not_gated();
		}

		if ( null !== $task->post_id || null !== $this->tasks->find_by_post( $post->ID ) ) {
			self::fail_already_linked();
		}

		$task = $this->attach( $task, $post->ID );

		return $this->sync->pull( $task, $post, $source );
	}

	/**
	 * Unlink the task's post. The post stays.
	 *
	 * @param Task   $task Task with a post.
	 * @param string $why  `manual` or `trashed`.
	 * @throws RestError `404 eorb_not_found` when the task has no post.
	 */
	public function unlink( Task $task, string $why ): Task {
		if ( null === $task->post_id ) {
			throw new RestError( 'eorb_not_found', __( 'This task has no linked post.', 'editorialorbit' ), 404 );
		}

		$post_id = $task->post_id;
		$this->tasks->update( $task->id, array( 'post_id' => null ) );
		delete_post_meta( $post_id, self::META_TASK_ID );

		$updated = $this->tasks->get( $task->id ) ?? $task;

		$this->activity->log(
			'task.post_unlinked',
			'task',
			$task->id,
			array(
				'before' => array( 'post_id' => $post_id ),
				'after'  => array( 'post_id' => null ),
				'meta'   => array( 'why' => $why ),
			)
		);

		/**
		 * Fires after a task's post is unlinked.
		 *
		 * @param Task   $task    The task, after the change.
		 * @param int    $post_id The post that was linked.
		 * @param string $why     `trashed` or `manual`.
		 */
		do_action( 'eorb_task_post_unlinked', $updated, $post_id, $why );

		return $updated;
	}

	/**
	 * The post's task, created when a gated, unpublished post has none (EO-WF-018). Autosaves,
	 * revisions, auto-drafts and posts already published or scheduled get no task; a race
	 * between two saves still ends with one task (unique `post_id`). Hooked by M1-T36.
	 *
	 * @param WP_Post $post   Post.
	 * @param string  $origin `editor` (Posts › Add New) or another origin.
	 */
	public function ensure_task( WP_Post $post, string $origin = 'editor' ): ?Task {
		if ( $this->creating || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) || ! $this->is_gated( $post->post_type ) ) {
			return null;
		}

		$existing = $this->tasks->find_by_post( $post->ID );
		if ( null !== $existing ) {
			return $existing;
		}

		// Preview copies (`eorb-preview`, M1-T93) are never tasks.
		if ( in_array( $post->post_status, self::NO_TASK_STATUSES, true ) ) {
			return null;
		}

		$status = $this->statuses->task_status_of( (string) $post->post_status ) ?? StatusRegistry::DRAFT;

		try {
			$id = $this->tasks->insert(
				array(
					'post_id'    => $post->ID,
					'post_type'  => $post->post_type,
					'title'      => mb_substr( $post->post_title, 0, 200 ),
					'status'     => $status,
					'created_by' => (int) $post->post_author,
					'origin'     => $origin,
				)
			);
		} catch ( DatabaseException $e ) {
			$this->tasks->forget();
			return $this->tasks->find_by_post( $post->ID );
		}

		update_post_meta( $post->ID, self::META_TASK_ID, $id );
		$task = $this->tasks->get( $id );
		if ( null === $task ) {
			return null;
		}

		$this->activity->log( 'task.created', 'task', $id, array( 'after' => array( 'title' => $task->title ) ) );
		/** This action is documented in TaskService::create(). */
		do_action( 'eorb_task_created', $task, $origin );
		$this->linked( $task, $post->ID );

		return $task;
	}

	/**
	 * `wp_trash_post` / `before_delete_post`: unlink the post's task (Plan rule 10).
	 *
	 * @param mixed $post_id Post ID.
	 */
	public function on_post_removed( $post_id ): void {
		if ( ! is_numeric( $post_id ) ) {
			return;
		}

		$task = $this->tasks->find_by_post( (int) $post_id );
		if ( null !== $task ) {
			$this->unlink( $task, 'trashed' );
		}
	}

	/**
	 * Write the link on both sides, log it and announce it.
	 *
	 * @param Task $task    Task.
	 * @param int  $post_id Post.
	 * @throws RestError `409 eorb_post_already_linked` when the unique key refuses it.
	 */
	private function attach( Task $task, int $post_id ): Task {
		$post = get_post( $post_id );

		try {
			$this->tasks->update(
				$task->id,
				array(
					'post_id'   => $post_id,
					'post_type' => $post instanceof WP_Post ? $post->post_type : $task->post_type,
				)
			);
		} catch ( DatabaseException $e ) {
			self::fail_already_linked();
		}

		update_post_meta( $post_id, self::META_TASK_ID, $task->id );
		$updated = $this->tasks->get( $task->id ) ?? $task;
		$this->linked( $updated, $post_id );

		return $updated;
	}

	/**
	 * Log and announce a new link.
	 *
	 * @param Task $task    Task.
	 * @param int  $post_id Post.
	 */
	private function linked( Task $task, int $post_id ): void {
		$this->activity->log(
			'task.post_linked',
			'task',
			$task->id,
			array( 'after' => array( 'post_id' => $post_id ) )
		);

		/**
		 * Fires after a post is linked to a task.
		 *
		 * @param Task $task    The task.
		 * @param int  $post_id The post.
		 */
		do_action( 'eorb_task_post_linked', $task, $post_id );
	}

	/**
	 * Refuse with `409 eorb_post_already_linked`.
	 *
	 * @throws RestError Always.
	 */
	private static function fail_already_linked(): never {
		throw new RestError( 'eorb_post_already_linked', __( 'That post is already linked to a task.', 'editorialorbit' ), 409 );
	}

	/**
	 * Refuse with `400 eorb_post_type_not_gated`.
	 *
	 * @throws RestError Always.
	 */
	private static function fail_not_gated(): never {
		throw new RestError( 'eorb_post_type_not_gated', __( 'This type of content doesn\'t go through approval, so it can\'t be linked to a task.', 'editorialorbit' ), 400 );
	}
}
