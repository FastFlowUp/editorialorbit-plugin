<?php
/**
 * `labels` on `POST /tasks` and `PATCH /tasks/{id}` (rest-api.md §3; the Details tab, EO-PLAN-034, M1-T71).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Labels;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use WP_Error;
use WP_HTTP_Response;
use WP_REST_Request;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * `labels: {type_slug: [term_slug, …]}` sets each named label type to exactly those terms
 * (`[]` or null clears it); types left out keep theirs. Checked on `rest_dispatch_request`
 * (after the route's permission check, so a bad label refuses the whole request with
 * `400 rest_invalid_param` and `data.params["labels.<type>"]`) and written on
 * `rest_request_after_callbacks` once the task change succeeded, like the module's `fields`.
 */
final class TaskLabelWrites {

	/**
	 * Labels on tasks.
	 *
	 * @var TaskLabels
	 */
	private TaskLabels $labels;

	/**
	 * Task storage.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Activity log.
	 *
	 * @var ActivityLogger
	 */
	private ActivityLogger $activity;

	/**
	 * Checked label changes waiting for their request to succeed, by request object ID.
	 *
	 * @var array<int, array<string, list<string>>>
	 */
	private array $pending = array();

	/**
	 * Build the bridge.
	 *
	 * @param TaskLabels     $labels   Labels on tasks.
	 * @param TaskRepository $tasks    Task storage.
	 * @param ActivityLogger $activity Activity log.
	 */
	public function __construct( TaskLabels $labels, TaskRepository $tasks, ActivityLogger $activity ) {
		$this->labels   = $labels;
		$this->tasks    = $tasks;
		$this->activity = $activity;
	}

	/**
	 * `rest_dispatch_request`: check `labels` of a task POST or PATCH before the task is written.
	 *
	 * @param mixed $result  Null to let the route run.
	 * @param mixed $request Request.
	 * @return mixed Null, or `400 rest_invalid_param`.
	 */
	public function check_write( $result, $request ) {
		if ( null !== $result || ! $request instanceof WP_REST_Request || ! self::is_task_write( $request ) || ! $request->has_param( 'labels' ) ) {
			return $result;
		}

		$raw    = $request->get_param( 'labels' );
		$types  = $this->labels->types();
		$change = array();
		$errors = array();

		if ( null !== $raw && ! is_array( $raw ) ) {
			$errors['labels'] = __( 'Send labels as label type → list of labels.', 'editorialorbit' );
		}

		foreach ( is_array( $raw ) ? $raw : array() as $slug => $terms ) {
			$slug = (string) $slug;
			$type = $types[ $slug ] ?? null;
			$key  = 'labels.' . $slug;
			if ( null === $type ) {
				$errors[ $key ] = __( 'This label type doesn’t exist.', 'editorialorbit' );
				continue;
			}
			$terms = null === $terms ? array() : $terms;
			if ( ! is_array( $terms ) ) {
				$errors[ $key ] = __( 'Send a list of labels.', 'editorialorbit' );
				continue;
			}
			$list = array_values( array_unique( array_map( static fn( $term ): string => sanitize_title( (string) $term ), $terms ) ) );
			if ( $type->single_value && count( $list ) > 1 ) {
				/* translators: %s: label type name. */
				$errors[ $key ] = sprintf( __( '%s takes one label.', 'editorialorbit' ), $type->name );
				continue;
			}
			foreach ( $list as $term ) {
				if ( ! get_term_by( 'slug', $term, $type->taxonomy ) instanceof WP_Term ) {
					$errors[ $key ] = __( 'Choose labels that exist.', 'editorialorbit' );
					continue 2;
				}
			}
			$change[ $slug ] = $list;
		}

		if ( array() !== $errors ) {
			return new WP_Error(
				'rest_invalid_param',
				/* translators: %s: comma-separated field names. */
				sprintf( __( 'Invalid parameter(s): %s', 'editorialorbit' ), implode( ', ', array_keys( $errors ) ) ),
				array(
					'status' => 400,
					'params' => $errors,
				)
			);
		}

		if ( array() !== $change ) {
			$this->pending[ spl_object_id( $request ) ] = $change;
		}

		return $result;
	}

	/**
	 * `rest_request_after_callbacks`: write the checked labels once the task write
	 * succeeded, then refresh the response's `labels`.
	 *
	 * @param mixed $response Response.
	 * @param mixed $handler  Route handler.
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public function apply_write( $response, $handler, $request ) {
		unset( $handler );
		if ( ! $request instanceof WP_REST_Request ) {
			return $response;
		}

		$key = spl_object_id( $request );
		if ( ! isset( $this->pending[ $key ] ) ) {
			return $response;
		}

		$change = $this->pending[ $key ];
		unset( $this->pending[ $key ] );

		if ( ! $response instanceof WP_HTTP_Response || $response->get_status() >= 300 ) {
			return $response;
		}

		$data = $response->get_data();
		if ( ! is_array( $data ) || ! isset( $data['id'] ) ) {
			return $response;
		}

		$task = $this->tasks->get( (int) $data['id'] );
		if ( null === $task ) {
			return $response;
		}

		// A new task's labels are part of `task.created`, not a change to log.
		$this->save( $task, $change, 'POST' !== $request->get_method() );
		$data['labels'] = (object) ( $this->labels->for_tasks( array( $task ) )[ $task->id ] ?? array() );
		$response->set_data( $data );

		return $response;
	}

	/**
	 * Set label types to exactly the given terms, logging `task.updated` and firing
	 * `eorb_task_updated` when something changed.
	 *
	 * @param Task                        $task   Task.
	 * @param array<string, list<string>> $change Type slug → the terms it should have.
	 * @param bool                        $log    Log `task.updated` and fire `eorb_task_updated`
	 *                                            (off for a task being created).
	 * @return array<string, array{0: list<string>, 1: list<string>}> Type slug → [before, after].
	 */
	public function save( Task $task, array $change, bool $log = true ): array {
		$current = $this->labels->for_tasks( array( $task ) )[ $task->id ] ?? array();
		$add     = array();
		$remove  = array();
		foreach ( $change as $slug => $terms ) {
			$have = $current[ $slug ] ?? array();
			$plus = array_values( array_diff( $terms, $have ) );
			$less = array_values( array_diff( $have, $terms ) );
			if ( array() !== $plus ) {
				$add[ $slug ] = $plus;
			}
			if ( array() !== $less ) {
				$remove[ $slug ] = $less;
			}
		}
		if ( array() === $add && array() === $remove ) {
			return array();
		}

		$this->labels->change( $task, $add, $remove );
		$after   = $this->labels->for_tasks( array( $task ) )[ $task->id ] ?? array();
		$changes = array();
		foreach ( array_keys( $change ) as $slug ) {
			$old = $current[ $slug ] ?? array();
			$new = $after[ $slug ] ?? array();
			if ( $old !== $new ) {
				$changes[ $slug ] = array( $old, $new );
			}
		}
		if ( array() === $changes || ! $log ) {
			return $changes;
		}

		$this->activity->log(
			'task.updated',
			'task',
			$task->id,
			array(
				'before' => array( 'labels' => array_map( static fn( array $pair ): array => $pair[0], $changes ) ),
				'after'  => array( 'labels' => array_map( static fn( array $pair ): array => $pair[1], $changes ) ),
			)
		);

		/** This action is documented in TaskService::update(). */
		do_action( 'eorb_task_updated', $task, array( 'labels' => array( array_map( static fn( array $pair ): array => $pair[0], $changes ), array_map( static fn( array $pair ): array => $pair[1], $changes ) ) ), ActivityLogger::detect_source() );

		return $changes;
	}

	/**
	 * Whether the request is `POST /tasks` or `PATCH /tasks/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private static function is_task_write( WP_REST_Request $request ): bool {
		$route = untrailingslashit( $request->get_route() );
		if ( 'POST' === $request->get_method() ) {
			return '/editorialorbit/v1/tasks' === $route;
		}

		return 'PATCH' === $request->get_method()
			&& 1 === preg_match( '#^/editorialorbit/v1/tasks/\d+$#', $route );
	}
}
