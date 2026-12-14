<?php
/**
 * `PUT|DELETE /tasks/{id}/featured-image` (R66, EO-WF-039).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Rest;

use EditorialOrbit\Core\Capabilities\MetaCaps;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Editor\ContentService;
use EditorialOrbit\Modules\Workflows\Editor\FeaturedImage\FeaturedImageService;
use EditorialOrbit\Support\Dates;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Both routes need `eorb_view_plan` and `eorb_view_task` (a task the user can't see answers
 * `404`), then `eorb_edit_task` and, with a linked post, `edit_post` on it (`403`), exactly like
 * saving the content. The body is checked in the callbacks, after the permission check, so a
 * signed-out call always answers `401`. The image itself is read with `GET /tasks/{id}/content`
 * (`featured_image`).
 */
final class FeaturedImageController extends RestController {

	/**
	 * Featured image rules.
	 *
	 * @var FeaturedImageService
	 */
	private FeaturedImageService $service;

	/**
	 * Tasks.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Build the controller.
	 *
	 * @param FeaturedImageService $service Featured image rules.
	 * @param TaskRepository       $tasks   Tasks.
	 */
	public function __construct( FeaturedImageService $service, TaskRepository $tasks ) {
		parent::__construct();
		$this->service = $service;
		$this->tasks   = $tasks;
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/tasks/(?P<id>\d+)/featured-image',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => self::id_arg(),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => self::id_arg(),
				),
			)
		);
	}

	/**
	 * Viewer (`eorb_view_plan` + `eorb_view_task`), then `eorb_edit_task` + `edit_post` on the
	 * linked post.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function update_item_permissions_check( $request ) {
		$allowed = $this->authorize( 'eorb_view_plan', MetaCaps::VIEW_TASK, (int) $request['id'] );
		if ( true !== $allowed ) {
			return $allowed;
		}

		$task = $this->tasks->get( (int) $request['id'] );
		if ( null === $task ) {
			return $this->not_found();
		}

		return ContentService::can_edit( $task, get_current_user_id() ) ? true : $this->forbidden();
	}

	/**
	 * `PUT /tasks/{id}/featured-image` → `FeaturedImage`. Body: `attachment_id`, `alt` (1–250),
	 * `caption?` (≤ 500, links only), `source?` (`library|upload|link|ai|edit`),
	 * `save_to_attachment?`; or only `undo_token` from a Remove (puts the removed image back).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$input = array();
		foreach ( array( 'attachment_id', 'alt', 'caption', 'source', 'save_to_attachment', 'undo_token' ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$input[ $key ] = $request->get_param( $key );
			}
		}

		return $this->with_task(
			$request,
			function ( Task $task ) use ( $input ): array {
				$this->service->set( $task, $input );

				return $this->service->shape_for_task( $task ) ?? array();
			}
		);
	}

	/**
	 * `DELETE /tasks/{id}/featured-image` → `{featured_image: null, undo_token, undo_expires_at}`
	 * (8 s; Undo sends `PUT {undo_token}`).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		return $this->with_task(
			$request,
			function ( Task $task ): array {
				$result = $this->service->remove( $task );

				return array(
					'featured_image'  => null,
					'undo_token'      => $result['undo_token'],
					'undo_expires_at' => null === $result['undo_expires_at'] ? null : Dates::to_iso( gmdate( 'Y-m-d H:i:s', $result['undo_expires_at'] ) ),
				);
			}
		);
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

	/**
	 * The `id` route argument.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function id_arg(): array {
		return array(
			'id' => array(
				'type'              => 'integer',
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
	}
}
