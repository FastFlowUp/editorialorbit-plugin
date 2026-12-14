<?php
/**
 * `GET|PUT|DELETE /tasks/{id}/brief`, `POST /tasks/{id}/brief/seen` and
 * `POST /tasks/{id}/brief/start-drafting` (rest-api.md §5).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Briefs\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Briefs\Brief;
use EditorialOrbit\Modules\Briefs\BriefService;
use EditorialOrbit\Modules\Briefs\BriefsServiceProvider;
use EditorialOrbit\Modules\Briefs\BriefTemplates;
use EditorialOrbit\Modules\Briefs\StartDrafting;
use EditorialOrbit\Modules\Plan\Rest\TasksController;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Support\Dates;
use EditorialOrbit\Support\Url;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Task briefs. Reading needs read access to the task (`eorb_view_brief`), saving needs
 * `eorb_edit_brief`, deleting needs brief authorship or `eorb_edit_all_tasks` (BRF rule 1).
 * Brief comments are ordinary task comments tagged `brief` (`/tasks/{id}/comments?tag=brief`).
 */
final class BriefsController extends RestController {

	/**
	 * Briefs.
	 *
	 * @var BriefService
	 */
	private BriefService $service;

	/**
	 * Templates.
	 *
	 * @var BriefTemplates
	 */
	private BriefTemplates $templates;

	/**
	 * Tasks.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Start drafting (M1-T49); null in tests that only read briefs.
	 *
	 * @var StartDrafting|null
	 */
	private ?StartDrafting $drafting;

	/**
	 * The Task shape, for the start-drafting answer.
	 *
	 * @var TasksController|null
	 */
	private ?TasksController $task_shape;

	/**
	 * Build the controller.
	 *
	 * @param BriefService         $service    Briefs.
	 * @param BriefTemplates       $templates  Templates.
	 * @param TaskRepository       $tasks      Tasks.
	 * @param StartDrafting|null   $drafting   Start drafting.
	 * @param TasksController|null $task_shape The Task shape.
	 */
	public function __construct( BriefService $service, BriefTemplates $templates, TaskRepository $tasks, ?StartDrafting $drafting = null, ?TasksController $task_shape = null ) {
		parent::__construct();
		$this->service    = $service;
		$this->templates  = $templates;
		$this->tasks      = $tasks;
		$this->drafting   = $drafting;
		$this->task_shape = $task_shape;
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
			'/tasks/(?P<id>\d+)/brief',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
					'args'                => $id_arg,
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					// Sections and links are validated by BriefService after authorize(), so a
					// signed-out request gets 401 and field errors come back per field.
					'args'                => $id_arg,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'delete_item_permissions_check' ),
					'args'                => $id_arg,
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/tasks/(?P<id>\d+)/brief/seen',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'mark_seen' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
					'args'                => $id_arg,
				),
			)
		);

		if ( null !== $this->drafting ) {
			register_rest_route(
				self::NAMESPACE,
				'/tasks/(?P<id>\d+)/brief/start-drafting',
				array(
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => array( $this, 'start_drafting' ),
						'permission_callback' => array( $this, 'start_drafting_permissions_check' ),
						'args'                => $id_arg,
					),
				)
			);
		}
	}

	/**
	 * Read access to the task, then the current step's assignee (`eorb_act_on_step`) or the
	 * task's assignee (EO-BRF-004, TC-BRF-004e): `404` for a task the user can't see, `403`
	 * for one they can see but not start.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function start_drafting_permissions_check( $request ) {
		$allowed = $this->get_item_permissions_check( $request );
		if ( true !== $allowed ) {
			return $allowed;
		}

		$task = $this->tasks->get( (int) $request->get_param( 'id' ) );
		if ( null === $task ) {
			return $this->not_found();
		}

		return null !== $this->drafting && $this->drafting->can_start( $task, get_current_user_id() ) ? true : $this->forbidden();
	}

	/**
	 * `POST /tasks/{id}/brief/start-drafting` → `{task, edit_url}`; the Write tab link is also
	 * the task's `page_url` with `tab=write`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function start_drafting( $request ) {
		$task = $this->tasks->get( (int) $request->get_param( 'id' ) );
		if ( null === $task || null === $this->drafting ) {
			return $this->not_found();
		}

		$drafting = $this->drafting;

		return $this->respond(
			function () use ( $drafting, $task, $request ): array {
				$task     = $drafting->start( $task, get_current_user_id() );
				$edit_url = Url::task( $task->id, 'write' );
				$shape    = null === $this->task_shape ? array( 'id' => $task->id ) : $this->task_shape->prepare_task( $task, $request );

				$shape['page_url'] = $edit_url;

				return array(
					'task'     => $shape,
					'edit_url' => $edit_url,
				);
			}
		);
	}

	/**
	 * Read access to the task (BRF rule 3); `404` when the task can't be seen.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function get_item_permissions_check( $request ) {
		return $this->authorize( 'eorb_view_plan', BriefsServiceProvider::VIEW_BRIEF, (int) $request->get_param( 'id' ) );
	}

	/**
	 * Edit access (`eorb_edit_brief`); `403` for people who can see the task but not edit it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function update_item_permissions_check( $request ) {
		$allowed = $this->get_item_permissions_check( $request );
		if ( true !== $allowed ) {
			return $allowed;
		}

		return current_user_can( BriefsServiceProvider::EDIT_BRIEF, (int) $request->get_param( 'id' ) ) ? true : $this->forbidden();
	}

	/**
	 * Read access to the task; authorship or `eorb_edit_all_tasks` is checked in the callback
	 * once the brief is known (BRF rule 1).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function delete_item_permissions_check( $request ) {
		return $this->get_item_permissions_check( $request );
	}

	/**
	 * `GET /tasks/{id}/brief`.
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

		$brief = $this->service->find_for_task( $task->id );
		if ( null === $brief ) {
			return $this->no_brief( $task );
		}

		return rest_ensure_response( $this->prepare_brief( $brief, $task ) );
	}

	/**
	 * `PUT /tasks/{id}/brief`: `201` on create, `200` on update.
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
		foreach ( array( 'sections', 'links', 'ai_accepted' ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$input[ $key ] = $request->get_param( $key );
			}
		}

		$created  = false;
		$response = $this->respond(
			function () use ( $task, $input, &$created ): array {
				$result  = $this->service->save( $task, $input, get_current_user_id() );
				$created = $result['created'];

				return $this->prepare_brief( $result['brief'], $this->tasks->get( $task->id ) ?? $task );
			}
		);

		if ( $created && $response instanceof WP_REST_Response ) {
			$response->set_status( 201 );
		}

		return $response;
	}

	/**
	 * `DELETE /tasks/{id}/brief` → `{deleted: true}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$brief = $this->service->find_for_task( (int) $request->get_param( 'id' ) );
		if ( null === $brief ) {
			return $this->no_brief();
		}

		if ( ! $this->service->can_delete( $brief, get_current_user_id() ) ) {
			return $this->forbidden();
		}

		$this->service->delete( $brief );

		return rest_ensure_response( array( 'deleted' => true ) );
	}

	/**
	 * `POST /tasks/{id}/brief/seen` → `{seen_version}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function mark_seen( $request ) {
		$brief = $this->service->find_for_task( (int) $request->get_param( 'id' ) );
		if ( null === $brief || null === $brief->task_id ) {
			return $this->no_brief();
		}

		return rest_ensure_response(
			array( 'seen_version' => $this->service->mark_seen( get_current_user_id(), $brief->task_id, $brief->version ) )
		);
	}

	/**
	 * The Brief shape (rest-api.md §5), plus `seen_version` and `updated_since_start` for the
	 * "Updated since you started" marker and `can_delete` (EO-BRF-007, BRF rule 1).
	 *
	 * @param Brief $brief Brief.
	 * @param Task  $task  Task.
	 * @return array<string, mixed>
	 */
	public function prepare_brief( Brief $brief, Task $task ): array {
		$user_id  = get_current_user_id();
		$template = $this->templates->get( $brief->template_key ) ?? $this->templates->for_post_type( $task->post_type );
		$enabled  = $this->templates->enabled_sections( $template );
		$keys     = array_column( $enabled, 'key' );

		$sections = array();
		$other    = array();
		$started  = null !== $this->drafting && $this->drafting->started( $task );
		$missing  = null === $this->drafting ? array() : $this->drafting->missing( $task, $brief );
		foreach ( $brief->sections as $key => $value ) {
			if ( in_array( $key, $keys, true ) ) {
				$sections[ $key ] = $value;
			} else {
				$other[ $key ] = $value; // Removed from the template: shown under "Other" (EO-BRF-003).
			}
		}

		return array(
			'id'                  => $brief->id,
			'task_id'             => $task->id,
			'template'            => array(
				'key'      => $template['key'],
				'name'     => $template['name'],
				'sections' => $enabled,
			),
			'sections'            => (object) $sections,
			'links'               => $brief->links,
			'section_meta'        => (object) $brief->section_meta,
			'version'             => $brief->version,
			'author'              => self::person( $brief->author_id ),
			'updated_by'          => self::person( $brief->updated_by ),
			'created_at'          => Dates::to_iso( $brief->created_at ),
			'updated_at'          => Dates::to_iso( $brief->updated_at ),
			'other_sections'      => (object) $other,
			'seen_version'        => $this->service->seen_version( $user_id, $task->id ),
			'updated_since_start' => $this->service->updated_since_start( $user_id, $brief ),
			'can_edit'            => current_user_can( BriefsServiceProvider::EDIT_BRIEF, $task->id ),
			'can_delete'          => $this->service->can_delete( $brief, $user_id ),
			'drafting_started'    => $started,
			'missing_required'    => $missing,
			'can_start_drafting'  => null !== $this->drafting && ! $started && 'draft' === $task->status && $this->drafting->can_start( $task, $user_id ),
		);
	}

	/**
	 * `404 eorb_no_brief`. On `GET` (`$task` given) `data` also carries the template a new
	 * brief would follow and `can_edit`, so the Brief panel can offer Add brief and open the
	 * form without another call (SCR-BRF-04, SCR-BRF-01).
	 *
	 * @param Task|null $task The task, when the caller may read it.
	 */
	private function no_brief( ?Task $task = null ): WP_Error {
		$data = array();
		if ( null !== $task ) {
			$template = $this->templates->for_post_type( $task->post_type );
			$data     = array(
				'template' => array(
					'key'      => $template['key'],
					'name'     => $template['name'],
					'sections' => $this->templates->enabled_sections( $template ),
				),
				'can_edit' => current_user_can( BriefsServiceProvider::EDIT_BRIEF, $task->id ),
			);
		}

		return $this->error( 'eorb_no_brief', __( 'This task has no brief yet.', 'editorialorbit' ), 404, $data );
	}

	/**
	 * `{id, name, avatar}` for a user, or null.
	 *
	 * @param int $user_id User.
	 * @return array{id: int, name: string, avatar: string}|null
	 */
	private static function person( int $user_id ): ?array {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( ! $user instanceof WP_User ) {
			return null;
		}

		return array(
			'id'     => $user->ID,
			'name'   => $user->display_name,
			'avatar' => (string) get_avatar_url( $user->ID ),
		);
	}
}
