<?php
/**
 * Task files routes: `GET|POST /tasks/{id}/attachments`,
 * `DELETE /tasks/{id}/attachments/{attachment_row_id}` (EO-PLAN-035).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Plan\Attachments\AttachmentService;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Read: `eorb_view_task`. Add: `eorb_edit_task` + `upload_files`. Remove: `eorb_edit_task`.
 * `POST` takes `attachment_ids` (existing media) or a multipart `file` (upload).
 */
final class AttachmentsController extends RestController {

	/**
	 * Attachment rules.
	 *
	 * @var AttachmentService
	 */
	private AttachmentService $service;

	/**
	 * Tasks.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Build the controller.
	 *
	 * @param AttachmentService $service Attachment rules.
	 * @param TaskRepository    $tasks   Tasks.
	 */
	public function __construct( AttachmentService $service, TaskRepository $tasks ) {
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
			'/tasks/(?P<id>\d+)/attachments',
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
					'permission_callback' => array( $this, 'upload_permissions_check' ),
					'args'                => $id_arg + array(
						'attachment_ids' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'integer' ),
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/tasks/(?P<id>\d+)/attachments/(?P<attachment_row_id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'edit_permissions_check' ),
					'args'                => $id_arg + array(
						'attachment_row_id' => array(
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
	 * `eorb_edit_task` + `upload_files`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function upload_permissions_check( $request ) {
		$allowed = $this->edit_permissions_check( $request );
		if ( true !== $allowed ) {
			return $allowed;
		}

		return current_user_can( 'upload_files' ) ? true : $this->forbidden();
	}

	/**
	 * `GET /tasks/{id}/attachments` → `[Attachment]`.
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

		return rest_ensure_response( $this->service->list( 'task', $task->id ) );
	}

	/**
	 * `POST /tasks/{id}/attachments` → `201 [Attachment]`.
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

		$files = $request->get_file_params();
		$file  = isset( $files['file'] ) && is_array( $files['file'] ) ? $files['file'] : null;
		$ids   = $request->get_param( 'attachment_ids' );

		if ( null === $file && ( ! is_array( $ids ) || array() === $ids ) ) {
			return $this->invalid_params( array( 'file' => __( 'Upload a file or choose one from the Media Library.', 'editorialorbit' ) ) );
		}

		$response = $this->respond(
			fn(): array => null !== $file
				? $this->service->upload( 'task', $task->id, $file )
				: $this->service->attach_existing( 'task', $task->id, array_map( 'intval', (array) $ids ) )
		);
		if ( $response instanceof WP_REST_Response ) {
			$response->set_status( 201 );
		}

		return $response;
	}

	/**
	 * `DELETE /tasks/{id}/attachments/{attachment_row_id}` → `{deleted: true}` (media kept).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$task = $this->tasks->get( (int) $request->get_param( 'id' ) );
		if ( null === $task || ! $this->service->remove( 'task', $task->id, (int) $request->get_param( 'attachment_row_id' ) ) ) {
			return $this->not_found();
		}

		return rest_ensure_response( array( 'deleted' => true ) );
	}
}
