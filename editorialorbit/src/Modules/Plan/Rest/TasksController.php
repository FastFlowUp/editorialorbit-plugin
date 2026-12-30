<?php
/**
 * Tasks routes: list, create, read, change, archive, link and unlink the post (EO-PLAN-007,
 * EO-PLAN-008, EO-PLAN-033).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Rest;

use EditorialOrbit\Core\Database\ReadMemo;
use EditorialOrbit\Core\Refs;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Modules\Plan\Tasks\PostLinker;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskQuery;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskService;
use EditorialOrbit\Support\Dates;
use EditorialOrbit\Support\Url;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Permission rules (rest-api.md §3): lists `eorb_view_plan` with rows filtered by
 * `eorb_view_task` (Plan rule 6); create `eorb_create_tasks`; read `eorb_view_task`; change and
 * post link `eorb_edit_task`; archive `eorb_edit_all_tasks` or the creator before In review.
 * An object the user can't see answers `404 eorb_not_found`.
 */
final class TasksController extends RestController {

	public const MAX_PER_PAGE = 500;

	/**
	 * Tasks checked at a time for someone who doesn't see every task.
	 */
	private const VISIBILITY_CHUNK = 500;

	/**
	 * `include[]` values of `GET /tasks/{id}`; the modules that own the data add them through
	 * `eorb_task_rest_response`.
	 *
	 * @var list<string>
	 */
	public const INCLUDES = array( 'brief', 'activity', 'comments', 'run', 'content', 'links', 'watchers', 'attachments', 'targets', 'fields' );

	/**
	 * Storage.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Task rules.
	 *
	 * @var TaskService
	 */
	private TaskService $service;

	/**
	 * Post link.
	 *
	 * @var PostLinker
	 */
	private PostLinker $linker;

	/**
	 * Status list.
	 *
	 * @var StatusRegistry
	 */
	private StatusRegistry $statuses;

	/**
	 * Per-list data: watch state and open dependencies, by task ID.
	 *
	 * @var array{watch: array<int, array{watching: bool, count: int}>, waiting: array<int, list<int>>}
	 */
	private array $batch = array(
		'watch'   => array(),
		'waiting' => array(),
	);

	/**
	 * Build the controller.
	 *
	 * @param TaskRepository $tasks    Storage.
	 * @param TaskService    $service  Task rules.
	 * @param PostLinker     $linker   Post link.
	 * @param StatusRegistry $statuses Status list.
	 */
	public function __construct( TaskRepository $tasks, TaskService $service, PostLinker $linker, StatusRegistry $statuses ) {
		parent::__construct();
		$this->tasks    = $tasks;
		$this->service  = $service;
		$this->linker   = $linker;
		$this->statuses = $statuses;
	}

	/**
	 * Register the routes. Required fields are checked in the callbacks, after the
	 * permission check, so a signed-out call always answers 401.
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

		$strings = array(
			'type'  => 'array',
			'items' => array( 'type' => 'string' ),
		);
		$ints    = array(
			'type'  => 'array',
			'items' => array( 'type' => 'integer' ),
		);
		$flag    = array( 'type' => 'boolean' );

		register_rest_route(
			self::NAMESPACE,
			'/tasks',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => array(
						'start'                      => array(
							'type'   => 'string',
							'format' => 'date-time',
						),
						'end'                        => array(
							'type'   => 'string',
							'format' => 'date-time',
						),
						'unscheduled'                => $flag,
						'status'                     => $strings,
						'post_type'                  => $strings,
						'assignee'                   => $ints,
						'author'                     => $ints,
						'label'                      => $strings,
						'category'                   => $ints,
						'workflow'                   => $ints,
						'step'                       => array( 'type' => 'string' ),
						'overdue'                    => $flag,
						'ai_assisted'                => array(
							'type' => 'string',
							'enum' => array( '', 'yes', 'no', 'true', 'false', '1', '0' ),
						),
						'no_post'                    => $flag,
						'mine'                       => $flag,
						'my_tasks'                   => $flag,
						'team'                       => $flag,
						'watched'                    => $flag,
						'created_by_me'              => $flag,
						'assignee_current_step_only' => $flag,
						'site'                       => $ints,
						'waiting'                    => $flag,
						'no_campaign'                => $flag,
						'scheduled_mode'             => $flag,
						'campaign'                   => $ints,
						'include_sub_campaigns'      => array(
							'type'    => 'boolean',
							'default' => true,
						),
						'search'                     => array(
							'type'              => 'string',
							'minLength'         => 2,
							'maxLength'         => 200,
							'validate_callback' => 'rest_validate_request_arg',
						),
						'archived'                   => $flag,
						'orderby'                    => array(
							'type' => 'string',
							'enum' => TaskQuery::ORDERBY,
						),
						'order'                      => array(
							'type' => 'string',
							'enum' => array( 'asc', 'desc' ),
						),
						'group_by'                   => array(
							'type' => 'string',
							'enum' => array( 'status', 'step', 'campaign', 'none' ),
						),
						'page'                       => array(
							'type'    => 'integer',
							'default' => 1,
							'minimum' => 1,
						),
						'per_page'                   => array(
							'type'    => 'integer',
							'default' => 50,
							'minimum' => 1,
							'maximum' => self::MAX_PER_PAGE,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
					'args'                => array(
						'title'             => array( 'type' => 'string' ),
						'post_type'         => array( 'type' => 'string' ),
						'status'            => array( 'type' => 'string' ),
						'planned_at'        => array( 'type' => array( 'string', 'null' ) ),
						'planned_all_day'   => $flag,
						'due_at'            => array( 'type' => array( 'string', 'null' ) ),
						'assignee_id'       => array( 'type' => array( 'integer', 'null' ) ),
						'create_post'       => $flag,
						'locale'            => array( 'type' => array( 'string', 'null' ) ),
						'translation_group' => array( 'type' => array( 'integer', 'null' ) ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/tasks/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
					'args'                => $id_arg + array(
						'include' => array(
							'type'  => 'array',
							'items' => array(
								'type' => 'string',
								'enum' => self::INCLUDES,
							),
						),
					),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => $id_arg + array(
						'title'               => array( 'type' => 'string' ),
						'planned_at'          => array( 'type' => array( 'string', 'null' ) ),
						'planned_all_day'     => $flag,
						'due_at'              => array( 'type' => array( 'string', 'null' ) ),
						'assignee_id'         => array( 'type' => array( 'integer', 'null' ) ),
						'status'              => array( 'type' => 'string' ),
						'post_type'           => array( 'type' => 'string' ),
						'locale'              => array( 'type' => array( 'string', 'null' ) ),
						'translation_group'   => array( 'type' => array( 'integer', 'null' ) ),
						'confirm_past_date'   => $flag,
						'expected_updated_at' => array( 'type' => array( 'string', 'null' ) ),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
					'args'                => $id_arg + array(
						'reason' => array(
							'type'              => 'string',
							'maxLength'         => 5000,
							'sanitize_callback' => 'sanitize_textarea_field',
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/tasks/(?P<id>\d+)/post',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'link_post' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => $id_arg + array(
						'post_id' => array( 'type' => 'integer' ),
						'create'  => $flag,
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'unlink_post' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => $id_arg,
				),
			)
		);
	}

	/**
	 * Lists: `eorb_view_plan`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		return $this->authorize( 'eorb_view_plan' );
	}

	/**
	 * Create: `eorb_create_tasks`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function create_item_permissions_check( $request ) {
		return $this->authorize( 'eorb_create_tasks' );
	}

	/**
	 * Read and archive: `eorb_view_task` (archive adds its own rule in the callback).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function get_item_permissions_check( $request ) {
		return $this->authorize( 'eorb_view_plan', 'eorb_view_task', (int) $request->get_param( 'id' ) );
	}

	/**
	 * Change and post link: `eorb_edit_task`; a task the user can't even view answers 404.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function update_item_permissions_check( $request ) {
		$id      = (int) $request->get_param( 'id' );
		$visible = $this->authorize( 'eorb_view_plan', 'eorb_view_task', $id );
		if ( true !== $visible ) {
			return $visible;
		}

		return current_user_can( 'eorb_edit_task', $id ) ? true : $this->forbidden();
	}

	/**
	 * `GET /tasks`: the tasks matching the filters that the user can see.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		$args = $request->get_params();

		/**
		 * Filters the `GET /tasks` arguments before they become a query (a module expands `campaign`
		 * into `campaign_ids`).
		 *
		 * @param array           $args    Arguments.
		 * @param WP_REST_Request $request Request.
		 */
		$args = apply_filters( 'eorb_task_query_args', $args, $request );
		if ( ! is_array( $args ) ) {
			$args = $request->get_params();
		}

		$query = TaskQuery::from_args( $args, get_current_user_id() );
		$ids   = $this->tasks->search_ids( $query, array_column( $this->statuses->all(), 'slug' ) );

		$per_page = max( 1, min( self::MAX_PER_PAGE, (int) $request->get_param( 'per_page' ) ) );
		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$offset   = ( $page - 1 ) * $per_page;

		if ( current_user_can( 'eorb_edit_all_tasks' ) ) {
			// Sees every task: page the IDs and read only the page's rows, so the cost follows
			// `per_page`, not the number of matching tasks.
			$total = count( $ids );
			$slice = $this->tasks->get_many( array_slice( $ids, $offset, $per_page ) );
		} else {
			$visible = $this->visible_ids( $ids );
			$total   = count( $visible );
			$slice   = $this->tasks->get_many( array_slice( $visible, $offset, $per_page ) );
		}

		$this->prime_posts( $slice );
		$this->load_batch( $slice );
		$data = array_map( fn( Task $task ): array => $this->prepare_task( $task, $request ), $slice );

		$response = $this->with_pagination( rest_ensure_response( $data ), $total, $per_page );
		if ( $query->has_range() && $total > self::MAX_PER_PAGE ) {
			$response->header( 'X-EO-Truncated', '1' );
		}

		return $response;
	}

	/**
	 * The IDs, in order, of the tasks the user may view (Plan rule 6). Checked in chunks; each
	 * chunk's tasks, posts and runs are forgotten before the next, so memory stays flat
	 * whatever the number of matching tasks (M1-T58: 10,000 tasks took 81 MB in one go).
	 *
	 * @param array<int, int> $ids Matching task IDs, in order.
	 * @return list<int>
	 */
	private function visible_ids( array $ids ): array {
		$visible = array();
		foreach ( array_chunk( $ids, self::VISIBILITY_CHUNK ) as $chunk ) {
			$tasks = $this->tasks->get_many( $chunk );
			$this->prime_posts( $tasks );
			foreach ( $tasks as $task ) {
				if ( current_user_can( 'eorb_view_task', $task->id ) ) {
					$visible[] = $task->id;
				}
			}

			$this->tasks->forget();
			foreach ( $tasks as $task ) {
				if ( null !== $task->post_id ) {
					wp_cache_delete( $task->post_id, 'posts' );
					wp_cache_delete( $task->post_id, 'post_meta' );
				}
			}
			ReadMemo::flush();
			ReadMemo::forget_hints();
		}

		return $visible;
	}

	/**
	 * `POST /tasks` → `201 Task`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		$input = array();
		foreach ( array( 'title', 'post_type', 'status', 'planned_at', 'planned_all_day', 'due_at', 'assignee_id', 'create_post', 'locale', 'translation_group' ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$input[ $key ] = $request->get_param( $key );
			}
		}

		$response = $this->respond( fn(): array => $this->prepare_one( $this->service->create( $input ), $request ) );
		if ( $response instanceof WP_REST_Response ) {
			$response->set_status( 201 );
		}

		return $response;
	}

	/**
	 * `GET /tasks/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		$task = $this->tasks->get( (int) $request->get_param( 'id' ) );
		if ( null === $task ) {
			return $this->not_found();
		}

		return rest_ensure_response( $this->prepare_one( $task, $request ) );
	}

	/**
	 * `PATCH /tasks/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$task = $this->tasks->get( (int) $request->get_param( 'id' ) );
		if ( null === $task ) {
			return $this->not_found();
		}

		$input = array();
		foreach ( TaskService::PATCHABLE as $key ) {
			if ( $request->has_param( $key ) ) {
				$input[ $key ] = $request->get_param( $key );
			}
		}

		return $this->respond(
			function () use ( $task, $input, $request ): array {
				$data    = $this->prepare_one( $this->service->update( $task, $input ), $request );
				$refusal = $this->service->take_refusal();
				if ( null !== $refusal ) {
					// A Scheduled task moved by someone who can't publish left Scheduled (TC-PLAN-003d).
					$data['gate_refused'] = $refusal;
				}

				return $data;
			}
		);
	}

	/**
	 * `DELETE /tasks/{id}`: archive → `{archived: true}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$task = $this->tasks->get( (int) $request->get_param( 'id' ) );
		if ( null === $task ) {
			return $this->not_found();
		}

		if ( ! $this->service->can_archive( $task, get_current_user_id() ) ) {
			return $this->forbidden();
		}

		$reason = $request->get_param( 'reason' );
		$this->service->archive( $task, is_string( $reason ) ? trim( $reason ) : '' );

		return rest_ensure_response( array( 'archived' => true ) );
	}

	/**
	 * `POST /tasks/{id}/post`: link `post_id`, or `create: true` → Task.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function link_post( $request ) {
		$task = $this->tasks->get( (int) $request->get_param( 'id' ) );
		if ( null === $task ) {
			return $this->not_found();
		}

		$post_id = (int) $request->get_param( 'post_id' );
		$create  = true === $request->get_param( 'create' );

		if ( $post_id <= 0 && ! $create ) {
			return $this->invalid_params( array( 'post_id' => __( 'Choose a post to link, or create one.', 'editorialorbit' ) ) );
		}

		if ( $post_id <= 0 ) {
			$type = get_post_type_object( $task->post_type );
			if ( null === $type || ! current_user_can( $type->cap->create_posts ) ) {
				return $this->forbidden();
			}
		}

		return $this->respond(
			fn(): array => $this->prepare_one(
				$post_id > 0 ? $this->linker->link( $task, $post_id, \EditorialOrbit\Core\Activity\ActivityLogger::detect_source() ) : $this->linker->create_post( $task ),
				$request
			)
		);
	}

	/**
	 * `DELETE /tasks/{id}/post` → Task.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function unlink_post( $request ) {
		$task = $this->tasks->get( (int) $request->get_param( 'id' ) );
		if ( null === $task ) {
			return $this->not_found();
		}

		return $this->respond( fn(): array => $this->prepare_one( $this->linker->unlink( $task, 'manual' ), $request ) );
	}

	/**
	 * The Task shape for one task (rest-api.md §1.4).
	 *
	 * @param Task            $task    Task.
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, mixed>
	 */
	public function prepare_one( Task $task, $request ): array {
		$this->load_batch( array( $task ) );

		return $this->prepare_task( $task, $request );
	}

	/**
	 * The Task shapes of several tasks, read together (watchers, dependencies, people).
	 *
	 * @param array<int, Task> $tasks   Tasks.
	 * @param WP_REST_Request  $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return list<array<string, mixed>>
	 */
	public function prepare_many( array $tasks, $request ): array {
		$tasks = array_values( $tasks );
		$this->load_batch( $tasks );

		return array_map( fn( Task $task ): array => $this->prepare_task( $task, $request ), $tasks );
	}

	/**
	 * The Task shape, after `eorb_task_rest_response`. Call load_batch() for the tasks first.
	 *
	 * @param Task            $task    Task.
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, mixed>
	 */
	public function prepare_task( Task $task, $request ): array {
		$post    = null === $task->post_id ? null : get_post( $task->post_id );
		$post    = $post instanceof WP_Post ? $post : null;
		$user_id = get_current_user_id();
		$watch   = $this->batch['watch'][ $task->id ] ?? array(
			'watching' => false,
			'count'    => 0,
		);

		$waiting = array();
		foreach ( $this->batch['waiting'][ $task->id ] ?? array() as $other ) {
			$waiting[] = array(
				'id'  => $other,
				'ref' => Refs::task( $other ),
			);
		}

		$data = array(
			'id'                 => $task->id,
			'ref'                => $task->ref(),
			'title'              => $task->title,
			'display_title'      => $task->display_title(),
			'status'             => $task->status,
			'status_label'       => $this->statuses->label( $task->status, $task->is_sent_back ),
			'post_type'          => $task->post_type,
			'post_id'            => $task->post_id,
			'post_status'        => null === $post ? null : $post->post_status,
			'page_url'           => Url::task( $task->id ),
			'managed'            => null !== $post && $this->linker->is_gated( $post->post_type ) && (bool) get_post_meta( $post->ID, '_eorb_managed', true ),
			'detached'           => null !== $post && '' !== get_post_meta( $post->ID, '_eorb_detached', true ),
			'planned_at'         => Dates::to_iso( $task->planned_at ),
			'planned_all_day'    => $task->planned_all_day,
			'due_at'             => Dates::to_iso( $task->due_at ),
			'scheduled_at'       => null !== $post && 'future' === $post->post_status ? Dates::to_iso( $post->post_date_gmt ) : null,
			'published_at'       => Dates::to_iso( $task->published_at ),
			'assignee'           => self::person( $task->assignee_id, true ),
			'author'             => self::person( $task->created_by, false ),
			'labels'             => (object) array(),
			'categories'         => null === $post ? array() : self::categories( $post ),
			'run'                => null,
			'has_brief'          => $task->has_brief,
			'is_sent_back'       => $task->is_sent_back,
			'is_overdue'         => $this->is_overdue( $task ),
			'watching'           => $watch['watching'],
			'watcher_count'      => $watch['count'],
			'waiting_on'         => $waiting,
			'targets'            => array(),
			'content'            => null,
			'locale'             => $task->locale,
			'translation_group'  => $task->translation_group,
			'origin'             => $task->origin,
			'refresh_of_task_id' => $task->refresh_of_task_id,
			'ai'                 => array(
				'assisted'   => $task->ai_assisted,
				'share'      => $task->ai_share,
				'disclosure' => $task->ai_disclosure,
			),
			'can'                => array(
				'edit'      => current_user_can( 'eorb_edit_task', $task->id ),
				'approve'   => current_user_can( 'eorb_approve_task', $task->id ),
				'publish'   => null !== $post && current_user_can( 'eorb_publish' ) && current_user_can( 'edit_post', $post->ID ),
				'edit_post' => null !== $post && current_user_can( 'edit_post', $post->ID ),
				'delete'    => $this->service->can_archive( $task, $user_id ),
			),
			'created_at'         => Dates::to_iso( $task->created_at ),
			'updated_at'         => Dates::to_iso( $task->updated_at ),
		);

		/**
		 * Filters a task's REST shape. Modules add their fields and the `include[]` parts
		 * (`brief`, `run`, `content`, …) they own.
		 *
		 * @param array           $data    Task shape.
		 * @param Task            $task    The task.
		 * @param WP_REST_Request $request Request.
		 */
		return (array) apply_filters( 'eorb_task_rest_response', $data, $task, $request );
	}

	/**
	 * Load watch state and open dependencies for the tasks about to be shown.
	 *
	 * @param array<int, Task> $tasks Tasks.
	 */
	private function load_batch( array $tasks ): void {
		$ids = array_map( static fn( Task $task ): int => $task->id, $tasks );

		$this->batch = array(
			'watch'   => $this->tasks->watch_state( $ids, get_current_user_id() ),
			'waiting' => $this->tasks->waiting_on( $ids ),
		);

		// Assignees and creators: two queries for the page instead of two per person.
		$people = array();
		foreach ( $tasks as $task ) {
			$people[] = (int) $task->assignee_id;
			$people[] = $task->created_by;
		}
		$people = array_values( array_unique( array_filter( $people ) ) );
		if ( array() !== $people ) {
			cache_users( $people );
		}

		/**
		 * Fires before a page of tasks is shaped for REST, so a module that adds to each task
		 * (`eorb_task_rest_response`) can load its data for the whole page in one query.
		 *
		 * @param Task[] $tasks The page's tasks.
		 */
		do_action( 'eorb_task_rest_batch', $tasks );
	}

	/**
	 * Prime the post, meta and term caches of the linked posts.
	 *
	 * @param array<int, Task> $tasks Tasks.
	 */
	private function prime_posts( array $tasks ): void {
		$post_ids = array_values( array_filter( array_map( static fn( Task $task ): ?int => $task->post_id, $tasks ) ) );
		if ( array() !== $post_ids ) {
			_prime_post_caches( $post_ids, true, true );
		}
	}

	/**
	 * Whether the task is overdue: flagged by the due check, or due in the past and not published.
	 *
	 * @param Task $task Task.
	 */
	private function is_overdue( Task $task ): bool {
		if ( $task->is_overdue ) {
			return true;
		}

		return null !== $task->due_at && StatusRegistry::PUBLISHED !== $task->status && $task->due_at < Dates::now_utc();
	}

	/**
	 * `{id, name, avatar?}` for a user, or null.
	 *
	 * @param int|null $user_id    User.
	 * @param bool     $with_avatar Whether to add the avatar URL.
	 * @return array<string, mixed>|null
	 */
	private static function person( ?int $user_id, bool $with_avatar ): ?array {
		$user = null === $user_id || $user_id <= 0 ? false : get_userdata( $user_id );
		if ( ! $user instanceof WP_User ) {
			return null;
		}

		$person = array(
			'id'   => $user->ID,
			'name' => $user->display_name,
		);
		if ( $with_avatar ) {
			$person['avatar'] = (string) get_avatar_url( $user->ID );
		}

		return $person;
	}

	/**
	 * Category term IDs of the linked post (when its type has categories).
	 *
	 * @param WP_Post $post Post.
	 * @return list<int>
	 */
	private static function categories( WP_Post $post ): array {
		if ( ! is_object_in_taxonomy( $post->post_type, 'category' ) ) {
			return array();
		}

		$terms = get_the_terms( $post, 'category' );
		if ( ! is_array( $terms ) ) {
			return array();
		}

		return array_values( array_map( static fn( \WP_Term $term ): int => $term->term_id, $terms ) );
	}
}
