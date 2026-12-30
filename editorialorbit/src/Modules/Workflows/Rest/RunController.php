<?php
/**
 * Run routes: `GET /tasks/{id}/run` and the step actions submit, withdraw, approve (with an
 * 8-second Undo), undo-approve, request-changes ("Ask for changes"), complete, reassign and
 * reopen (EO-WF-002, EO-WF-003, EO-WF-010, EO-WF-016, EO-WF-022). Send back, skip and switch
 * (EO-WF-011, EO-WF-012, EO-WF-023) come with the multi-step engine (MultiStepExtension).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Rest;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Modules\Plan\Comments\CommentService;
use EditorialOrbit\Modules\Plan\Comments\Rest\CommentsController;
use EditorialOrbit\Modules\Plan\Rest\TasksController;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistRegistry;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistService;
use EditorialOrbit\Modules\Workflows\Gate\OverrideService;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Runs\StepRun;
use EditorialOrbit\Modules\Workflows\Runs\WorkflowService;
use EditorialOrbit\Modules\Workflows\Templates\Step;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;
use EditorialOrbit\Support\Dates;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Permissions (rest-api.md §4, capabilities.md): every route needs `eorb_view_plan` and the
 * task's `eorb_view_task` (a task the user can't see answers `404`). Then submit needs
 * `eorb_act_on_step`; withdraw the task's author or `eorb_edit_all_tasks`; approve,
 * request-changes and undo-approve `eorb_approve` (the service checks `eorb_approve_task` and
 * answers `eorb_not_approver` / `eorb_self_approval`); complete `eorb_act_on_step` (and, on an
 * approval step, what approve needs); reassign `eorb_act_on_step`; reopen `eorb_reopen_run`;
 * `gate/override` `eorb_override_gate` (R19). Body params
 * are checked in the callbacks, after the permission check, so a signed-out call always gets `401`.
 */
final class RunController extends RestController {

	/**
	 * Workflow service.
	 *
	 * @var WorkflowService
	 */
	private WorkflowService $workflows;

	/**
	 * Templates (for the workflow name and version).
	 *
	 * @var WorkflowRepository
	 */
	private WorkflowRepository $templates;

	/**
	 * Tasks.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * The Task shape.
	 *
	 * @var TasksController
	 */
	private TasksController $task_shape;

	/**
	 * Comments (Ask for changes posts one).
	 *
	 * @var CommentService
	 */
	private CommentService $comments;

	/**
	 * The Comment shape.
	 *
	 * @var CommentsController|null
	 */
	private ?CommentsController $comment_shape;

	/**
	 * Jobs.
	 *
	 * @var JobScheduler|null
	 */
	private ?JobScheduler $jobs;

	/**
	 * Publish without approval (M1-T39).
	 *
	 * @var OverrideService|null
	 */
	private ?OverrideService $override;

	/**
	 * Checklist rules for `gate.checklist` (EO-WF-015).
	 *
	 * @var ChecklistService|null
	 */
	private ?ChecklistService $checklist;

	/**
	 * Build the controller.
	 *
	 * @param WorkflowService         $workflows     Workflow service.
	 * @param WorkflowRepository      $templates     Templates.
	 * @param TaskRepository          $tasks         Tasks.
	 * @param TasksController         $task_shape    The Task shape.
	 * @param CommentService          $comments      Comments.
	 * @param CommentsController|null $comment_shape The Comment shape.
	 * @param JobScheduler|null       $jobs          Jobs.
	 * @param OverrideService|null    $override      Publish without approval.
	 * @param ChecklistService|null   $checklist     Checklist rules (EO-WF-015).
	 */
	public function __construct( WorkflowService $workflows, WorkflowRepository $templates, TaskRepository $tasks, TasksController $task_shape, CommentService $comments, ?CommentsController $comment_shape = null, ?JobScheduler $jobs = null, ?OverrideService $override = null, ?ChecklistService $checklist = null ) {
		parent::__construct();
		$this->checklist     = $checklist;
		$this->workflows     = $workflows;
		$this->templates     = $templates;
		$this->tasks         = $tasks;
		$this->task_shape    = $task_shape;
		$this->comments      = $comments;
		$this->comment_shape = $comment_shape;
		$this->jobs          = $jobs;
		$this->override      = $override;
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
			'/tasks/(?P<id>\d+)/run',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'view_permissions_check' ),
					'args'                => $id_arg,
				),
			)
		);

		$actions = array(
			'submit'          => array( 'submit', 'submit_permissions_check' ),
			'withdraw'        => array( 'withdraw', 'withdraw_permissions_check' ),
			'approve'         => array( 'approve', 'approve_permissions_check' ),
			'undo-approve'    => array( 'undo_approve', 'approve_permissions_check' ),
			'request-changes' => array( 'request_changes', 'approve_permissions_check' ),
			'complete'        => array( 'complete', 'submit_permissions_check' ),
			'reassign'        => array( 'reassign', 'submit_permissions_check' ),
			'reopen'          => array( 'reopen', 'reopen_permissions_check' ),
		);
		foreach ( $actions as $path => list( $callback, $permission ) ) {
			register_rest_route(
				self::NAMESPACE,
				'/tasks/(?P<id>\d+)/run/' . $path,
				array(
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => array( $this, $callback ),
						'permission_callback' => array( $this, $permission ),
						'args'                => $id_arg,
					),
				)
			);
		}

		if ( null !== $this->override ) {
			register_rest_route(
				self::NAMESPACE,
				'/tasks/(?P<id>\d+)/gate/override',
				array(
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => array( $this, 'override_gate' ),
						'permission_callback' => array( $this, 'override_permissions_check' ),
						'args'                => $id_arg,
					),
				)
			);
		}
	}

	// Permissions.

	/**
	 * `eorb_view_plan` + `eorb_view_task`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function view_permissions_check( $request ) {
		return $this->authorize( 'eorb_view_plan', 'eorb_view_task', (int) $request->get_param( 'id' ) );
	}

	/**
	 * Viewer + `eorb_act_on_step` on the task's current step.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function submit_permissions_check( $request ) {
		$allowed = $this->view_permissions_check( $request );
		if ( true !== $allowed ) {
			return $allowed;
		}

		return current_user_can( 'eorb_act_on_step', (int) $request->get_param( 'id' ) ) ? true : $this->forbidden();
	}

	/**
	 * Viewer + the task's author or `eorb_edit_all_tasks`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function withdraw_permissions_check( $request ) {
		$allowed = $this->view_permissions_check( $request );
		if ( true !== $allowed ) {
			return $allowed;
		}

		$task = $this->tasks->get( (int) $request->get_param( 'id' ) );
		if ( null === $task ) {
			return $this->not_found();
		}

		return self::can_withdraw( $task ) ? true : $this->forbidden();
	}

	/**
	 * Viewer + `eorb_approve`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function approve_permissions_check( $request ) {
		$allowed = $this->view_permissions_check( $request );
		if ( true !== $allowed ) {
			return $allowed;
		}

		return current_user_can( 'eorb_approve' ) ? true : $this->forbidden();
	}

	/**
	 * Viewer + `eorb_reopen_run`: the last step's assignee or `eorb_edit_all_tasks` (EO-WF-022).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function reopen_permissions_check( $request ) {
		$allowed = $this->view_permissions_check( $request );
		if ( true !== $allowed ) {
			return $allowed;
		}

		return current_user_can( 'eorb_reopen_run', (int) $request->get_param( 'id' ) ) ? true : $this->forbidden();
	}

	/**
	 * Viewer + `eorb_override_gate` (administrators only by default, R19).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function override_permissions_check( $request ) {
		$allowed = $this->view_permissions_check( $request );
		if ( true !== $allowed ) {
			return $allowed;
		}

		return current_user_can( OverrideService::CAPABILITY ) ? true : $this->forbidden();
	}

	// Routes.

	/**
	 * `GET /tasks/{id}/run` → `Run`, or `null` when the task has no run (not gated).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		return $this->with_task(
			$request,
			function ( Task $task ) {
				$this->workflows->finalize_due( $task );
				$this->workflows->start_missing( $task );

				return $this->prepare_run( $this->fresh( $task ) );
			}
		);
	}

	/**
	 * `POST /tasks/{id}/run/submit` → `{task, run}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function submit( $request ) {
		return $this->with_task(
			$request,
			fn( Task $task ): array => $this->task_and_run( $this->workflows->submit( $task ), $request )
		);
	}

	/**
	 * `POST /tasks/{id}/run/withdraw` → `{task, run}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function withdraw( $request ) {
		return $this->with_task(
			$request,
			fn( Task $task ): array => $this->task_and_run( $this->workflows->withdraw( $task ), $request )
		);
	}

	/**
	 * `POST /tasks/{id}/run/approve` → `{task, run, undo_token, undo_expires_at, scheduled_at}`.
	 * The gate and the `approved` notification wait for `eorb_approval_finalize` (R51e);
	 * `scheduled_at` is the publish time the task is scheduled for then (R170), else null.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function approve( $request ) {
		$comment = $request->get_param( 'comment' );
		if ( null !== $comment && ( ! is_string( $comment ) || mb_strlen( $comment ) > CommentService::MAX_LENGTH ) ) {
			return $this->invalid_params( array( 'comment' => self::too_long() ) );
		}

		return $this->with_task(
			$request,
			function ( Task $task ) use ( $request, $comment ): array {
				$task    = $this->workflows->approve( $task, '', true, self::reviewer_key( $request ) );
				$user_id = get_current_user_id();
				$row     = $this->workflows->undoable_approval( $task, $user_id );

				if ( is_string( $comment ) && '' !== trim( $comment ) ) {
					$this->comments->create(
						'task',
						$task->id,
						array(
							'body' => $comment,
							'kind' => 'comment',
						),
						$user_id
					);
				}

				$out = $this->task_and_run( $task, $request ) + array(
					'undo_token'      => null,
					'undo_expires_at' => null,
				);
				if ( null !== $row ) {
					$payload = self::finalize_payload( $row );
					$expires = $this->workflows->undo_expires_at( $row );
					// Not unique: Action Scheduler's unique flag is per hook, and every approval needs its own job.
					$this->jobs?->schedule_single( $expires, WorkflowService::FINALIZE_JOB, $payload, 'workflows', false );

					$out['undo_token']      = $this->workflows->undo_token( $row );
					$out['undo_expires_at'] = Dates::to_iso( gmdate( 'Y-m-d H:i:s', $expires ) );
				}
				// R170: when the Undo window closes the task is scheduled for its publish time.
				$out['scheduled_at'] = null !== $row && null !== $this->workflows->scheduler_on_approval( $task, $user_id ) ? Dates::to_iso( $task->planned_at ) : null;

				return $out;
			}
		);
	}

	/**
	 * `POST /tasks/{id}/run/undo-approve` `{undo_token}` → `{task, run}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function undo_approve( $request ) {
		$token = $request->get_param( 'undo_token' );
		if ( ! is_string( $token ) || '' === $token ) {
			return $this->invalid_params( array( 'undo_token' => __( 'The Undo token is missing.', 'editorialorbit' ) ) );
		}

		return $this->with_task(
			$request,
			function ( Task $task ) use ( $request, $token ): array {
				$row  = $this->workflows->undoable_approval( $task, get_current_user_id() );
				$task = $this->workflows->undo_approval( $task, $token );
				if ( null !== $row ) {
					$this->jobs?->unschedule_matching( WorkflowService::FINALIZE_JOB, array( 'step_run_id' => $row->id ), 'workflows' );
				}

				return $this->task_and_run( $task, $request );
			}
		);
	}

	/**
	 * `POST /tasks/{id}/run/request-changes` `{comment}` ("Ask for changes") → `{task, run, comment}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function request_changes( $request ) {
		$comment = $request->get_param( 'comment' );
		if ( ! is_string( $comment ) || '' === trim( wp_strip_all_tags( $comment ) ) ) {
			return $this->error( 'eorb_comment_required', __( 'Say what needs to change.', 'editorialorbit' ), 400, array( 'params' => array( 'comment' => __( 'Say what needs to change.', 'editorialorbit' ) ) ) );
		}
		if ( mb_strlen( $comment ) > CommentService::MAX_LENGTH ) {
			return $this->invalid_params( array( 'comment' => self::too_long() ) );
		}

		return $this->with_task(
			$request,
			function ( Task $task ) use ( $request, $comment ): array {
				$user_id = get_current_user_id();
				$posted  = null;

				list( $task ) = $this->workflows->request_changes(
					$task,
					function () use ( $task, $comment, $user_id, &$posted ): int {
						$posted = $this->comments->create(
							'task',
							$task->id,
							array(
								'body' => $comment,
								'kind' => 'request_changes',
							),
							$user_id
						);

						return $posted->id;
					},
					wp_strip_all_tags( $comment ),
					'',
					self::reviewer_key( $request )
				);

				$out = $this->task_and_run( $task, $request );
				if ( null !== $posted ) {
					$out['comment'] = null === $this->comment_shape ? array( 'id' => $posted->id ) : $this->comment_shape->prepare_comment( $posted, $user_id, false );
				}

				return $out;
			}
		);
	}

	/**
	 * `POST /tasks/{id}/run/complete` `{comment?}` → `{task, run}` (EO-WF-010). A work step is
	 * completed and the next one starts; an approval step is completed by approving it, so it
	 * answers like approve, with the 8-second Undo (R51e).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function complete( $request ) {
		$comment = $request->get_param( 'comment' );
		if ( null !== $comment && ( ! is_string( $comment ) || mb_strlen( $comment ) > CommentService::MAX_LENGTH ) ) {
			return $this->invalid_params( array( 'comment' => self::too_long() ) );
		}

		$task = $this->tasks->get( (int) $request->get_param( 'id' ) );
		$run  = null === $task ? null : $this->workflows->run_for_task( $task );
		$step = null === $run ? null : $this->workflows->current_step( $run );
		if ( null !== $step && $step->is_approval ) {
			return $this->approve( $request );
		}

		return $this->with_task(
			$request,
			function ( Task $task ) use ( $request, $comment ): array {
				$task = $this->workflows->complete( $task );
				if ( is_string( $comment ) && '' !== trim( $comment ) ) {
					$this->comments->create(
						'task',
						$task->id,
						array(
							'body' => $comment,
							'kind' => 'comment',
						),
						get_current_user_id()
					);
				}

				return $this->task_and_run( $task, $request );
			}
		);
	}

	/**
	 * `POST /tasks/{id}/run/reassign` `{user_id}` → `{task, run}` (EO-WF-016). A locked step
	 * needs `eorb_manage_workflows` (`403 eorb_assignee_locked`); the new assignee must be able
	 * to edit the task, or approve it on an approval step (`400 eorb_assignee_lacks_cap`).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function reassign( $request ) {
		$user_id = $request->get_param( 'user_id' );
		if ( ! is_numeric( $user_id ) || (int) $user_id <= 0 ) {
			return $this->invalid_params( array( 'user_id' => __( 'Choose who takes this step.', 'editorialorbit' ) ) );
		}

		return $this->with_task(
			$request,
			fn( Task $task ): array => $this->task_and_run( $this->workflows->reassign( $task, (int) $user_id ), $request )
		);
	}

	/**
	 * `POST /tasks/{id}/run/reopen` `{reason?, confirm_published?}` → `{task, run}` (EO-WF-022).
	 * A Published task needs `confirm_published: true` (`409 eorb_confirm_required`); a run
	 * that isn't finished answers `409 eorb_run_not_complete`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function reopen( $request ) {
		$reason = $request->get_param( 'reason' );
		if ( null !== $reason && ! is_string( $reason ) ) {
			return $this->invalid_params( array( 'reason' => __( 'The reason must be text.', 'editorialorbit' ) ) );
		}
		$reason = sanitize_textarea_field( (string) $reason );
		if ( mb_strlen( $reason ) > CommentService::MAX_LENGTH ) {
			return $this->invalid_params( array( 'reason' => self::too_long() ) );
		}
		$confirmed = in_array( $request->get_param( 'confirm_published' ), array( true, 'true', '1', 1 ), true );

		return $this->with_task(
			$request,
			fn( Task $task ): array => $this->task_and_run( $this->workflows->reopen( $task, $reason, $confirmed ), $request )
		);
	}

	/**
	 * `POST /tasks/{id}/gate/override` `{reason}` ("Publish without approval", EO-WF-019) →
	 * `{run, override_expires_at}`: a one-time pass for the next publish or schedule, valid
	 * 15 minutes.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function override_gate( $request ) {
		$override = $this->override;
		if ( null === $override ) {
			return $this->not_found();
		}
		$reason  = $request->get_param( 'reason' );
		$invalid = OverrideService::reason_error( $reason );
		if ( null !== $invalid ) {
			return $this->error( 'eorb_reason_required', $invalid, 400, array( 'params' => array( 'reason' => $invalid ) ) );
		}

		return $this->with_task(
			$request,
			function ( Task $task ) use ( $override, $reason ): array {
				$run  = $override->grant( $task, get_current_user_id(), $reason );
				$task = $this->fresh( $task );

				return array(
					'run'                 => $this->prepare_run( $task ),
					'override_expires_at' => Dates::to_iso( $run->override_expires_at ),
				);
			}
		);
	}

	// Shapes.

	/**
	 * A step's required labels and custom fields as `{labels: [slug], fields: [key]}`.
	 *
	 * @param array<string, mixed> $stored `eorb_steps.required_fields`.
	 * @return array{labels: list<string>, fields: list<string>}
	 */
	private static function required_fields( array $stored ): array {
		$out = array(
			'labels' => array(),
			'fields' => array(),
		);
		foreach ( array_keys( $out ) as $kind ) {
			$list = isset( $stored[ $kind ] ) && is_array( $stored[ $kind ] ) ? $stored[ $kind ] : array();
			foreach ( $list as $key ) {
				if ( is_string( $key ) && '' !== $key ) {
					$out[ $kind ][] = $key;
				}
			}
			$out[ $kind ] = array_values( array_unique( $out[ $kind ] ) );
		}

		return $out;
	}

	/**
	 * The Run shape (rest-api.md §1.4), with what the current user can do now.
	 *
	 * @param Task $task Task.
	 * @return array<string, mixed>|null
	 */
	public function prepare_run( Task $task ): ?array {
		$run = $this->workflows->run_for_task( $task );
		if ( null === $run ) {
			return null;
		}

		$user_id  = get_current_user_id();
		$workflow = $this->templates->find( $run->workflow_id );
		$version  = $this->templates->version( $run->workflow_version_id );
		$latest   = $this->workflows->latest_step_runs( $run );
		$current  = $this->workflows->current_step( $run );
		$passed   = in_array( $run->gate_state, array( Run::GATE_PASSED, Run::GATE_PASSED_IMPORTED ), true ) || $run->has_valid_override( Dates::now_utc() );

		$steps = array();
		foreach ( $this->workflows->steps( $run ) as $step ) {
			$row     = $latest[ $step->id ] ?? null;
			$steps[] = array(
				'id'                   => $step->id,
				'step_key'             => $step->step_key,
				'name'                 => $step->name,
				'position'             => $step->position,
				'is_approval'          => $step->is_approval,
				'actions'              => $step->actions,
				'assignees'            => $this->workflows->named_assignees( $step, $task, $row ),
				'require_skip_comment' => $step->require_skip_comment,
				'assignee_locked'      => $step->assignee_locked,
				// What the step needs filled in (EO-WF-020): the Details tab marks them, M1-T71.
				'required_fields'      => self::required_fields( $step->required_fields ),
				'run'                  => null === $row ? null : self::prepare_step_run( $row ),
			);
		}

		$actions = array();
		$self    = false;
		$row     = null === $current ? null : ( $latest[ $current->id ] ?? null );
		if ( null !== $current && null !== $row && StepRun::IN_PROGRESS === $row->status ) {
			if ( ! $current->is_approval && current_user_can( 'eorb_act_on_step', $task->id ) ) {
				// "Submit for review" when an approval step comes next, else "Complete step" (EO-WF-010).
				$next      = $this->workflows->engine()->next_step( $this->workflows->steps( $run ), $current, $task );
				$actions[] = null !== $next && $next->is_approval ? 'submit' : 'complete';
			}
			if ( $current->is_approval && StatusRegistry::IN_REVIEW === $task->status && self::can_withdraw( $task ) ) {
				$actions[] = 'withdraw';
			}
			if ( $current->is_approval && current_user_can( 'eorb_approve' ) && current_user_can( 'eorb_approve_task', $task->id ) ) {
				$self = self::is_own_work( $task, $user_id );
				if ( ! $self || WorkflowService::self_approval_allowed() ) {
					$actions[] = 'approve';
					$actions[] = 'request_changes';
				}
			}
		}

		if ( null !== $current && null !== $row && StepRun::IN_PROGRESS === $row->status && current_user_can( 'eorb_act_on_step', $task->id )
			&& ( ! $current->assignee_locked || current_user_can( 'eorb_manage_workflows' ) ) ) {
			$actions[] = 'reassign'; // EO-WF-016; a locked step only for workflow managers.
		}
		$settled = $this->workflows->is_settled_published( $task );
		if ( ( Run::COMPLETED === $run->status || $settled ) && current_user_can( 'eorb_reopen_run', $task->id ) ) {
			$actions[] = 'reopen'; // EO-WF-022.
		}

		$undo = $this->workflows->undoable_approval( $task, $user_id );
		if ( null !== $undo ) {
			$actions[] = 'undo_approve';
		}

		// Checklist rules (EO-WF-015): every rule's result; a failing blocking "before publish"
		// rule keeps the gate closed (`checklist:<rule>`), as the publish gate does. A valid
		// override skips them like it skips the approval (R19).
		$checklist = null === $this->checklist ? array() : $this->checklist->check( $task );
		$blocked   = array();
		if ( ! $run->has_valid_override( Dates::now_utc() ) ) {
			foreach ( ChecklistRegistry::failing( $checklist, ChecklistRegistry::BLOCKING ) as $result ) {
				if ( ChecklistRegistry::BEFORE_PUBLISH === $result['when'] ) {
					$blocked[] = 'checklist:' . $result['rule'];
				}
			}
		}

		$override = null;
		// Also offered on an approved task that a blocking check still keeps back (R766).
		if ( ( ! $passed || array() !== $blocked ) && null !== $this->override && $this->override->available( $task, $user_id ) ) {
			// "Publish without approval…" (SCR-WF-04): who the dialog says will be told.
			$actions[] = 'override';
			$override  = array( 'notifies' => $this->override->recipients( $task, $user_id ) );
		}

		/**
		 * Filters what the current user can do on the task's run now (`available_actions`).
		 * The multi-step engine adds `send_back` and `skip` (EO-WF-011, EO-WF-012).
		 *
		 * @param list<string> $actions Action keys.
		 * @param Task         $task    The task.
		 * @param Run          $run     Its open run.
		 * @param Step|null    $current The current step.
		 * @param StepRun|null $row     The current step's latest run.
		 */
		$filtered = apply_filters( 'eorb_run_actions', $actions, $task, $run, $current, $row );
		$actions  = array_values( array_unique( array_filter( (array) $filtered, 'is_string' ) ) );
		if ( $settled ) {
			// Published and not reopened: nothing to do on its steps until someone reopens it.
			$actions = array_values( array_intersect( $actions, array( 'reopen', 'switch_workflow' ) ) );
		}

		// What the open step still needs (EO-WF-020): screens disable Submit, Complete step and
		// Approve until it's filled in and link to each item.
		$missing = null !== $current && null !== $row && StepRun::IN_PROGRESS === $row->status && ! $settled
			? $this->workflows->step_missing( $current, $task )
			: array();

		// A task whose type now has its own set of steps is offered to switch (EO-WF-014).
		$suggested = null;
		if ( StatusRegistry::PUBLISHED !== $task->status && in_array( 'switch_workflow', $actions, true ) ) {
			$for = $this->templates->find( $this->workflows->workflow_for_task( $task ) );
			if ( null !== $for && $for->id !== $run->workflow_id && $for->is_active ) {
				$suggested = array(
					'id'   => $for->id,
					'name' => $for->name,
				);
			}
		}

		// Whether saving edits to approved text sends it back to review (R18, R765): the Steps
		// panel warns before editing (TC-WF-004af). The reset itself asks the same filter.
		$linked = null === $task->post_id ? null : get_post( $task->post_id );
		/** This filter is documented in src/Modules/Workflows/Gate/ApprovalResetWatcher.php */
		$resets_on_edit = $linked instanceof WP_Post && true === apply_filters( 'eorb_reset_approval_on_edit', true, $run, $linked );

		$shape = array(
			'id'                 => $run->id,
			'task_id'            => $task->id,
			'workflow'           => array(
				'id'      => $run->workflow_id,
				'version' => null === $version ? 0 : (int) $version['version'],
				'name'    => null === $workflow ? '' : $workflow->name,
			),
			'status'             => $run->status,
			'reopened_at'        => Dates::to_iso( $task->reopened_at ),
			'suggested_workflow' => $suggested,
			'current_step_id'    => $run->current_step_id,
			'gate'               => array(
				'state'     => $run->gate_state,
				'passed'    => $passed && array() === $blocked,
				'reasons'   => array_merge( $passed ? array() : array( 'approval_pending' ), $blocked ),
				'checklist' => $checklist,
			),
			'steps'              => $steps,
			'available_actions'  => $actions,
			'missing'            => $missing,
			'self_approval'      => $self && in_array( 'approve', $actions, true ),
			'resets_on_edit'     => $resets_on_edit,
			'override'           => in_array( 'override', $actions, true ) ? $override : null,
			'undo'               => null === $undo ? null : array(
				'undo_token'      => $this->workflows->undo_token( $undo ),
				'undo_expires_at' => Dates::to_iso( gmdate( 'Y-m-d H:i:s', $this->workflows->undo_expires_at( $undo ) ) ),
			),
		);

		/**
		 * Filters the Run shape. A module adds `reviews` for steps with several reviewers
		 * (EO-WF-036): on each such step and, for the current step, at the top level.
		 *
		 * @param array<string, mixed> $shape The Run shape.
		 * @param Task                 $task  The task.
		 * @param Run                  $run   Its run.
		 */
		return (array) apply_filters( 'eorb_run_shape', $shape, $task, $run );
	}

	/**
	 * The `reviewer_key` a request names (several reviewers, EO-WF-036), or null.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private static function reviewer_key( $request ): ?string {
		$key = $request->get_param( 'reviewer_key' );

		return is_string( $key ) && '' !== $key ? $key : null;
	}

	/**
	 * One step run in the Run shape.
	 *
	 * @param StepRun $row Step run.
	 * @return array<string, mixed>
	 */
	private static function prepare_step_run( StepRun $row ): array {
		return array(
			'id'             => $row->id,
			'status'         => $row->status,
			'attempt'        => $row->attempt,
			'assignee'       => self::person( $row->assignee_id ),
			'assignee_role'  => $row->assignee_role,
			'assignee_team'  => null === $row->assignee_team_id ? null : array( 'id' => $row->assignee_team_id ),
			'started_at'     => Dates::to_iso( $row->started_at ),
			'completed_at'   => Dates::to_iso( $row->completed_at ),
			'completed_by'   => self::person( $row->completed_by ),
			'self_approved'  => $row->self_approved,
			'due_at'         => Dates::to_iso( $row->due_at ),
			'is_overdue'     => StepRun::IN_PROGRESS === $row->status && null !== $row->due_at && $row->due_at < Dates::now_utc(),
			'skipped_reason' => $row->skipped_reason,
			'sent_back_to'   => $row->sent_back_to,
			'comment_id'     => $row->comment_id,
		);
	}

	/**
	 * `{id, name, avatar}` of a step run's person (the Steps panel shows names, M1-T99), or
	 * `{id}` alone when the account is gone; null without one.
	 *
	 * @param int|null $user_id User.
	 * @return array{id: int, name?: string, avatar?: string}|null
	 */
	private static function person( ?int $user_id ): ?array {
		if ( null === $user_id || $user_id <= 0 ) {
			return null;
		}

		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User ) {
			return array( 'id' => $user_id );
		}

		return array(
			'id'     => $user->ID,
			'name'   => $user->display_name,
			'avatar' => (string) get_avatar_url( $user->ID ),
		);
	}

	/**
	 * `{task, run}` (the module's step actions answer with it too).
	 *
	 * @param Task            $task    Task.
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, mixed>
	 */
	public function task_and_run( Task $task, $request ): array {
		$task = $this->fresh( $task );

		return array(
			'task' => $this->task_shape->prepare_one( $task, $request ),
			'run'  => $this->prepare_run( $task ),
		);
	}

	// Helpers.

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
		$task = $this->tasks->get( (int) $request->get_param( 'id' ) );
		if ( null === $task ) {
			return $this->not_found();
		}

		return $this->respond( static fn() => $callback( $task ) );
	}

	/**
	 * A fresh copy of the task.
	 *
	 * @param Task $task Task.
	 */
	private function fresh( Task $task ): Task {
		$this->tasks->forget( $task->id );

		return $this->tasks->get( $task->id ) ?? $task;
	}

	/**
	 * The task's author (creator) or `eorb_edit_all_tasks` (rest-api.md withdraw).
	 *
	 * @param Task $task Task.
	 */
	private static function can_withdraw( Task $task ): bool {
		return get_current_user_id() === $task->created_by || current_user_can( 'eorb_edit_all_tasks' );
	}

	/**
	 * Whether the user created the task or wrote its post (WF rule 6).
	 *
	 * @param Task $task    Task.
	 * @param int  $user_id User.
	 */
	private static function is_own_work( Task $task, int $user_id ): bool {
		if ( $task->created_by === $user_id ) {
			return true;
		}

		return null !== $task->post_id && (int) get_post_field( 'post_author', $task->post_id ) === $user_id;
	}

	/**
	 * The `eorb_approval_finalize` payload.
	 *
	 * @param StepRun $row Approved step run.
	 * @return array{task_id: int, run_id: int, step_run_id: int}
	 */
	private static function finalize_payload( StepRun $row ): array {
		return array(
			'task_id'     => $row->task_id,
			'run_id'      => $row->run_id,
			'step_run_id' => $row->id,
		);
	}

	/**
	 * "Up to 5,000 characters."
	 */
	private static function too_long(): string {
		/* translators: %s: maximum number of characters. */
		return sprintf( __( 'Comments can be up to %s characters.', 'editorialorbit' ), number_format_i18n( CommentService::MAX_LENGTH ) );
	}
}
