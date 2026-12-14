<?php
/**
 * `POST /tasks/{id}/detach` and `POST /tasks/{id}/reattach` (EO-WF-031, SCR-WF-07).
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
use EditorialOrbit\Modules\Workflows\Editor\DetachService;
use EditorialOrbit\Support\Url;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Permissions: `eorb_detach_post` (administrators by default, `403` otherwise), a task the user
 * can see (`404` otherwise) and, when the task has a linked post, `edit_post` on it (re-attach
 * writes the post; detach hands it to the WordPress editor). The body is read in the callbacks,
 * after the permission check, so a signed-out call always answers `401`.
 *
 * - Detach `{reason}` → `{task, detached: {at, by, reason}, edit_url}`; `400 eorb_reason_required`
 *   (10–5,000 characters), `409 eorb_not_managed`.
 * - Re-attach `{confirm: true}` → `{task, version, warnings}`; `400 rest_invalid_param` without
 *   `confirm`, `409 eorb_not_detached`.
 */
final class DetachController extends RestController {

	/**
	 * Build the controller.
	 *
	 * @param DetachService        $service    Detach and re-attach.
	 * @param TaskRepository       $tasks      Tasks.
	 * @param TasksController|null $task_shape The Task shape (none: `{id}` only).
	 */
	public function __construct( private DetachService $service, private TaskRepository $tasks, private ?TasksController $task_shape = null ) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$id_arg = array(
			'id' => array(
				'type'              => 'integer',
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);

		register_rest_route(
			self::NAMESPACE,
			'/tasks/(?P<id>\d+)/detach',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'detach' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => $id_arg,
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/tasks/(?P<id>\d+)/reattach',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'reattach' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => $id_arg,
				),
			)
		);
	}

	/**
	 * `eorb_detach_post` + `eorb_view_task` + `edit_post` on the linked post.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function permissions_check( $request ) {
		$allowed = $this->authorize( 'eorb_detach_post', MetaCaps::VIEW_TASK, (int) $request['id'] );
		if ( true !== $allowed ) {
			return $allowed;
		}

		$task = $this->tasks->get( (int) $request['id'] );
		if ( null === $task ) {
			return $this->not_found();
		}
		if ( null !== $task->post_id && get_post( $task->post_id ) && ! current_user_can( 'edit_post', $task->post_id ) ) {
			return $this->forbidden();
		}

		return true;
	}

	/**
	 * `POST /tasks/{id}/detach`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function detach( $request ) {
		$reason = $request->get_param( 'reason' );

		return $this->with_task(
			$request,
			function ( Task $task ) use ( $request, $reason ): array {
				$result = $this->service->detach( $task, $reason, get_current_user_id() );
				$by     = get_userdata( $result['detached']['by'] );

				return array(
					'task'     => $this->shape( $task, $request ),
					'detached' => array(
						'at'     => $result['detached']['at'],
						'by'     => $by ? array(
							'id'   => $by->ID,
							'name' => $by->display_name,
						) : null,
						'reason' => $result['detached']['reason'],
					),
					'edit_url' => null === $task->post_id ? null : admin_url( 'post.php?post=' . $task->post_id . '&action=edit' ),
				);
			}
		);
	}

	/**
	 * `POST /tasks/{id}/reattach`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function reattach( $request ) {
		if ( ! in_array( $request->get_param( 'confirm' ), array( true, 1, '1', 'true' ), true ) ) {
			return $this->invalid_params( array( 'confirm' => __( 'Confirm that you want to edit this post in EditorialOrbit again.', 'editorialorbit' ) ) );
		}

		return $this->with_task(
			$request,
			function ( Task $task ) use ( $request ): array {
				$result = $this->service->reattach( $task, get_current_user_id() );
				$this->tasks->forget( $task->id );
				$fresh = $this->tasks->get( $task->id ) ?? $task;

				return array(
					'task'       => $this->shape( $fresh, $request ),
					'version'    => $result['version']?->version,
					'sync_state' => $result['sync']['sync_state'],
					'warnings'   => $result['warnings'],
					'edit_url'   => Url::task( $task->id, 'write' ),
				);
			}
		);
	}

	/**
	 * The Task shape after the change.
	 *
	 * @param Task            $task    Task.
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, mixed>
	 */
	private function shape( Task $task, $request ): array {
		return null === $this->task_shape ? array( 'id' => $task->id ) : $this->task_shape->prepare_one( $task, $request );
	}

	/**
	 * Load the task and run the callback, turning RestError into its WP_Error.
	 *
	 * @param WP_REST_Request $request  Request.
	 * @param callable        $callback Gets the Task.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @phpstan-param callable(Task): mixed $callback
	 * @return WP_REST_Response|WP_Error
	 */
	private function with_task( $request, callable $callback ) {
		$this->tasks->forget( (int) $request['id'] );
		$task = $this->tasks->get( (int) $request['id'] );
		if ( null === $task ) {
			return $this->not_found();
		}

		return $this->respond( static fn() => $callback( $task ) );
	}
}
