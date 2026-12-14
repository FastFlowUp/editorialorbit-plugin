<?php
/**
 * `POST /editor/{post_id}/checklist` (rest-api.md §4; EO-WF-015).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Re-evaluates a task's checklist against unsaved editor state, so the checklist panel follows
 * the text as it is typed (EO-WF-015 AC4: within 2 seconds; the panel waits 1.5 s after the
 * last change). The EditorialOrbit editor sends `task_id` and its `doc` (post ID 0 when the
 * task has no post yet); the block editor sends the post's `content` HTML.
 *
 * Who may call it: `edit_post` on the post, or `eorb_edit_task` on a task without a post.
 * Nothing is saved.
 */
final class ChecklistController extends RestController {

	/**
	 * Longest HTML or title accepted, in characters.
	 */
	private const MAX_TEXT = 2000000;

	/**
	 * Checklists.
	 *
	 * @var ChecklistService
	 */
	private ChecklistService $checklist;

	/**
	 * Tasks.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Build the controller.
	 *
	 * @param ChecklistService $checklist Checklists.
	 * @param TaskRepository   $tasks     Tasks.
	 */
	public function __construct( ChecklistService $checklist, TaskRepository $tasks ) {
		parent::__construct();
		$this->checklist = $checklist;
		$this->tasks     = $tasks;
	}

	/**
	 * Register the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/editor/(?P<post_id>\d+)/checklist',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'evaluate' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
			)
		);
	}

	/**
	 * Authorize first, then find: signed in (else 401); someone who can't edit posts, or (post
	 * 0) can't view the Plan, gets 403; then `edit_post` on the post, or `eorb_edit_task` on the
	 * task. A post or task that doesn't exist, or can't be seen, is `404` after that.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return $this->forbidden();
		}

		$post_id = (int) $request->get_param( 'post_id' );
		if ( $post_id > 0 ) {
			if ( ! current_user_can( 'edit_posts' ) ) {
				return $this->forbidden();
			}
			if ( null === get_post( $post_id ) ) {
				return $this->not_found();
			}

			return current_user_can( 'edit_post', $post_id ) ? true : $this->forbidden();
		}

		if ( ! current_user_can( 'eorb_view_plan' ) ) {
			return $this->forbidden();
		}
		$task_id = $request->get_param( 'task_id' );
		if ( ! is_numeric( $task_id ) || (int) $task_id <= 0 ) {
			return $this->not_found();
		}

		return $this->authorize( 'eorb_view_plan', 'eorb_edit_task', (int) $task_id );
	}

	/**
	 * `POST /editor/{post_id}/checklist` → `{rules:[{rule, label, mode, when, status, passed, detail, fix}]}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function evaluate( $request ) {
		$task = $this->task_for( $request );
		if ( $task instanceof WP_Error ) {
			return $task;
		}

		$changes = $this->changes( $request );
		if ( $changes instanceof WP_Error ) {
			return $changes;
		}

		return rest_ensure_response( array( 'rules' => null === $task ? array() : $this->checklist->check( $task, null, $changes ) ) );
	}

	/**
	 * The task: `task_id` (which must own the post, when one is given), else the post's task.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return Task|WP_Error|null Null when the post has no task (nothing to check).
	 */
	private function task_for( WP_REST_Request $request ) {
		$post_id = (int) $request->get_param( 'post_id' );
		$task_id = $request->get_param( 'task_id' );

		if ( null !== $task_id && '' !== $task_id ) {
			if ( ! is_numeric( $task_id ) ) {
				return $this->invalid_params( array( 'task_id' => __( 'Send a task ID.', 'editorialorbit' ) ) );
			}
			$task = $this->tasks->get( (int) $task_id );
			if ( null === $task || ! current_user_can( 'eorb_view_task', $task->id ) || ( $post_id > 0 && $task->post_id !== $post_id ) ) {
				return $this->not_found();
			}

			return $task;
		}

		return $this->tasks->find_by_post( $post_id );
	}

	/**
	 * Unsaved editor state → ChecklistSubject changes.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, mixed>|WP_Error
	 */
	private function changes( WP_REST_Request $request ) {
		$changes = array();
		$errors  = array();

		$doc = $request->get_param( 'doc' );
		if ( null !== $doc ) {
			if ( ! is_array( $doc ) || 'doc' !== ( $doc['type'] ?? null ) ) {
				$errors['doc'] = __( 'Send the editor’s document.', 'editorialorbit' );
			} else {
				$changes['doc']  = $doc;
				$changes['html'] = null;
			}
		}

		$content = $request->get_param( 'content' );
		if ( null !== $content && null === $doc ) {
			if ( ! is_string( $content ) || mb_strlen( $content ) > self::MAX_TEXT ) {
				$errors['content'] = __( 'Send the post’s text.', 'editorialorbit' );
			} else {
				$changes['html'] = $content;
				$changes['doc']  = null;
			}
		}

		foreach ( array( 'title', 'excerpt' ) as $key ) {
			$value = $request->get_param( $key );
			if ( null === $value ) {
				continue;
			}
			if ( ! is_string( $value ) || mb_strlen( $value ) > 10000 ) {
				$errors[ $key ] = __( 'Send text.', 'editorialorbit' );
				continue;
			}
			$changes[ $key ] = $value;
		}

		$media = $request->get_param( 'featured_media' );
		if ( null !== $media ) {
			if ( ! is_numeric( $media ) || (int) $media < 0 ) {
				$errors['featured_media'] = __( 'Send an image ID.', 'editorialorbit' );
			} else {
				$id                            = (int) $media;
				$changes['featured_image_id']  = $id > 0 ? $id : null;
				$changes['featured_image_alt'] = $id > 0 ? (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) : '';
			}
		}

		$meta = $request->get_param( 'meta' );
		if ( null !== $meta ) {
			if ( ! is_array( $meta ) ) {
				$errors['meta'] = __( 'Send the fields as an object.', 'editorialorbit' );
			} else {
				foreach ( array( 'description', 'focus_keyword' ) as $key ) {
					if ( is_string( $meta[ $key ] ?? null ) ) {
						$changes[ $key ] = mb_substr( $meta[ $key ], 0, 1000 );
					}
				}
			}
		}

		return array() === $errors ? $changes : $this->invalid_params( $errors );
	}
}
