<?php
/**
 * Statuses routes: list, replace, delete (EO-SET-002).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Statuses\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Statuses\StatusService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `GET /statuses` needs `eorb_view_plan`; `PUT /statuses` and `DELETE /statuses/{slug}` need
 * `eorb_manage_settings` (rest-api.md §2).
 */
final class StatusesController extends RestController {

	/**
	 * Status rules.
	 *
	 * @var StatusService
	 */
	private StatusService $service;

	/**
	 * Build the controller.
	 *
	 * @param StatusService $service Status rules.
	 */
	public function __construct( StatusService $service ) {
		parent::__construct();
		$this->service = $service;
	}

	/**
	 * Register the routes. Bodies are checked in the callbacks, after the permission check,
	 * so a signed-out call always answers 401.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/statuses',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'update_items' ),
					'permission_callback' => array( $this, 'write_permissions_check' ),
					'args'                => array(
						'statuses' => array(
							'description' => __( 'Every status, in order: {slug, label, color, position}.', 'editorialorbit' ),
							'type'        => 'array',
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/statuses/(?P<slug>[a-zA-Z0-9_-]+)',
			array(
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'write_permissions_check' ),
					'args'                => array(
						'replacement' => array(
							'description' => __( 'Status the tasks move to: required when tasks use the status.', 'editorialorbit' ),
							'type'        => 'string',
						),
					),
				),
			)
		);
	}

	/**
	 * Reads: `eorb_view_plan`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		return $this->authorize( 'eorb_view_plan' );
	}

	/**
	 * Writes: `eorb_manage_settings`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function write_permissions_check( $request ) {
		return $this->authorize( 'eorb_manage_settings' );
	}

	/**
	 * `GET /statuses`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		return rest_ensure_response( $this->service->list_with_counts() );
	}

	/**
	 * `PUT /statuses` → the list as GET.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_items( $request ) {
		return $this->respond(
			function () use ( $request ): array {
				$this->service->save( $request->get_param( 'statuses' ) );

				return $this->service->list_with_counts();
			}
		);
	}

	/**
	 * `DELETE /statuses/{slug}` → `{deleted, moved}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$replacement = $request->get_param( 'replacement' );

		return $this->respond(
			fn(): array => $this->service->delete(
				(string) $request->get_param( 'slug' ),
				is_string( $replacement ) ? trim( $replacement ) : ''
			)
		);
	}
}
