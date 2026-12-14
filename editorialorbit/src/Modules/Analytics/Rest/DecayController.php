<?php
/**
 * Reports › Losing traffic routes (rest-api.md §9; EO-ANA-024, EO-ANA-025).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Rest;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Labels\ObjectTermsRepository;
use EditorialOrbit\Core\Refs;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Analytics\Decay\DecayRepository;
use EditorialOrbit\Modules\Analytics\Decay\DecayScanner;
use EditorialOrbit\Modules\Analytics\Decay\RefreshTaskFactory;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Support\Dates;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Rows are limited to posts the reader can read (ANA rule 6). Acting on a row (dismiss, refresh
 * task) also needs `eorb_create_tasks` (TC-ANA-025e); "Check now" needs
 * `eorb_manage_integrations`.
 *
 * @phpstan-import-type DecayRow from DecayRepository
 */
final class DecayController extends RestController {

	public const SCAN_JOB = 'eorb_decay_scan';

	/**
	 * Build the controller.
	 *
	 * @param DecayRepository            $decay    Rows.
	 * @param DecayScanner               $scanner  Scanner.
	 * @param RefreshTaskFactory         $refresh  Refresh tasks.
	 * @param TaskRepository             $tasks    Tasks.
	 * @param JobScheduler|null          $jobs     Jobs.
	 * @param ActivityLogger|null        $activity Activity.
	 * @param ObjectTermsRepository|null $terms    Task labels.
	 * @param callable|null              $site_ids `fn( int $task_id ): list<int>`, the connected sites a task goes to (`site` filter).
	 */
	public function __construct(
		private DecayRepository $decay,
		private DecayScanner $scanner,
		private RefreshTaskFactory $refresh,
		private TaskRepository $tasks,
		private ?JobScheduler $jobs = null,
		private ?ActivityLogger $activity = null,
		private ?ObjectTermsRepository $terms = null,
		private $site_ids = null
	) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$routes = array(
			'/analytics/decay'                          => array( WP_REST_Server::READABLE, 'list_rows', 'can_view' ),
			'/analytics/decay/(?P<id>\d+)/dismiss'      => array( WP_REST_Server::CREATABLE, 'dismiss', 'can_act' ),
			'/analytics/decay/(?P<id>\d+)/undismiss'    => array( WP_REST_Server::CREATABLE, 'undismiss', 'can_act' ),
			'/analytics/decay/(?P<id>\d+)/refresh-task' => array( WP_REST_Server::CREATABLE, 'refresh_task', 'can_act' ),
			'/analytics/decay/scan'                     => array( WP_REST_Server::CREATABLE, 'scan', 'can_scan' ),
		);
		foreach ( $routes as $path => [ $methods, $callback, $permission ] ) {
			register_rest_route(
				self::NAMESPACE,
				$path,
				array(
					'methods'             => $methods,
					'callback'            => array( $this, $callback ),
					'permission_callback' => array( $this, $permission ),
				)
			);
		}
	}

	/**
	 * `eorb_view_analytics`.
	 *
	 * @return true|WP_Error
	 */
	public function can_view() {
		return $this->authorize( 'eorb_view_analytics' );
	}

	/**
	 * `eorb_view_analytics` + `eorb_create_tasks`.
	 *
	 * @return true|WP_Error
	 */
	public function can_act() {
		$allowed = $this->authorize( 'eorb_view_analytics' );

		return true === $allowed ? $this->authorize( 'eorb_create_tasks' ) : $allowed;
	}

	/**
	 * `eorb_manage_integrations`.
	 *
	 * @return true|WP_Error
	 */
	public function can_scan() {
		return $this->authorize( 'eorb_manage_integrations' );
	}

	/**
	 * `GET /analytics/decay`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function list_rows( WP_REST_Request $request ) {
		$status = is_string( $request['status'] ) ? $request['status'] : 'open';
		if ( ! in_array( $status, DecayRepository::STATUSES, true ) ) {
			return $this->invalid_params( array( 'status' => __( 'Choose open, seasonal, dismissed, refresh planned or recovered.', 'editorialorbit' ) ) );
		}
		$orderby  = in_array( $request['orderby'], array( 'change', 'clicks', 'views' ), true ) ? (string) $request['orderby'] : 'change';
		$per_page = max( 1, min( 100, (int) ( $request['per_page'] ?? 25 ) ) );
		$page     = max( 1, (int) ( $request['page'] ?? 1 ) );
		$campaign = (int) ( $request['campaign'] ?? 0 );
		$label    = (int) ( $request['label'] ?? 0 );
		$author   = (int) ( $request['author'] ?? 0 );
		$site     = (int) ( $request['site'] ?? 0 );

		$rows = array();
		foreach ( $this->decay->list( $status, null, $orderby, 500 ) as $row ) {
			$post = get_post( $row['post_id'] );
			if ( null === $post || ! $this->can_read( $post ) ) {
				continue;
			}
			$task = $this->tasks->find_by_post( $row['post_id'] );
			if ( $author > 0 && (int) $post->post_author !== $author ) {
				continue;
			}
			if ( $campaign > 0 && ( null === $task || $task->campaign_id !== $campaign ) ) {
				continue;
			}
			if ( $label > 0 && ! $this->has_label( $row['post_id'], null === $task ? null : $task->id, $label ) ) {
				continue;
			}
			if ( $site > 0 && ( null === $task || ! in_array( $site, $this->sites_of( $task->id ), true ) ) ) {
				continue;
			}
			$rows[] = $this->shape( $row, $post, null === $task ? null : $task->id );
		}

		$windows = DecayScanner::windows( \EditorialOrbit\Modules\Plan\Reports\ReportFilters::today() );
		$last    = $this->scanner->last();
		$next    = function_exists( 'as_next_scheduled_action' ) ? as_next_scheduled_action( self::SCAN_JOB ) : false;

		$response = rest_ensure_response(
			array(
				'rows'         => array_slice( $rows, ( $page - 1 ) * $per_page, $per_page ),
				'total'        => count( $rows ),
				'counts'       => $this->decay->counts(),
				'last_scan_at' => isset( $last['last_scan_at'] ) ? Dates::to_iso( (string) $last['last_scan_at'] ) : null,
				'last_status'  => $last['last_status'] ?? null,
				'next_scan_at' => is_int( $next ) ? gmdate( 'c', $next ) : null,
				'window'       => array(
					'now'    => $windows['now'],
					'before' => $windows['before'],
				),
				'can_act'      => current_user_can( 'eorb_create_tasks' ),
			)
		);

		return $this->with_pagination( $response, count( $rows ), $per_page );
	}

	/**
	 * `POST /analytics/decay/{id}/dismiss` `{for: 90_days|good, reason?}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function dismiss( WP_REST_Request $request ) {
		$row = $this->readable_row( (int) $request['id'] );
		if ( null === $row ) {
			return $this->not_found();
		}
		$for = $request['for'];
		if ( ! in_array( $for, array( '90_days', 'good' ), true ) ) {
			return $this->invalid_params( array( 'for' => __( 'Dismiss for 90 days or for good.', 'editorialorbit' ) ) );
		}
		$reason = is_string( $request['reason'] ) ? sanitize_textarea_field( $request['reason'] ) : '';
		if ( mb_strlen( $reason ) > 500 ) {
			return $this->invalid_params( array( 'reason' => __( 'Use 500 characters or fewer.', 'editorialorbit' ) ) );
		}
		$this->decay->update(
			$row['id'],
			array(
				'status'          => 'dismissed',
				'dismissed_by'    => get_current_user_id(),
				'dismissed_until' => '90_days' === $for ? gmdate( 'Y-m-d H:i:s', time() + 90 * DAY_IN_SECONDS ) : null,
				'dismiss_reason'  => '' === $reason ? null : $reason,
			)
		);
		$this->activity?->log(
			'decay.dismissed',
			'post',
			$row['post_id'],
			array(
				'meta' => array(
					'for'    => $for,
					'reason' => $reason,
				),
			)
		);

		return rest_ensure_response( $this->shape( $this->decay->find( $row['id'] ) ?? $row, (object) get_post( $row['post_id'] ), $row['task_id'] ) );
	}

	/**
	 * `POST /analytics/decay/{id}/undismiss`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function undismiss( WP_REST_Request $request ) {
		$row = $this->readable_row( (int) $request['id'] );
		if ( null === $row ) {
			return $this->not_found();
		}
		if ( 'dismissed' !== $row['status'] ) {
			return $this->error( 'eorb_not_dismissed', __( 'This post isn\'t dismissed.', 'editorialorbit' ), 409 );
		}
		$this->decay->update(
			$row['id'],
			array(
				'status'          => 'open',
				'dismissed_by'    => null,
				'dismissed_until' => null,
				'dismiss_reason'  => null,
			)
		);
		$this->activity?->log( 'decay.undismissed', 'post', $row['post_id'] );

		return rest_ensure_response( $this->shape( $this->decay->find( $row['id'] ) ?? $row, (object) get_post( $row['post_id'] ), $row['task_id'] ) );
	}

	/**
	 * `POST /analytics/decay/{id}/refresh-task` → `201 {task, original_task_id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function refresh_task( WP_REST_Request $request ) {
		$row = $this->readable_row( (int) $request['id'] );
		if ( null === $row ) {
			return $this->not_found();
		}

		return $this->respond(
			function () use ( $row, $request ): WP_REST_Response {
				$template = (int) ( $request['template_id'] ?? 0 );
				$result   = $this->refresh->create( $row['id'], $template > 0 ? $template : null, get_current_user_id() );
				$task     = rest_do_request( new WP_REST_Request( 'GET', '/editorialorbit/v1/tasks/' . $result['task_id'] ) )->get_data();

				return new WP_REST_Response(
					array(
						'task'             => $task,
						'original_task_id' => $result['original_task_id'],
					),
					201
				);
			}
		);
	}

	/**
	 * `POST /analytics/decay/scan` ("Check now") → `202 {queued}`.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function scan() {
		return $this->respond(
			function (): WP_REST_Response {
				if ( null !== $this->jobs && $this->jobs->is_ready() ) {
					if ( $this->jobs->has_pending( self::SCAN_JOB . '_now', 'analytics' ) ) {
						return new WP_REST_Response( array( 'queued' => false ), 202 );
					}
					$this->jobs->enqueue_async( self::SCAN_JOB . '_now', array( 'trigger' => 'manual' ), 'analytics' );
					return new WP_REST_Response( array( 'queued' => true ), 202 );
				}
				$result = $this->scanner->scan( null, 'manual' );
				if ( 'not_enough_data' === $result['status'] ) {
					throw new RestError( 'eorb_not_enough_data', __( 'There isn\'t enough data yet. The check needs at least 8 weeks of numbers.', 'editorialorbit' ), 409 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON error.
				}

				return new WP_REST_Response( array( 'queued' => true ), 202 );
			}
		);
	}

	/**
	 * The public row shape.
	 *
	 * @param array    $row     Row.
	 * @param object   $post    Post.
	 * @param int|null $task_id The post's current task.
	 * @phpstan-param DecayRow $row
	 * @return array<string, mixed>
	 */
	private function shape( array $row, object $post, ?int $task_id ): array {
		$refresh = null === $row['refresh_task_id'] ? null : array(
			'id'  => $row['refresh_task_id'],
			'ref' => Refs::task( $row['refresh_task_id'] ),
			'url' => admin_url( 'admin.php?page=eorb-task&id=' . $row['refresh_task_id'] ),
		);
		$task_id = $row['task_id'] ?? $task_id;

		return array(
			'id'              => $row['id'],
			'post_id'         => $row['post_id'],
			'title'           => html_entity_decode( get_the_title( (int) $row['post_id'] ), ENT_QUOTES ),
			'url'             => get_permalink( (int) $row['post_id'] ),
			'published_at'    => isset( $post->post_date ) ? substr( (string) $post->post_date, 0, 10 ) : null,
			'modified_at'     => isset( $post->post_modified ) ? substr( (string) $post->post_modified, 0, 10 ) : null,
			'task'            => null === $task_id ? null : array(
				'id'  => $task_id,
				'ref' => Refs::task( $task_id ),
			),
			'clicks_before'   => $row['clicks_before'],
			'clicks_now'      => $row['clicks_now'],
			'views_before'    => $row['views_before'],
			'views_now'       => $row['views_now'],
			'change_pct'      => $row['change_pct'],
			'flagged_on'      => $row['flagged_on'],
			'position_before' => $row['position_before'],
			'position_now'    => $row['position_now'],
			'seasonal'        => $row['seasonal'],
			'queries'         => $row['queries'],
			'status'          => $row['status'],
			'dismissed_until' => Dates::to_iso( $row['dismissed_until'] ),
			'dismiss_reason'  => $row['dismiss_reason'],
			'refresh_task'    => $refresh,
			'detected_at'     => Dates::to_iso( $row['detected_at'] ),
		);
	}

	/**
	 * A row whose post the reader can read.
	 *
	 * @param int $id Row.
	 * @return DecayRow|null
	 */
	private function readable_row( int $id ): ?array {
		$row  = $this->decay->find( $id );
		$post = null === $row ? null : get_post( $row['post_id'] );

		return null !== $row && null !== $post && $this->can_read( $post ) ? $row : null;
	}

	/**
	 * Whether the reader can read a post (ANA rule 6).
	 *
	 * @param \WP_Post $post Post.
	 */
	private function can_read( \WP_Post $post ): bool {
		if ( 'private' === $post->post_status ) {
			return current_user_can( 'read_private_posts' ) || get_current_user_id() === (int) $post->post_author;
		}

		return current_user_can( 'read_post', $post->ID );
	}

	/**
	 * Whether a post or its task has a label: `label` is the term ID the label pickers send
	 * (`wp/v2` terms), or a term-taxonomy ID (older links).
	 *
	 * @param int      $post_id Post.
	 * @param int|null $task_id Task.
	 * @param int      $id      Term ID or term-taxonomy ID.
	 */
	private function has_label( int $post_id, ?int $task_id, int $id ): bool {
		$term = get_term( $id );
		if ( ! $term instanceof \WP_Term ) {
			$term = get_term_by( 'term_taxonomy_id', $id );
		}
		if ( ! $term instanceof \WP_Term ) {
			return false;
		}
		if ( has_term( $term->term_id, $term->taxonomy, $post_id ) ) {
			return true;
		}
		if ( null === $task_id ) {
			return false;
		}
		return null !== $this->terms && in_array( (int) $term->term_taxonomy_id, array_map( 'intval', $this->terms->term_taxonomy_ids( 'task', $task_id ) ), true );
	}

	/**
	 * The connected sites a task goes to (Sites module; none without it).
	 *
	 * @param int $task_id Task.
	 * @return list<int>
	 */
	private function sites_of( int $task_id ): array {
		if ( ! is_callable( $this->site_ids ) ) {
			return array();
		}
		$ids = ( $this->site_ids )( $task_id );

		return is_array( $ids ) ? array_values( array_map( 'intval', $ids ) ) : array();
	}
}
