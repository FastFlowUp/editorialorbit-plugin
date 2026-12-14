<?php
/**
 * Gated posts always have a task (EO-WF-018, M1-T36).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Tasks;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Support\Url;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Three hooks (hooks.md §2):
 * - `wp_after_insert_post`: a saved gated post without a task gets one (PostLinker::ensure_task():
 *   no task for autosaves, revisions, auto-drafts or published posts; one task per post even
 *   when two saves race). Posts that existed before activation get theirs on their next save.
 *   A task still without a title (started from Add New, R96) takes the post's title once
 *   the writer gives the post one.
 * - `wp_insert_post_data`: core `pending` ("Submit for Review") on a gated type becomes
 *   `eorb-in-review`, so the task moves to In review through TaskStatusSync. The Workflows
 *   module runs Submit for review (EO-WF-002) from `eorb_task_status_changed`.
 * - `load-post-new.php`: Posts › Add New for a gated type creates the draft post (and so its
 *   task) and opens the task page on Write. Only once the task page exists (M1-T70), so
 *   Add New keeps working until then.
 */
class GatedPostTasks {

	/**
	 * The task page screen class (M1-T70); Add New redirects only when it exists.
	 */
	public const TASK_PAGE_SCREEN = 'EditorialOrbit\\Modules\\Plan\\Admin\\TaskPageScreen';

	/**
	 * Post link.
	 *
	 * @var PostLinker
	 */
	private PostLinker $linker;

	/**
	 * Tasks.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Activity log.
	 *
	 * @var ActivityLogger
	 */
	private ActivityLogger $activity;

	/**
	 * Build the hooks.
	 *
	 * @param PostLinker     $linker   Post link.
	 * @param TaskRepository $tasks    Tasks.
	 * @param ActivityLogger $activity Activity log.
	 */
	public function __construct( PostLinker $linker, TaskRepository $tasks, ActivityLogger $activity ) {
		$this->linker   = $linker;
		$this->tasks    = $tasks;
		$this->activity = $activity;
	}

	/**
	 * `wp_after_insert_post`: make sure a saved gated post has its task.
	 *
	 * @param mixed $post_id Post ID.
	 * @param mixed $post    Post.
	 */
	public function after_insert_post( $post_id, $post ): void {
		if ( ! $post instanceof WP_Post ) {
			return;
		}

		$origin = self::origin_of(
			defined( 'WP_IMPORTING' ) && WP_IMPORTING,
			( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || ( wp_is_serving_rest_request() && null !== rest_get_authenticated_app_password() )
		);

		$task = $this->linker->ensure_task( $post, $origin );
		if ( null !== $task ) {
			$this->adopt_title( $task, $post );
		}
	}

	/**
	 * The new task's `origin` (data-model §3.1): `import` while an importer runs (`WP_IMPORTING`),
	 * `rest` for a post another app sends (XML-RPC, or REST signed in with an application
	 * password, as ActivityLogger::detect_source() tells them apart), and `editor` for everything
	 * else: Posts › Add New, the block editor (REST with the browser's cookie), WP-CLI and
	 * other plugins calling `wp_insert_post()`.
	 *
	 * @param bool $importing Whether an importer is running.
	 * @param bool $remote    Whether another app sent the post.
	 */
	public static function origin_of( bool $importing, bool $remote ): string {
		if ( $importing ) {
			return 'import';
		}

		return $remote ? 'rest' : 'editor';
	}

	/**
	 * R96: an untitled task takes its post's title the first time the post has one. The task
	 * stores the empty title until then; lists show "Untitled" (Task::display_title()).
	 *
	 * @param Task    $task The task.
	 * @param WP_Post $post Its post.
	 */
	private function adopt_title( Task $task, WP_Post $post ): void {
		$title = mb_substr( trim( sanitize_text_field( $post->post_title ) ), 0, TaskService::TITLE_MAX );
		if ( '' !== trim( $task->title ) || '' === $title || $task->post_id !== $post->ID ) {
			return;
		}

		$this->tasks->update( $task->id, array( 'title' => $title ) );
		$this->tasks->forget();
		$after = $this->tasks->get( $task->id );
		if ( null === $after ) {
			return;
		}

		$this->activity->log(
			'task.updated',
			'task',
			$task->id,
			array(
				'before' => array( 'title' => $task->title ),
				'after'  => array( 'title' => $title ),
			)
		);

		/** This action is documented in TaskService::update(). */
		do_action( 'eorb_task_updated', $after, array( 'title' => array( $task->title, $title ) ), ActivityLogger::detect_source() );
	}

	/**
	 * `wp_insert_post_data`: `pending` on a gated type becomes `eorb-in-review`.
	 *
	 * @param mixed $data Slashed post data.
	 * @return mixed
	 */
	public function convert_pending( $data ) {
		if ( ! is_array( $data ) || ! isset( $data['post_status'], $data['post_type'] ) || 'pending' !== $data['post_status'] ) {
			return $data;
		}

		if ( is_string( $data['post_type'] ) && $this->linker->is_gated( $data['post_type'] ) ) {
			$data['post_status'] = StatusRegistry::post_status_of( StatusRegistry::IN_REVIEW );
		}

		return $data;
	}

	/**
	 * `load-post-new.php`: open the task page on Write instead of the block editor.
	 */
	public function on_post_new(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing on core's own screen.
		$post_type = isset( $_GET['post_type'] ) ? sanitize_key( wp_unslash( $_GET['post_type'] ) ) : 'post';

		if ( ! class_exists( self::TASK_PAGE_SCREEN ) ) {
			return;
		}

		$task = $this->start_from_add_new( $post_type, get_current_user_id() );
		if ( null === $task ) {
			return;
		}

		wp_safe_redirect( Url::task( $task->id, 'write' ) );
		exit;
	}

	/**
	 * Create the draft post (its task follows on `wp_after_insert_post`) for Add New. Null
	 * when the type isn't gated or the user can't create tasks and posts of it; core's Add New
	 * then runs as usual and the post gets its task on save.
	 *
	 * @param string $post_type Post type.
	 * @param int    $user_id   User.
	 */
	public function start_from_add_new( string $post_type, int $user_id ): ?Task {
		$type = get_post_type_object( $post_type );
		if ( null === $type || ! $this->linker->is_gated( $post_type ) || ! user_can( $user_id, 'eorb_create_tasks' ) || ! user_can( $user_id, $type->cap->create_posts ) ) {
			return null;
		}

		// Like core's Add New, the draft starts without a title or content; the task keeps the
		// empty title and shows "Untitled" until the writer types one (R96).
		add_filter( 'wp_insert_post_empty_content', '__return_false', 99 );
		try {
			$post_id = wp_insert_post(
				array(
					'post_type'   => $post_type,
					'post_status' => 'draft',
					'post_title'  => '',
					'post_author' => $user_id,
				),
				true
			);
		} finally {
			remove_filter( 'wp_insert_post_empty_content', '__return_false', 99 );
		}

		if ( is_wp_error( $post_id ) ) {
			return null;
		}

		$post = get_post( $post_id );

		return $post instanceof WP_Post ? $this->linker->ensure_task( $post, 'editor' ) : null;
	}
}
