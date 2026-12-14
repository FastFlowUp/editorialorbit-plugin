<?php
/**
 * `GET /tasks/{id}/checks` and `POST /tasks/{id}/checks/brand-voice` (rest-api.md §8).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\Checks\Rest;

use Closure;
use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Governance\Checks\BrandCheckOnSubmit;
use EditorialOrbit\Modules\Governance\Checks\CheckResultsRepository;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;
use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * The latest result of each check with `current` (run on today's content). "Run again" queues
 * the brand-voice check with trigger `manual`; people who can view the task and use AI, or who
 * can approve it, may ask; a used-up cap answers `402 eorb_ai_cap_reached`. With `wait: true`
 * (the `run-checks` ability, EO-AGT-006) the check runs in the request and the stored row is
 * returned; trigger `agent` while an ability runs.
 */
final class ChecksController extends RestController {

	/**
	 * Build it.
	 *
	 * @param CheckResultsRepository $checks   Check results.
	 * @param TaskRepository         $tasks    Tasks.
	 * @param ContentRepository|null $contents Content.
	 * @param BrandCheckOnSubmit     $brand    The brand-voice job.
	 * @param Closure                $capped   `fn(): bool` whether this month's AI cap is used up.
	 * @phpstan-param Closure(): bool $capped
	 */
	public function __construct( private CheckResultsRepository $checks, private TaskRepository $tasks, private ?ContentRepository $contents, private BrandCheckOnSubmit $brand, private Closure $capped ) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/tasks/(?P<id>\d+)/checks',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_checks' ),
				'permission_callback' => fn( WP_REST_Request $request ) => $this->authorize( 'eorb_view_plan', 'eorb_view_task', (int) $request->get_param( 'id' ) ),
				'args'                => array(
					'check' => array(
						'type' => 'string',
						'enum' => CheckResultsRepository::CHECKS,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/tasks/(?P<id>\d+)/checks/brand-voice',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'run_brand_voice' ),
				'permission_callback' => array( $this, 'can_run' ),
				'args'                => array(
					'wait' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
	}

	/**
	 * Viewer of the task with `eorb_use_ai`, or an approver of it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|\WP_Error
	 */
	public function can_run( $request ) {
		$id      = (int) $request->get_param( 'id' );
		$allowed = $this->authorize( 'eorb_view_plan', 'eorb_view_task', $id );
		if ( true !== $allowed ) {
			return $allowed;
		}

		return current_user_can( 'eorb_use_ai' ) || current_user_can( 'eorb_approve_task', $id ) ? true : $this->forbidden();
	}

	/**
	 * `[{check, status, score, issues, result, trigger, content_version, created_at, current}]`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function list_checks( $request ) {
		$id   = (int) $request->get_param( 'id' );
		$task = $this->tasks->get( $id );
		if ( null === $task ) {
			return $this->not_found();
		}
		$content = null !== $this->contents ? $this->contents->find_by_task( $id ) : null;
		$hash    = null !== $content ? $content->content_hash : '';
		$only    = $request->get_param( 'check' );
		$out     = array();
		foreach ( $this->checks->latest_each( $id ) as $row ) {
			if ( is_string( $only ) && $only !== $row['check'] ) {
				continue;
			}
			$out[] = array(
				'check'           => $row['check'],
				'status'          => $row['status'],
				'score'           => $row['score'],
				'issues'          => $row['issues'],
				'result'          => $row['result'],
				'trigger'         => $row['trigger'],
				'content_version' => $row['content_version'],
				'created_at'      => $row['created_at'],
				'current'         => '' !== $hash && $hash === $row['content_hash'],
			);
		}

		return rest_ensure_response(
			array(
				'checks'           => $out,
				'brand_voice_runs' => $this->brand->enabled(),
			)
		);
	}

	/**
	 * `202 {queued: true}`, or with `wait` `200 {queued: false, check: {...}}` once it ran.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function run_brand_voice( $request ) {
		$task = $this->tasks->get( (int) $request->get_param( 'id' ) );
		if ( null === $task ) {
			return $this->not_found();
		}
		if ( ( $this->capped )() ) {
			return $this->error( 'eorb_ai_cap_reached', __( 'This month\'s AI limit has been reached.', 'editorialorbit' ), 402 );
		}
		if ( true === $request->get_param( 'wait' ) ) {
			return $this->run_and_wait( $task );
		}
		if ( ! $this->brand->queue( $task, 'manual', get_current_user_id() ) ) {
			return $this->error( 'eorb_ai_not_configured', __( 'The brand check can\'t run on this site right now.', 'editorialorbit' ), 400 );
		}
		$response = rest_ensure_response( array( 'queued' => true ) );
		$response->set_status( 202 );

		return $response;
	}

	/**
	 * Run the check in this request. A failed run answers its error (`402 eorb_ai_cap_reached`,
	 * else `502` with the runner's code); the failed row is stored either way.
	 *
	 * @param Task $task Task.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function run_and_wait( Task $task ) {
		$trigger = 'agent' === ActivityLogger::detect_source() ? 'agent' : 'manual';
		$row     = $this->brand->run_now( $task, $trigger, get_current_user_id() );
		if ( null === $row ) {
			return $this->error( 'eorb_ai_not_configured', __( 'The brand check can\'t run on this site right now.', 'editorialorbit' ), 400 );
		}
		if ( 'failed' === $row['status'] ) {
			$result = is_array( $row['result'] ) ? $row['result'] : array();
			$code   = is_string( $result['error'] ?? null ) && 'internal' !== $result['error'] ? $result['error'] : 'eorb_ai_failed';
			$text   = is_string( $result['message'] ?? null ) && '' !== $result['message'] ? $result['message'] : __( 'Brand voice check didn\'t run.', 'editorialorbit' );

			return $this->error( $code, $text, 'eorb_ai_cap_reached' === $code ? 402 : 502 );
		}

		return rest_ensure_response(
			array(
				'queued' => false,
				'check'  => array(
					'check'      => 'brand_voice',
					'status'     => $row['status'],
					'issues'     => $row['issues'],
					'result'     => $row['result'],
					'trigger'    => $row['trigger'],
					'created_at' => $row['created_at'],
				),
			)
		);
	}
}
