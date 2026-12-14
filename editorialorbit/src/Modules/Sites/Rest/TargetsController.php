<?php
/**
 * `/tasks/{id}/targets…`: "Where to publish" on the task page (rest-api.md §13, M2-T38…T41, T45).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Sites\Targets\PublishTarget;
use EditorialOrbit\Modules\Sites\Targets\PublishTargetRepository;
use EditorialOrbit\Modules\Sites\Targets\PublishTargetService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Reads need `eorb_view_task` on the task; adding and changing `eorb_edit_task` (moving a live
 * copy's time also `eorb_publish`); removing `eorb_edit_task` (+ `eorb_publish` to unpublish
 * there); Update on site, resolving and resuming `eorb_publish`; previews `eorb_view_task`. A
 * task the user can't see answers `404 eorb_not_found`.
 */
final class TargetsController extends RestController {

	/**
	 * Build the controller.
	 *
	 * @param TaskRepository          $tasks   Tasks.
	 * @param PublishTargetRepository $targets Targets.
	 * @param PublishTargetService    $service Targets service.
	 */
	public function __construct(
		private TaskRepository $tasks,
		private PublishTargetRepository $targets,
		private PublishTargetService $service
	) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$task = array(
			'id' => array(
				'type'     => 'integer',
				'minimum'  => 1,
				'required' => true,
			),
		);
		$both = $task + array(
			'target_id' => array(
				'type'     => 'integer',
				'minimum'  => 1,
				'required' => true,
			),
		);

		register_rest_route(
			self::NAMESPACE,
			'/tasks/(?P<id>\d+)/targets',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_targets' ),
					'permission_callback' => array( $this, 'can_view' ),
					'args'                => $task,
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'put_targets' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => $task + array(
						'targets' => array(
							'type'     => 'array',
							'required' => true,
							'maxItems' => 50,
							'items'    => array( 'type' => 'object' ),
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/tasks/(?P<id>\d+)/targets/(?P<target_id>\d+)',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'delete_target' ),
				'permission_callback' => array( $this, 'can_edit' ),
				'args'                => $both + array(
					'remote' => array(
						'type'     => 'string',
						'enum'     => array( 'keep', 'unpublish' ),
						'required' => true,
					),
				),
			)
		);

		$actions = array(
			'sync'         => array( 'sync', 'can_publish' ),
			'preview'      => array( 'preview', 'can_view' ),
			'preview-link' => array( 'preview_link', 'can_view' ),
			'resolve'      => array( 'resolve', 'can_publish' ),
			'resume-sync'  => array( 'resume_sync', 'can_publish' ),
		);
		foreach ( $actions as $path => $handler ) {
			$args = $both;
			if ( 'resolve' === $path ) {
				$args['winner'] = array(
					'type'     => 'string',
					'enum'     => array( 'master', 'site' ),
					'required' => true,
				);
			}
			register_rest_route(
				self::NAMESPACE,
				'/tasks/(?P<id>\d+)/targets/(?P<target_id>\d+)/' . $path,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, $handler[0] ),
					'permission_callback' => array( $this, $handler[1] ),
					'args'                => $args,
				)
			);
		}
	}

	/**
	 * `eorb_view_task`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function can_view( WP_REST_Request $request ) {
		return $this->authorize( 'eorb_view_plan', 'eorb_view_task', (int) $request->get_param( 'id' ) );
	}

	/**
	 * `eorb_edit_task` (+ `eorb_publish` to unpublish there).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function can_edit( WP_REST_Request $request ) {
		$allowed = $this->authorize( 'eorb_view_plan', 'eorb_view_task', (int) $request->get_param( 'id' ) );
		if ( true !== $allowed ) {
			return $allowed;
		}
		if ( ! current_user_can( 'eorb_edit_task', (int) $request->get_param( 'id' ) ) ) {
			return $this->forbidden();
		}
		if ( 'DELETE' === $request->get_method() && 'unpublish' === $request->get_param( 'remote' ) && ! current_user_can( 'eorb_publish' ) ) {
			return $this->forbidden();
		}

		return true;
	}

	/**
	 * `eorb_publish`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function can_publish( WP_REST_Request $request ) {
		$allowed = $this->authorize( 'eorb_view_plan', 'eorb_view_task', (int) $request->get_param( 'id' ) );
		if ( true !== $allowed ) {
			return $allowed;
		}

		return current_user_can( 'eorb_publish' ) ? true : $this->forbidden();
	}

	/**
	 * `GET /tasks/{id}/targets`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function list_targets( WP_REST_Request $request ) {
		$task = $this->task( $request );

		return null === $task ? $this->not_found() : rest_ensure_response( $this->service->list( $task ) );
	}

	/**
	 * `PUT /tasks/{id}/targets`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function put_targets( WP_REST_Request $request ) {
		$task = $this->task( $request );
		if ( null === $task ) {
			return $this->not_found();
		}
		$inputs = array_values( array_filter( (array) $request->get_param( 'targets' ), 'is_array' ) );

		return $this->respond( fn(): array => $this->service->save( $task, $inputs, current_user_can( 'eorb_publish' ) ) );
	}

	/**
	 * `DELETE /tasks/{id}/targets/{target_id}?remote=keep|unpublish`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_target( WP_REST_Request $request ) {
		[ $task, $target ] = $this->pair( $request, true );
		if ( null === $task || null === $target ) {
			return $this->not_found();
		}
		$this->service->remove( $task, $target, (string) $request->get_param( 'remote' ) );

		return rest_ensure_response( array( 'removed' => true ) );
	}

	/**
	 * `POST …/sync`: Update on site.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function sync( WP_REST_Request $request ) {
		[ $task, $target ] = $this->pair( $request );
		if ( null === $task || null === $target ) {
			return $this->not_found();
		}

		return $this->respond(
			function () use ( $task, $target ): WP_REST_Response {
				$this->service->queue_sync( $task, $target );
				$response = rest_ensure_response( array( 'queued' => true ) );
				$response->set_status( 202 );

				return $response;
			}
		);
	}

	/**
	 * `POST …/preview`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function preview( WP_REST_Request $request ) {
		return $this->preview_for( $request, false );
	}

	/**
	 * `POST …/preview-link`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function preview_link( WP_REST_Request $request ) {
		return $this->preview_for( $request, true );
	}

	/**
	 * `POST …/resolve`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function resolve( WP_REST_Request $request ) {
		[ $task, $target ] = $this->pair( $request );
		if ( null === $task || null === $target ) {
			return $this->not_found();
		}

		return $this->respond( fn(): array => $this->service->resolve( $task, $target, (string) $request->get_param( 'winner' ) ) );
	}

	/**
	 * `POST …/resume-sync`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function resume_sync( WP_REST_Request $request ) {
		[ $task, $target ] = $this->pair( $request );
		if ( null === $task || null === $target ) {
			return $this->not_found();
		}

		return $this->respond( fn(): array => $this->service->resume_sync( $task, $target ) );
	}

	/**
	 * Preview or Share preview link.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param bool            $share   Share.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	private function preview_for( WP_REST_Request $request, bool $share ) {
		[ $task, $target ] = $this->pair( $request );
		if ( null === $task || null === $target ) {
			return $this->not_found();
		}

		return $this->respond( fn(): array => $this->service->preview( $task, $target, $share ) );
	}

	/**
	 * The task of the request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private function task( WP_REST_Request $request ): ?Task {
		return $this->tasks->get( (int) $request->get_param( 'id' ) );
	}

	/**
	 * The task and its target (a target of another task, or a removed one, is not found).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @param bool            $feeds   Also a feed target (only Remove applies to those, M4-T33).
	 * @return array{0: Task|null, 1: PublishTarget|null}
	 */
	private function pair( WP_REST_Request $request, bool $feeds = false ): array {
		$task   = $this->task( $request );
		$target = $this->targets->find( (int) $request->get_param( 'target_id' ) );
		if ( null === $task || null === $target || $target->task_id !== $task->id || PublishTarget::REMOVED === $target->status || ( 'site' !== $target->target_type && ! $feeds ) ) {
			return array( null, null );
		}

		return array( $task, $target );
	}
}
