<?php
/**
 * Watch routes: `PUT|DELETE /tasks/{id}/watch`, `GET /tasks/{id}/watchers` (EO-PLAN-036).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Watchers\WatchService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Every route needs `eorb_view_task`; a task the user can't see answers `404 eorb_not_found`.
 */
final class WatchController extends RestController {

	/**
	 * Watch rules.
	 *
	 * @var WatchService
	 */
	private WatchService $service;

	/**
	 * Tasks.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Build the controller.
	 *
	 * @param WatchService   $service Watch rules.
	 * @param TaskRepository $tasks   Tasks.
	 */
	public function __construct( WatchService $service, TaskRepository $tasks ) {
		parent::__construct();
		$this->service = $service;
		$this->tasks   = $tasks;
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
			'/tasks/(?P<id>\d+)/watch',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'watch' ),
					'permission_callback' => array( $this, 'view_permissions_check' ),
					'args'                => $id_arg,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'unwatch' ),
					'permission_callback' => array( $this, 'view_permissions_check' ),
					'args'                => $id_arg,
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/tasks/(?P<id>\d+)/watchers',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'view_permissions_check' ),
					'args'                => $id_arg,
				),
			)
		);
	}

	/**
	 * `eorb_view_task` on the task.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function view_permissions_check( $request ) {
		return $this->authorize( 'eorb_view_plan', 'eorb_view_task', (int) $request->get_param( 'id' ) );
	}

	/**
	 * `PUT /tasks/{id}/watch` → `{watching: true, watcher_count}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function watch( $request ) {
		$task = $this->tasks->get( (int) $request->get_param( 'id' ) );
		if ( null === $task ) {
			return $this->not_found();
		}

		return rest_ensure_response( $this->service->watch( $task->id, get_current_user_id() ) );
	}

	/**
	 * `DELETE /tasks/{id}/watch` → `{watching: false, watcher_count}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function unwatch( $request ) {
		$task = $this->tasks->get( (int) $request->get_param( 'id' ) );
		if ( null === $task ) {
			return $this->not_found();
		}

		return rest_ensure_response( $this->service->unwatch( $task->id, get_current_user_id() ) );
	}

	/**
	 * `GET /tasks/{id}/watchers` → `[{id, name, avatar, source}]`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		$task = $this->tasks->get( (int) $request->get_param( 'id' ) );
		if ( null === $task ) {
			return $this->not_found();
		}

		return rest_ensure_response( $this->service->watchers( $task->id ) );
	}
}
