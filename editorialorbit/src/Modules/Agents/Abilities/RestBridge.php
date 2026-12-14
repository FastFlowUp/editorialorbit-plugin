<?php
/**
 * Abilities reach EditorialOrbit through its own REST routes (agents.md §2: "Same service as").
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents\Abilities;

use EditorialOrbit\Core\Refs;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON to agents, never as HTML.

/**
 * An internal `rest_do_request()` runs the route's permission callback, argument validation,
 * `rest_dispatch_request` hooks (templates, labels, required campaign) and service exactly as
 * the screens do, as the person the agent works for. Errors become AbilityError with the
 * route's own plain message.
 */
class RestBridge {

	public const NAMESPACE = '/editorialorbit/v1';

	/**
	 * `taskSummary.status` values (agents.md §2.1).
	 */
	public const STATUSES = array( 'draft', 'needs_changes', 'in_review', 'approved', 'scheduled', 'published' );

	/**
	 * Call a route; return its data.
	 *
	 * @param string               $method  HTTP method.
	 * @param string               $path    Path under the namespace (`/tasks/12`).
	 * @param array<string, mixed> $params  Query (GET) or JSON body.
	 * @param bool                 $on_task Whether `404` and `403` mean "Task not found".
	 * @return mixed
	 * @throws AbilityError When the route refuses or fails.
	 */
	public function call( string $method, string $path, array $params = array(), bool $on_task = false ) {
		$response = $this->dispatch( $method, $path, $params );
		if ( $response->is_error() ) {
			throw self::error_of( $response, $on_task );
		}

		return $response->get_data();
	}

	/**
	 * Call a route; return the response, errors included.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $path   Path.
	 * @param array<string, mixed> $params Params.
	 */
	public function dispatch( string $method, string $path, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, self::NAMESPACE . $path );
		if ( 'GET' === $method || 'DELETE' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}

		return rest_ensure_response( rest_do_request( $request ) );
	}

	/**
	 * Whether a route is registered (a module that's off has none).
	 *
	 * @param string $route Route pattern under the namespace (`/reports/overview`).
	 */
	public function has_route( string $route ): bool {
		return array_key_exists( self::NAMESPACE . $route, rest_get_server()->get_routes( 'editorialorbit/v1' ) );
	}

	/**
	 * The error of a failed response as an ability error.
	 *
	 * @param WP_REST_Response $response Response.
	 * @param bool             $on_task  Whether it is about one task.
	 */
	public static function error_of( WP_REST_Response $response, bool $on_task ): AbilityError {
		$error = $response->as_error();

		return null === $error ? new AbilityError( 'eorb_failed', __( 'Something went wrong.', 'editorialorbit' ), 'error' ) : self::to_error( $error, $on_task );
	}

	/**
	 * The route's error as an ability error.
	 *
	 * @param WP_Error $error   Error.
	 * @param bool     $on_task Whether it is about one task.
	 */
	public static function to_error( WP_Error $error, bool $on_task ): AbilityError {
		$code   = (string) $error->get_error_code();
		$data   = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 500;

		if ( $on_task && ( 404 === $status || ( in_array( $code, array( 'eorb_not_found', 'rest_forbidden' ), true ) && 403 !== $status ) ) ) {
			return AbilityError::task_not_found();
		}
		if ( 404 === $status && 'rest_no_route' === $code ) {
			return new AbilityError( 'eorb_not_available', __( 'This isn\'t available on this site.', 'editorialorbit' ) );
		}

		$message = (string) $error->get_error_message();
		$extra   = array();
		if ( is_array( $data ) && isset( $data['params'] ) && is_array( $data['params'] ) ) {
			$fields = array();
			foreach ( $data['params'] as $field => $text ) {
				$fields[] = is_string( $text ) ? $field . ': ' . $text : (string) $field;
			}
			$message         = implode( ' ', $fields );
			$extra['fields'] = array_keys( $data['params'] );
		}
		if ( is_array( $data ) && isset( $data['missing'] ) && is_array( $data['missing'] ) ) {
			$extra['missing'] = $data['missing'];
		}
		if ( 'rest_forbidden' === $code ) {
			$code    = 'eorb_forbidden';
			$message = __( 'You can\'t do that on this site.', 'editorialorbit' );
		}

		return new AbilityError( $code, '' === $message ? __( 'Something went wrong.', 'editorialorbit' ) : $message, $status >= 500 ? 'error' : 'refused', $extra );
	}

	/**
	 * The task ID from a `taskRef` (`482` or `TSK-482`).
	 *
	 * @param mixed $ref Reference.
	 * @throws AbilityError "Task not found" when it isn't one.
	 */
	public static function task_id( $ref ): int {
		if ( is_int( $ref ) && $ref > 0 ) {
			return $ref;
		}
		if ( is_string( $ref ) ) {
			$parsed = Refs::parse( $ref );
			if ( null !== $parsed && 'task' === $parsed['type'] ) {
				return (int) $parsed['id'];
			}
		}
		throw AbilityError::task_not_found();
	}

	/**
	 * A task the person can view, as its REST shape.
	 *
	 * @param mixed              $ref      Reference.
	 * @param array<int, string> $includes `include[]`.
	 * @return array<string, mixed>
	 * @throws AbilityError "Task not found".
	 */
	public function task( $ref, array $includes = array() ): array {
		$id   = self::task_id( $ref );
		$data = $this->call( 'GET', '/tasks/' . $id, array() === $includes ? array() : array( 'include' => $includes ), true );
		if ( ! is_array( $data ) ) {
			throw AbilityError::task_not_found();
		}

		return $data;
	}

	/**
	 * `taskSummary` from a task's REST shape.
	 *
	 * @param array<string, mixed> $task Task shape.
	 * @return array<string, mixed>
	 */
	public static function summary( array $task ): array {
		$run      = is_array( $task['run'] ?? null ) ? $task['run'] : array();
		$step     = is_array( $run['current_step'] ?? null ) ? $run['current_step'] : null;
		$assignee = is_array( $task['assignee'] ?? null ) ? $task['assignee'] : null;
		$campaign = is_array( $task['campaign'] ?? null ) ? $task['campaign'] : null;

		return array(
			'id'           => (int) ( $task['id'] ?? 0 ),
			'ref'          => (string) ( $task['ref'] ?? '' ),
			'title'        => (string) ( $task['title'] ?? '' ),
			'status'       => self::status( (string) ( $task['status'] ?? 'draft' ), ! empty( $task['is_sent_back'] ) ),
			'current_step' => null === $step ? null : (string) ( $step['name'] ?? '' ),
			'assignee'     => null === $assignee ? null : (string) ( $assignee['name'] ?? '' ),
			'due_at'       => isset( $task['due_at'] ) && is_string( $task['due_at'] ) ? $task['due_at'] : null,
			'campaign'     => null === $campaign ? null : (string) ( $campaign['title'] ?? '' ),
			'labels'       => self::labels( $task['labels'] ?? array() ),
			'url'          => (string) ( $task['page_url'] ?? '' ),
		);
	}

	/**
	 * A task status in agent words; custom statuses before review count as `draft`.
	 *
	 * @param string $status    Stored status.
	 * @param bool   $sent_back Whether "Needs changes".
	 */
	public static function status( string $status, bool $sent_back ): string {
		$map = array(
			'in-review' => 'in_review',
			'approved'  => 'approved',
			'scheduled' => 'scheduled',
			'published' => 'published',
		);
		if ( isset( $map[ $status ] ) ) {
			return $map[ $status ];
		}

		return $sent_back ? 'needs_changes' : 'draft';
	}

	/**
	 * Labels as `type:label` slugs (the `label` filter's format).
	 *
	 * @param mixed $labels `{type: [term, …]}`.
	 * @return list<string>
	 */
	private static function labels( $labels ): array {
		$out = array();
		foreach ( is_array( $labels ) || is_object( $labels ) ? (array) $labels : array() as $type => $terms ) {
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				$slug  = is_array( $term ) ? (string) ( $term['slug'] ?? '' ) : (string) $term;
				$out[] = $type . ':' . $slug;
			}
		}

		return $out;
	}
}
