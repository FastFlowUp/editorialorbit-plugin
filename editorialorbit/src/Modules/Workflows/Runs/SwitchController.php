<?php
/**
 * Pro's `POST /tasks/{id}/run/switch` ("Change steps", EO-WF-023, EO-WF-009, EO-WF-014).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Runs;

use EditorialOrbit\Core\Capabilities\MetaCaps;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Rest\RunController;
use EditorialOrbit\Modules\Workflows\Runs\WorkflowService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Registered with `override` after the free RunController, which answers the route with
 * `403 eorb_requires_pro` without Pro. Permissions (rest-api.md §4): `eorb_view_plan`, the
 * task's `eorb_view_task` (else `404`) and `eorb_edit_task`; a Published task only for
 * administrators (`manage_options`). A Scheduled task answers `409 eorb_unschedule_first`.
 * The body needs `workflow_id` and `confirm: true` (`409 eorb_confirm_required`: the dialog
 * says the current run closes and approvals don't carry over).
 */
final class SwitchController extends RestController {

	/**
	 * Runs.
	 *
	 * @var WorkflowService
	 */
	private WorkflowService $workflows;

	/**
	 * The free run routes (permissions and the `{task, run}` shape).
	 *
	 * @var RunController
	 */
	private RunController $runs;

	/**
	 * Tasks.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Build the controller.
	 *
	 * @param WorkflowService $workflows Runs.
	 * @param RunController   $runs      The free run routes.
	 * @param TaskRepository  $tasks     Tasks.
	 */
	public function __construct( WorkflowService $workflows, RunController $runs, TaskRepository $tasks ) {
		parent::__construct();
		$this->workflows = $workflows;
		$this->runs      = $runs;
		$this->tasks     = $tasks;
	}

	/**
	 * Register the route, replacing the free plugin's Pro-required answer.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/tasks/(?P<id>\d+)/run/switch',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'switch_workflow' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(
						'id' => array(
							'type'              => 'integer',
							'minimum'           => 1,
							'sanitize_callback' => 'absint',
							'validate_callback' => 'rest_validate_request_arg',
						),
					),
				),
			),
			true
		);
	}

	/**
	 * Viewer + `eorb_edit_task`; Published: administrators only.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function permissions_check( $request ) {
		$allowed = $this->runs->view_permissions_check( $request );
		if ( true !== $allowed ) {
			return $allowed;
		}

		$task = $this->tasks->get( (int) $request->get_param( 'id' ) );
		if ( null === $task ) {
			return $this->not_found();
		}

		return self::may_switch( $task ) ? true : $this->forbidden();
	}

	/**
	 * Whether the current user may switch the task's workflow: `eorb_edit_task`, and for a
	 * Published task `manage_options` (EO-WF-023 AC3). A Scheduled task is still offered, so
	 * the Steps panel can say "Unschedule first".
	 *
	 * @param Task $task Task.
	 */
	public static function may_switch( Task $task ): bool {
		if ( ! current_user_can( MetaCaps::EDIT_TASK, $task->id ) ) {
			return false;
		}

		return StatusRegistry::PUBLISHED !== $task->status || current_user_can( 'manage_options' );
	}

	/**
	 * `POST /tasks/{id}/run/switch` `{workflow_id, confirm: true}` → `{task, run}`: the old run
	 * closed `switched`, the new one at step 1.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function switch_workflow( $request ) {
		$workflow_id = $request->get_param( 'workflow_id' );
		if ( ! is_numeric( $workflow_id ) || (int) $workflow_id <= 0 ) {
			return $this->invalid_params( array( 'workflow_id' => __( 'Choose a set of steps.', 'editorialorbit' ) ) );
		}
		if ( ! in_array( $request->get_param( 'confirm' ), array( true, 'true', '1', 1 ), true ) ) {
			return $this->error( 'eorb_confirm_required', __( 'Confirm the change: the current steps close and approvals don\'t carry over.', 'editorialorbit' ), 409, array( 'field' => 'confirm' ) );
		}

		$task = $this->tasks->get( (int) $request->get_param( 'id' ) );
		if ( null === $task ) {
			return $this->not_found();
		}

		return $this->respond(
			fn(): array => $this->runs->task_and_run( $this->workflows->switch_workflow( $task, (int) $workflow_id ), $request )
		);
	}
}
