<?php
/**
 * `GET|PUT /roles`, `POST /roles/reset`: Settings › Users & roles (SCR-SET-17).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Settings\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Settings\RolesMatrix;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * The role × capability matrix (rest-api.md §2; EO-SET-003, EO-CORE-005). `eorb_manage_settings` only.
 */
final class RolesController extends RestController {

	/**
	 * The matrix.
	 *
	 * @var RolesMatrix
	 */
	private RolesMatrix $matrix;

	/**
	 * Build the controller.
	 *
	 * @param RolesMatrix $matrix The matrix.
	 */
	public function __construct( RolesMatrix $matrix ) {
		parent::__construct();
		$this->matrix    = $matrix;
		$this->rest_base = 'roles';
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => array(
						// Required, checked in update_item() so a signed-out request gets 401 first.
						'grants' => array(
							'description' => 'Role => capability => granted.',
							'required'    => false,
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/' . $this->rest_base . '/reset',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'reset' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => array(
						'confirm' => array(
							'description' => 'Must be true.',
							'required'    => false,
						),
					),
				),
			)
		);
	}

	/**
	 * `eorb_manage_settings`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		return $this->authorize( 'eorb_manage_settings' );
	}

	/**
	 * `eorb_manage_settings`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function update_item_permissions_check( $request ) {
		return $this->authorize( 'eorb_manage_settings' );
	}

	/**
	 * `{roles, capabilities}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		return rest_ensure_response( $this->matrix->matrix() );
	}

	/**
	 * Save grants; answers as GET plus `{added, removed}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$grants = $request->get_param( 'grants' );

		return $this->respond(
			fn(): array => array_merge( $this->matrix->change( $grants, get_current_user_id() ), $this->matrix->matrix() )
		);
	}

	/**
	 * Back to the default grants; needs `confirm: true`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function reset( $request ) {
		$confirm = $request->get_param( 'confirm' );
		if ( true !== $confirm && 'true' !== $confirm && '1' !== $confirm ) {
			return $this->error(
				'eorb_confirm_required',
				__( 'Confirm to reset every role to the default capabilities.', 'editorialorbit' ),
				400
			);
		}

		return $this->respond(
			fn(): array => array_merge( $this->matrix->reset( get_current_user_id() ), $this->matrix->matrix() )
		);
	}
}
