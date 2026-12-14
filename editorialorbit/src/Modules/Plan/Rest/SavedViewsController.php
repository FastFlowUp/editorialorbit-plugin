<?php
/**
 * Saved view routes (EO-PLAN-015, rest-api.md "Plan Pro").
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Plan\SavedViews\SavedView;
use EditorialOrbit\Modules\Plan\SavedViews\SavedViewService;
use EditorialOrbit\Support\Dates;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Every route needs `eorb_view_plan`. Changing or deleting a view needs `eorb_edit_saved_view`
 * (its owner): anyone else gets `403`, even when it is shared with them (TC-PLAN-015d).
 * Duplicating and pinning need to see the view (owner or shared with): otherwise `403`
 * (TC-PLAN-015g). An unknown ID is `404 eorb_not_found`. The routes exist only while
 * `plan_pro` is loaded.
 *
 * `GET /saved-views` returns each view's state with values that no longer exist taken out,
 * and lists them in `dropped_filters[]` (EO-PLAN-015 AC4).
 */
final class SavedViewsController extends RestController {

	/**
	 * Rules.
	 *
	 * @var SavedViewService
	 */
	private SavedViewService $service;

	/**
	 * Build the controller.
	 *
	 * @param SavedViewService $service Rules.
	 */
	public function __construct( SavedViewService $service ) {
		parent::__construct();
		$this->service = $service;
	}

	/**
	 * Register the routes. Fields are checked in the callbacks, after the permission check,
	 * so a signed-out call always answers 401.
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

		$fields = array(
			'name'         => array(
				'description' => __( 'Name, 1 to 80 characters (required on create).', 'editorialorbit' ),
				'type'        => 'string',
			),
			'namespace'    => array(
				'type' => 'string',
				'enum' => SavedView::NAMESPACES,
			),
			'view_type'    => array(
				'type' => 'string',
				'enum' => SavedView::VIEW_TYPES,
			),
			'state'        => array(
				'description' => __( 'Filters, search, sort, zoom and the layout\'s other choices.', 'editorialorbit' ),
				'type'        => 'object',
			),
			'shared_roles' => array(
				'type'  => array( 'array', 'null' ),
				'items' => array( 'type' => 'string' ),
			),
			'shared_users' => array(
				'type'  => array( 'array', 'null' ),
				'items' => array( 'type' => 'integer' ),
			),
		);

		register_rest_route(
			self::NAMESPACE,
			'/saved-views',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'read_permissions_check' ),
					'args'                => array(
						'namespace' => array(
							'type'    => 'string',
							'enum'    => SavedView::NAMESPACES,
							'default' => 'plan',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'read_permissions_check' ),
					'args'                => $fields,
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/saved-views/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'owner_permissions_check' ),
					'args'                => $id_arg + $fields,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'owner_permissions_check' ),
					'args'                => $id_arg,
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/saved-views/(?P<id>\d+)/duplicate',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'duplicate_item' ),
					'permission_callback' => array( $this, 'viewer_permissions_check' ),
					'args'                => $id_arg + array(
						'name' => array( 'type' => 'string' ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/saved-views/(?P<id>\d+)/pin',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'pin_item' ),
					'permission_callback' => array( $this, 'viewer_permissions_check' ),
					'args'                => $id_arg,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'unpin_item' ),
					'permission_callback' => array( $this, 'viewer_permissions_check' ),
					'args'                => $id_arg,
				),
			)
		);
	}

	/**
	 * List and create: `eorb_view_plan`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function read_permissions_check( $request ) {
		return $this->authorize( 'eorb_view_plan' );
	}

	/**
	 * Change and delete: `eorb_view_plan` + `eorb_edit_saved_view` (the owner); `403` otherwise.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function owner_permissions_check( $request ) {
		$allowed = $this->authorize( 'eorb_view_plan' );
		if ( true !== $allowed ) {
			return $allowed;
		}
		$id = (int) $request->get_param( 'id' );
		if ( null === $this->service->get( $id ) ) {
			return $this->not_found();
		}

		return current_user_can( 'eorb_edit_saved_view', $id ) ? true : $this->forbidden();
	}

	/**
	 * Duplicate and pin: `eorb_view_plan` and the view is the user's or shared with them.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function viewer_permissions_check( $request ) {
		$allowed = $this->authorize( 'eorb_view_plan' );
		if ( true !== $allowed ) {
			return $allowed;
		}
		$view = $this->service->get( (int) $request->get_param( 'id' ) );
		if ( null === $view ) {
			return $this->not_found();
		}

		return $this->service->can_view( $view, get_current_user_id() ) ? true : $this->forbidden();
	}

	/**
	 * `GET /saved-views`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		$namespace = (string) $request->get_param( 'namespace' );
		$namespace = in_array( $namespace, SavedView::NAMESPACES, true ) ? $namespace : 'plan';
		$user_id   = get_current_user_id();
		$pins      = $this->service->pins( $user_id );

		$data = array_map(
			fn( SavedView $view ): array => $this->shape( $view, $user_id, $pins ),
			$this->service->visible_to( $user_id, $namespace )
		);

		return rest_ensure_response( $data );
	}

	/**
	 * `POST /saved-views` → `201 SavedView`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		$user_id  = get_current_user_id();
		$response = $this->respond(
			fn(): array => $this->shape( $this->service->create( $user_id, self::input( $request ) ), $user_id, $this->service->pins( $user_id ) )
		);
		if ( $response instanceof WP_REST_Response ) {
			$response->set_status( 201 );
		}

		return $response;
	}

	/**
	 * `PATCH /saved-views/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$view = $this->service->get( (int) $request->get_param( 'id' ) );
		if ( null === $view ) {
			return $this->not_found();
		}
		$user_id = get_current_user_id();

		return $this->respond(
			fn(): array => $this->shape( $this->service->update( $view, self::input( $request ) ), $user_id, $this->service->pins( $user_id ) )
		);
	}

	/**
	 * `DELETE /saved-views/{id}` → `{deleted: true}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$view = $this->service->get( (int) $request->get_param( 'id' ) );
		if ( null === $view ) {
			return $this->not_found();
		}
		$this->service->delete( $view, get_current_user_id() );

		return rest_ensure_response(
			array(
				'deleted' => true,
				'id'      => $view->id,
			)
		);
	}

	/**
	 * `POST /saved-views/{id}/duplicate` → `201 SavedView` owned by the caller.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function duplicate_item( $request ) {
		$view = $this->service->get( (int) $request->get_param( 'id' ) );
		if ( null === $view ) {
			return $this->not_found();
		}
		$user_id  = get_current_user_id();
		$name     = $request->get_param( 'name' );
		$response = $this->respond(
			fn(): array => $this->shape( $this->service->duplicate( $view, $user_id, is_string( $name ) ? $name : null ), $user_id, $this->service->pins( $user_id ) )
		);
		if ( $response instanceof WP_REST_Response ) {
			$response->set_status( 201 );
		}

		return $response;
	}

	/**
	 * `PUT /saved-views/{id}/pin` → `{id, pinned: true}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function pin_item( $request ) {
		return $this->set_pin( (int) $request->get_param( 'id' ), true );
	}

	/**
	 * `DELETE /saved-views/{id}/pin` → `{id, pinned: false}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function unpin_item( $request ) {
		return $this->set_pin( (int) $request->get_param( 'id' ), false );
	}

	/**
	 * Pin or unpin for the current user.
	 *
	 * @param int  $id     View ID.
	 * @param bool $pinned Pinned.
	 */
	private function set_pin( int $id, bool $pinned ): WP_REST_Response {
		$this->service->set_pinned( get_current_user_id(), $id, $pinned );

		return rest_ensure_response(
			array(
				'id'     => $id,
				'pinned' => $pinned,
			)
		);
	}

	/**
	 * The SavedView shape.
	 *
	 * @param SavedView $view    View.
	 * @param int       $user_id Current user.
	 * @param int[]     $pins    The user's pins.
	 * @phpstan-param list<int> $pins
	 * @return array<string, mixed>
	 */
	private function shape( SavedView $view, int $user_id, array $pins ): array {
		$checked = $this->service->without_missing_values( $view->state );
		$state   = $checked['state'];
		if ( isset( $state['filters'] ) && is_array( $state['filters'] ) ) {
			// An object in JSON even when empty.
			$state['filters'] = (object) $state['filters'];
		}
		$owner    = get_userdata( $view->owner_id );
		$is_owner = $view->is_owned_by( $user_id );

		return array(
			'id'              => $view->id,
			'name'            => $view->name,
			'namespace'       => $view->namespace,
			'view_type'       => $view->view_type,
			'state'           => (object) $state,
			'owner'           => array(
				'id'   => $view->owner_id,
				'name' => false === $owner ? __( 'Former user', 'editorialorbit' ) : $owner->display_name,
			),
			'is_owner'        => $is_owner,
			'is_shared'       => $view->is_shared(),
			'shared_roles'    => $view->shared_roles,
			'shared_users'    => $is_owner ? $view->shared_users : array(),
			'pinned'          => in_array( $view->id, $pins, true ),
			'dropped_filters' => $checked['dropped'],
			'updated_at'      => Dates::to_iso( $view->updated_at ),
		);
	}

	/**
	 * The fields the request sent (absent ones stay unchanged on PATCH).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, mixed>
	 */
	private static function input( WP_REST_Request $request ): array {
		$sent  = $request->get_json_params();
		$sent  = is_array( $sent ) && array() !== $sent ? $sent : $request->get_body_params();
		$input = array();
		foreach ( array( 'name', 'namespace', 'view_type', 'state', 'shared_roles', 'shared_users' ) as $key ) {
			if ( is_array( $sent ) && array_key_exists( $key, $sent ) ) {
				$input[ $key ] = $sent[ $key ];
			}
		}

		return $input;
	}
}
