<?php
/**
 * `GET /tasks/{id}/geo-score` (M4-T36, EO-AI-012, R621).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Geo;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The latest AI search readiness result for the task's current content
 * (`{score, band: good|ok|needs_work, checks[], words, content_hash, checked_at}`), computed
 * when missing. `eorb_view_task`; `404` for tasks the person can't see; `content: null`-like
 * `204`-free answer `{score: null}` when the task has no editor content (detached).
 */
final class GeoController extends RestController {

	/**
	 * Build the controller.
	 *
	 * @param GeoService     $service Service.
	 * @param TaskRepository $tasks   Tasks.
	 */
	public function __construct( private GeoService $service, private TaskRepository $tasks ) {
		parent::__construct();
	}

	/**
	 * Register the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/tasks/(?P<id>\d+)/geo-score',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => fn( WP_REST_Request $request ) => $this->authorize( 'eorb_view_plan', 'eorb_view_task', (int) $request->get_param( 'id' ) ),
					'args'                => array(
						'id' => array(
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
	 * `GET /tasks/{id}/geo-score`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		$task = $this->tasks->get( (int) $request->get_param( 'id' ) );
		if ( null === $task ) {
			return $this->not_found();
		}
		$result = $this->service->for_task( $task );

		return rest_ensure_response(
			$result ?? array(
				'score'  => null,
				'band'   => null,
				'checks' => array(),
			)
		);
	}
}
