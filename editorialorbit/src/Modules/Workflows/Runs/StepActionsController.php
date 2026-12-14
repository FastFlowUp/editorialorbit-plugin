<?php
/**
 * Pro's run routes: `POST /tasks/{id}/run/send-back` and `…/run/skip` (EO-WF-011, EO-WF-012).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Runs;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Plan\Comments\Comment;
use EditorialOrbit\Modules\Plan\Comments\CommentService;
use EditorialOrbit\Modules\Plan\Comments\Rest\CommentsController;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Rest\RunController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Registered with `override` after the free RunController, which answers both routes with
 * `403 eorb_requires_pro` without Pro. Permissions (rest-api.md §4): `eorb_view_plan`, the task's
 * `eorb_view_task` (else `404`) and `eorb_act_on_step` on its current step (else `403`); on an
 * approval step StepActions also needs `eorb_approve`. Body params are checked in the callbacks,
 * after the permission check, so a signed-out call always gets `401`.
 */
final class StepActionsController extends RestController {

	/**
	 * Send back and skip.
	 *
	 * @var StepActions
	 */
	private StepActions $actions;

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
	 * Build the controller.
	 *
	 * @param StepActions             $actions       Send back and skip.
	 * @param RunController           $runs          The free run routes.
	 * @param TaskRepository          $tasks         Tasks.
	 * @param CommentService          $comments      Comments.
	 * @param CommentsController|null $comment_shape The Comment shape.
	 */
	public function __construct( StepActions $actions, RunController $runs, TaskRepository $tasks, CommentService $comments, ?CommentsController $comment_shape = null ) {
		parent::__construct();
		$this->actions       = $actions;
		$this->runs          = $runs;
		$this->tasks         = $tasks;
		$this->comments      = $comments;
		$this->comment_shape = $comment_shape;
	}

	/**
	 * Register the routes, replacing the free plugin's Pro-required answers.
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

		foreach ( array(
			'send-back' => 'send_back',
			'skip'      => 'skip',
		) as $path => $callback ) {
			register_rest_route(
				self::NAMESPACE,
				'/tasks/(?P<id>\d+)/run/' . $path,
				array(
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => array( $this, $callback ),
						'permission_callback' => array( $this->runs, 'submit_permissions_check' ),
						'args'                => $id_arg,
					),
				),
				true
			);
		}
	}

	/**
	 * `POST /tasks/{id}/run/send-back` `{to_step_id, comment}` ("Ask for changes" with "Send it
	 * back to") → `{task, run, comment}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function send_back( $request ) {
		$comment = $request->get_param( 'comment' );
		if ( ! is_string( $comment ) || '' === trim( wp_strip_all_tags( $comment ) ) ) {
			$message = __( 'Add a comment so they know what to change.', 'editorialorbit' );

			return $this->error( 'eorb_comment_required', $message, 400, array( 'params' => array( 'comment' => $message ) ) );
		}
		if ( mb_strlen( $comment ) > CommentService::MAX_LENGTH ) {
			return $this->invalid_params( array( 'comment' => self::too_long() ) );
		}
		$to = $request->get_param( 'to_step_id' );
		if ( ! is_numeric( $to ) || (int) $to <= 0 ) {
			$message = __( 'Pick the step that needs changes.', 'editorialorbit' );

			return $this->error( 'eorb_step_not_earlier', $message, 400, array( 'params' => array( 'to_step_id' => $message ) ) );
		}

		return $this->with_task(
			$request,
			function ( Task $task ) use ( $request, $comment, $to ): array {
				$user_id = get_current_user_id();
				$posted  = null;

				list( $task ) = $this->actions->send_back(
					$task,
					(int) $to,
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
					wp_strip_all_tags( $comment )
				);

				$out = $this->runs->task_and_run( $task, $request );
				if ( $posted instanceof Comment ) {
					$out['comment'] = null === $this->comment_shape ? array( 'id' => $posted->id ) : $this->comment_shape->prepare_comment( $posted, $user_id, false );
				}

				return $out;
			}
		);
	}

	/**
	 * `POST /tasks/{id}/run/skip` `{comment?}` → `{task, run}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function skip( $request ) {
		$comment = $request->get_param( 'comment' );
		if ( null !== $comment && ! is_string( $comment ) ) {
			return $this->invalid_params( array( 'comment' => __( 'The reason must be text.', 'editorialorbit' ) ) );
		}
		$comment = sanitize_textarea_field( (string) $comment );
		if ( mb_strlen( $comment ) > CommentService::MAX_LENGTH ) {
			return $this->invalid_params( array( 'comment' => self::too_long() ) );
		}

		return $this->with_task(
			$request,
			fn( Task $task ): array => $this->runs->task_and_run( $this->actions->skip( $task, $comment ), $request )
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
		$task = $this->tasks->get( (int) $request->get_param( 'id' ) );
		if ( null === $task ) {
			return $this->not_found();
		}

		return $this->respond( static fn() => $callback( $task ) );
	}

	/**
	 * "Comments can be up to 5,000 characters."
	 */
	private static function too_long(): string {
		/* translators: %s: maximum number of characters. */
		return sprintf( __( 'Comments can be up to %s characters.', 'editorialorbit' ), number_format_i18n( CommentService::MAX_LENGTH ) );
	}
}
