<?php
/**
 * `POST /tasks/{id}/previews` (EO-WF-034, EO-WF-035; rest-api.md §4).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Rest;

use EditorialOrbit\Core\Capabilities\MetaCaps;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Editor\TaskPreview;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Creates or refreshes the task's preview copy on this site and answers a signed link:
 * `{preview_url, expires_at}`. `share: true` is "Share preview link" and logs
 * `preview.link_copied`. Needs `eorb_view_plan` and `eorb_view_task` (a task the user can't see
 * answers `404`, like every task route). `409 eorb_no_content` when the task has no content yet.
 */
final class PreviewsController extends RestController {

	/**
	 * Previews.
	 *
	 * @var TaskPreview
	 */
	private TaskPreview $previews;

	/**
	 * Tasks.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Build the controller.
	 *
	 * @param TaskPreview    $previews Previews.
	 * @param TaskRepository $tasks    Tasks.
	 */
	public function __construct( TaskPreview $previews, TaskRepository $tasks ) {
		parent::__construct();
		$this->previews = $previews;
		$this->tasks    = $tasks;
	}

	/**
	 * Register the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/tasks/(?P<id>\d+)/previews',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
					'args'                => array(
						'id'    => array(
							'type'              => 'integer',
							'minimum'           => 1,
							'sanitize_callback' => 'absint',
							'validate_callback' => 'rest_validate_request_arg',
						),
						'share' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
			)
		);
	}

	/**
	 * `eorb_view_plan` + `eorb_view_task`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function create_item_permissions_check( $request ) {
		return $this->authorize( 'eorb_view_plan', MetaCaps::VIEW_TASK, (int) $request['id'] );
	}

	/**
	 * `POST /tasks/{id}/previews` → `{preview_url, expires_at}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		$task = $this->tasks->get( (int) $request['id'] );
		if ( null === $task ) {
			return $this->not_found();
		}

		$share = in_array( $request['share'] ?? false, array( true, 1, '1', 'true' ), true );

		$response = $this->respond(
			function () use ( $task, $share ): array {
				$result = $this->previews->preview( $task, $share );

				return array(
					'preview_url' => $result['url'],
					'expires_at'  => gmdate( DATE_ATOM, $result['expires'] ),
				);
			}
		);
		if ( $response instanceof WP_REST_Response ) {
			$response->header( 'Cache-Control', 'no-store' );
		}

		return $response;
	}
}
