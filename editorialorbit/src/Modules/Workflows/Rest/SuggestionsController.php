<?php
/**
 * `POST /tasks/{id}/content/suggestions/decisions` (EO-WF-026, M1-T82): record accepted and
 * rejected suggested edits. The editor has already applied them in the doc and saved it with
 * `PUT /tasks/{id}/content`.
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
use EditorialOrbit\Modules\Workflows\Editor\SuggestionDecisions;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Permissions as saving the content: `eorb_view_plan` + `eorb_view_task` (`404` otherwise), then
 * `eorb_edit_task` and `edit_post` on the linked post (`403`). Answers `204`.
 */
final class SuggestionsController extends RestController {

	/**
	 * Decisions.
	 *
	 * @var SuggestionDecisions
	 */
	private SuggestionDecisions $decisions;

	/**
	 * Tasks.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Build the controller.
	 *
	 * @param SuggestionDecisions $decisions Decisions.
	 * @param TaskRepository      $tasks     Tasks.
	 */
	public function __construct( SuggestionDecisions $decisions, TaskRepository $tasks ) {
		parent::__construct();
		$this->decisions = $decisions;
		$this->tasks     = $tasks;
	}

	/**
	 * Register the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/tasks/(?P<id>\d+)/content/suggestions/decisions',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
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
	 * Viewer + `eorb_edit_task` + `edit_post` on the linked post.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function create_item_permissions_check( $request ) {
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
	 * `POST /tasks/{id}/content/suggestions/decisions` `{decisions: [{mark_id, decision, kind?,
	 * text?}]}` → `204`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		$task = $this->tasks->get( (int) $request['id'] );
		if ( ! $task instanceof Task ) {
			return $this->not_found();
		}

		$decisions = $request->get_param( 'decisions' );
		$result    = $this->respond(
			fn(): array => $this->decisions->decide( $task, $decisions, get_current_user_id() )
		);
		if ( $result instanceof WP_Error ) {
			return $result;
		}

		return new WP_REST_Response( null, 204 );
	}
}
