<?php
/**
 * `GET /tasks/{id}/reviews` (EO-WF-036, EO-WF-037; rest-api.md §4).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Reviewers;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Rest\RunController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * The reviewer rows of the task's current step with several reviewers (or of the latest one
 * that ran), for the Steps panel (M1-T115). `null` when the task's steps have none.
 */
final class ReviewsController extends RestController {

	/**
	 * Build the controller.
	 *
	 * @param ReviewService  $reviews Reviewer rows.
	 * @param RunController  $runs    The free run routes (their view permission check).
	 * @param TaskRepository $tasks   Tasks.
	 */
	public function __construct( private ReviewService $reviews, private RunController $runs, private TaskRepository $tasks ) {
		parent::__construct();
	}

	/**
	 * Register the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/tasks/(?P<id>\d+)/reviews',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this->runs, 'view_permissions_check' ),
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
	 * `GET /tasks/{id}/reviews` → `{step_id, step_run_id, review_mode, min_distinct_approvers,
	 * distinct_approvers, needs_second_person, reviewers: [...]}` or `null`.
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

		return $this->respond( fn() => $this->reviews->task_reviews( $task, get_current_user_id() ) );
	}
}
