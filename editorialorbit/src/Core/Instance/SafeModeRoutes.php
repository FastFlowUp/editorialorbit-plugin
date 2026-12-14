<?php
/**
 * `423 eorb_safe_mode` on publishing routes while publishing is held (EO-CORE-018,
 * instances.md §3, rest-api.md §1.3).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Instance;

use EditorialOrbit\Core\Rest\RestController;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * `rest_pre_dispatch` for `editorialorbit/v1` writes that publish: a task moved to Scheduled
 * or Published (`PATCH /tasks/{id}`, bulk edit), an approval that would schedule the task
 * (Workflows answers through `eorb_safe_mode_request_publishes`), where-to-publish targets,
 * every `/sites/*` write and agent publish abilities. Nothing changes; the body names neither
 * the original address nor its install ID. The `/instance/*` routes always work.
 */
class SafeModeRoutes {

	/**
	 * Task statuses that publish.
	 *
	 * @var list<string>
	 */
	public const PUBLISHING_STATUSES = array( 'scheduled', 'published' );

	/**
	 * Route patterns (after the namespace) whose writes always publish or push.
	 *
	 * @var list<string>
	 */
	public const ALWAYS = array(
		'#^/sites(/|$)#',
		'#^/tasks/\d+/targets(/|$)#',
		'#^/agents/.*(publish|schedule)#',
	);

	/**
	 * The identity.
	 *
	 * @var InstanceService
	 */
	private InstanceService $service;

	/**
	 * The guard.
	 *
	 * @var CloneGuard
	 */
	private CloneGuard $guard;

	/**
	 * Build the filter.
	 *
	 * @param InstanceService $service The identity.
	 * @param CloneGuard      $guard   The guard.
	 */
	public function __construct( InstanceService $service, CloneGuard $guard ) {
		$this->service = $service;
		$this->guard   = $guard;
	}

	/**
	 * Hook REST.
	 */
	public function register(): void {
		add_filter( 'rest_pre_dispatch', array( $this, 'filter' ), 5, 3 );
	}

	/**
	 * `rest_pre_dispatch`.
	 *
	 * @param mixed $result  Earlier result (null to go ahead).
	 * @param mixed $server  The server.
	 * @param mixed $request The request.
	 * @return mixed
	 */
	public function filter( $result, $server, $request ) {
		unset( $server );
		if ( null !== $result || ! $request instanceof WP_REST_Request ) {
			return $result;
		}

		$prefix = '/' . RestController::NAMESPACE;
		$route  = (string) $request->get_route();
		if ( 0 !== strpos( $route, $prefix . '/' ) ) {
			return $result;
		}
		$path = substr( $route, strlen( $prefix ) );

		// A side in safe mode answers every signed connector request with `423` and does nothing
		// (instances.md §5, TC-CORE-018p); the answer names nothing about the original.
		if ( 0 === strpos( $path, '/connector/' ) ) {
			$this->guard->check();
			return $this->service->in_safe_mode() ? new WP_Error( 'eorb_safe_mode', CloneGuard::paused_message(), array( 'status' => 423 ) ) : $result;
		}
		if ( 'GET' === $request->get_method() || 'HEAD' === $request->get_method() ) {
			return $result;
		}
		if ( 0 === strpos( $path, '/instance' ) || ! $this->publishes( $path, $request ) ) {
			return $result;
		}

		$this->guard->check();
		if ( ! $this->service->publishing_held() ) {
			return $result;
		}

		return new WP_Error( 'eorb_safe_mode', CloneGuard::paused_message(), array( 'status' => 423 ) );
	}

	/**
	 * Whether a write would publish, schedule or push.
	 *
	 * @param string          $path    Route after the namespace.
	 * @param WP_REST_Request $request The request.
	 */
	public function publishes( string $path, WP_REST_Request $request ): bool {
		foreach ( self::ALWAYS as $pattern ) {
			if ( 1 === preg_match( $pattern, $path ) ) {
				return true;
			}
		}

		$publishes = false;
		if ( 1 === preg_match( '#^/tasks/(\d+|bulk)$#', $path ) ) {
			$status = $request->get_param( 'status' );
			if ( ! is_string( $status ) ) {
				$changes = $request->get_param( 'changes' );
				$status  = is_array( $changes ) && isset( $changes['status'] ) && is_string( $changes['status'] ) ? $changes['status'] : null;
			}
			$publishes = is_string( $status ) && in_array( $status, self::PUBLISHING_STATUSES, true );
		}

		/**
		 * Filters whether a REST write publishes, so safe mode refuses it with `423`
		 * (Workflows: an approval that would schedule the task).
		 *
		 * @param bool            $publishes Whether it publishes.
		 * @param string          $path      Route after `/editorialorbit/v1`.
		 * @param WP_REST_Request $request   The request.
		 */
		return true === apply_filters( 'eorb_safe_mode_request_publishes', $publishes, $path, $request );
	}
}
