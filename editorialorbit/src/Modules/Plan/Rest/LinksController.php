<?php
/**
 * Links routes: `GET|POST /tasks/{id}/links`, `DELETE /tasks/{id}/links/{link_id}` (EO-PLAN-037).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Plan\Links\LinkService;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Read: `eorb_view_task`. Add and remove: `eorb_edit_task` on the task, and the linked task must
 * be one the user can view. Required fields are checked in the callbacks, after the permission
 * check, so a signed-out call always answers 401.
 */
final class LinksController extends RestController {

	/**
	 * Link rules.
	 *
	 * @var LinkService
	 */
	private LinkService $service;

	/**
	 * Tasks.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Build the controller.
	 *
	 * @param LinkService    $service Link rules.
	 * @param TaskRepository $tasks   Tasks.
	 */
	public function __construct( LinkService $service, TaskRepository $tasks ) {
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
			'/tasks/(?P<id>\d+)/links',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'view_permissions_check' ),
					'args'                => $id_arg,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'edit_permissions_check' ),
					'args'                => $id_arg + array(
						'linked_task_id' => array( 'type' => 'integer' ),
						'type'           => array( 'type' => 'string' ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/tasks/(?P<id>\d+)/links/(?P<link_id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'edit_permissions_check' ),
					'args'                => $id_arg + array(
						'link_id' => array(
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
	 * `eorb_edit_task` on the task; a task the user can't view answers 404.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function edit_permissions_check( $request ) {
		$id      = (int) $request->get_param( 'id' );
		$visible = $this->authorize( 'eorb_view_plan', 'eorb_view_task', $id );
		if ( true !== $visible ) {
			return $visible;
		}

		return current_user_can( 'eorb_edit_task', $id ) ? true : $this->forbidden();
	}

	/**
	 * `GET /tasks/{id}/links` → `{depends_on: [...], blocks: [...], related: [...]}`.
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

		return rest_ensure_response( $this->service->grouped( $task ) );
	}

	/**
	 * `POST /tasks/{id}/links` → `201 {link}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		$task = $this->tasks->get( (int) $request->get_param( 'id' ) );
		if ( null === $task ) {
			return $this->not_found();
		}

		$linked = (int) $request->get_param( 'linked_task_id' );
		$type   = $request->get_param( 'type' );
		$errors = array();
		if ( $linked <= 0 ) {
			$errors['linked_task_id'] = __( 'Choose a task to link.', 'editorialorbit' );
		}
		if ( ! is_string( $type ) || ! in_array( $type, LinkService::TYPES, true ) ) {
			$errors['type'] = __( 'Choose Depends on, Blocks or Related.', 'editorialorbit' );
		}
		if ( array() !== $errors ) {
			return $this->invalid_params( $errors );
		}
		if ( ! current_user_can( 'eorb_view_task', $linked ) ) {
			return $this->not_found();
		}

		$response = $this->respond( fn(): array => $this->service->add( $task, $linked, (string) $type ) );
		if ( $response instanceof WP_REST_Response ) {
			$response->set_status( 201 );
		}

		return $response;
	}

	/**
	 * `DELETE /tasks/{id}/links/{link_id}` → `{deleted: true}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$task = $this->tasks->get( (int) $request->get_param( 'id' ) );
		if ( null === $task || ! $this->service->remove( $task, (int) $request->get_param( 'link_id' ) ) ) {
			return $this->not_found();
		}

		return rest_ensure_response( array( 'deleted' => true ) );
	}
}
