<?php
/**
 * `GET /editor/{post_id}` (rest-api.md §4; EO-WF-005, EO-WF-032).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Rest;

use EditorialOrbit\Core\Capabilities\MetaCaps;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Plan\Rest\TasksController;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Editor\ManagedPostGuard;
use EditorialOrbit\Modules\Workflows\Gate\GateResult;
use EditorialOrbit\Modules\Workflows\Gate\PublishGate;
use EditorialOrbit\Support\Url;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * What the block editor needs for a post edited in WordPress instead (M1-T35): the post's task
 * and run (for the Steps panel and the checklist of the "EditorialOrbit" sidebar) and the
 * approval check for this user (for the locked Publish button). The sidebar asks again every
 * 30 seconds, on window focus and after each save, so another person's approval unlocks
 * Publish without a reload (EO-WF-005 AC4).
 *
 * Who may call it: `edit_post` on the post (401 signed out, 403 without `edit_posts` or
 * `edit_post`, 404 for a post that doesn't exist). `task` and `run` are `null` for people who
 * can't see the task, so nothing about it leaks; the approval check is still given, because it
 * decides their Publish button.
 *
 * `gate`: `{applies, passed, reasons[], labels{}, can_publish, lock_message}`. The check is the
 * publish gate itself (`PublishGate::evaluate()` on the `ui` path), so the lock and the server
 * refusal never disagree; it doesn't apply to post types without steps or to posts already
 * published (updates aren't gated, WF rule 8).
 */
final class EditorController extends RestController {

	/**
	 * Build the controller.
	 *
	 * @param TaskRepository   $tasks      Tasks.
	 * @param PublishGate      $gate       The publish gate.
	 * @param ManagedPostGuard $guard      Managed and moved posts.
	 * @param TasksController  $task_shape The Task shape.
	 * @param RunController    $runs       The Run shape.
	 */
	public function __construct( private TaskRepository $tasks, private PublishGate $gate, private ManagedPostGuard $guard, private TasksController $task_shape, private RunController $runs ) {
		parent::__construct();
	}

	/**
	 * Register the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/editor/(?P<post_id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(
						'post_id' => array(
							'type'              => 'integer',
							'minimum'           => 1,
							'sanitize_callback' => 'absint',
							'validate_callback' => 'rest_validate_request_arg',
						),
					),
				),
			)
		);
	}

	/**
	 * Signed in (else 401), `edit_posts` (else 403), the post exists (else 404), then
	 * `edit_post` on it (else 403).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function permissions_check( $request ) {
		if ( ! is_user_logged_in() || ! current_user_can( 'edit_posts' ) ) {
			return $this->forbidden();
		}

		$post_id = (int) $request->get_param( 'post_id' );
		if ( $post_id <= 0 || null === get_post( $post_id ) ) {
			return $this->not_found();
		}

		return current_user_can( 'edit_post', $post_id ) ? true : $this->forbidden();
	}

	/**
	 * `GET /editor/{post_id}` → `{task, run, gate, managed, detached, task_page_url}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		$post = get_post( (int) $request->get_param( 'post_id' ) );
		if ( ! $post instanceof WP_Post ) {
			return $this->not_found();
		}

		$this->tasks->forget();
		$task     = $this->guard->task_of( $post->ID );
		$can_view = null !== $task && current_user_can( MetaCaps::VIEW_TASK, $task->id );
		$gate     = $this->gate->evaluate( $post, get_current_user_id(), 'ui', (string) $post->post_status );
		$detached = '' !== (string) get_post_meta( $post->ID, ManagedPostGuard::DETACHED_META, true );

		return rest_ensure_response(
			array(
				'task'          => $can_view ? $this->task_shape->prepare_one( $task, $request ) : null,
				'run'           => $can_view ? $this->runs->prepare_run( $task ) : null,
				'gate'          => self::gate_shape( $gate ),
				'managed'       => $this->guard->is_managed( $post->ID ),
				'detached'      => $detached,
				'task_page_url' => $can_view ? Url::task( $task->id, 'write' ) : null,
				'can'           => array(
					'reattach' => $can_view && $detached && self::can_reattach( $task, $post ),
				),
			)
		);
	}

	/**
	 * The approval check as the editor shows it.
	 *
	 * @param GateResult $gate Result.
	 * @return array{applies: bool, passed: bool, reasons: list<string>, labels: array<string, string>, can_publish: bool, lock_message: string}
	 */
	public static function gate_shape( GateResult $gate ): array {
		return array(
			'applies'      => $gate->applies,
			'passed'       => $gate->passed(),
			'reasons'      => $gate->reasons(),
			'labels'       => $gate->labels(),
			'can_publish'  => $gate->passed(),
			'lock_message' => $gate->passed() ? '' : $gate->message(),
		);
	}

	/**
	 * Whether the user may move the post back to EditorialOrbit (`POST /tasks/{id}/reattach`).
	 *
	 * @param Task    $task Task.
	 * @param WP_Post $post Post.
	 */
	private static function can_reattach( Task $task, WP_Post $post ): bool {
		return current_user_can( 'eorb_detach_post' ) && current_user_can( 'edit_post', $post->ID ) && $task->post_id === $post->ID;
	}
}
