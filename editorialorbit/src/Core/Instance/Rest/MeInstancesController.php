<?php
/**
 * `/me/instances`: the Instances list of the account menu (EO-CORE-020, instances.md §6).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Instance\Rest;

use EditorialOrbit\Core\Instance\InstanceList;
use EditorialOrbit\Core\Rest\RestController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Core, registered always (also in safe mode), for anyone with an `eorb_*` capability:
 *
 * - `GET /me/instances`: `{current, network, more, saved, starting}`;
 * - `PUT /me/instances` `{saved: [{name, url, environment, position}]}` (≤ 20): replaces the
 *   person's own list and answers `{saved, starting}`. Nothing is fetched from any address.
 */
final class MeInstancesController extends RestController {

	/**
	 * Build the controller.
	 *
	 * @param InstanceList $instances The list.
	 */
	public function __construct( private InstanceList $instances ) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/me/instances',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_items' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(
						// Checked in the callback: WordPress checks required args before the
						// permission check, and signed-out callers must get 401, not 400.
						'saved' => array(
							'type' => 'array',
						),
					),
				),
			)
		);
	}

	/**
	 * Any EditorialOrbit user; `401` when signed out.
	 *
	 * @return true|WP_Error
	 */
	public function permissions_check() {
		if ( ! is_user_logged_in() ) {
			return $this->forbidden();
		}

		return InstanceList::can_see( wp_get_current_user() ) ? true : $this->forbidden();
	}

	/**
	 * `GET /me/instances`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		unset( $request );

		return $this->respond( fn(): array => $this->instances->for_user( get_current_user_id() ) );
	}

	/**
	 * `PUT /me/instances`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_items( WP_REST_Request $request ) {
		if ( ! is_array( $request->get_param( 'saved' ) ) ) {
			return $this->invalid_params( array( 'saved' => __( 'Send the list of saved sites.', 'editorialorbit' ) ) );
		}

		return $this->respond(
			function () use ( $request ): array {
				$user_id = get_current_user_id();
				$this->instances->save( $user_id, $request->get_param( 'saved' ) );
				$data = $this->instances->for_user( $user_id );

				return array(
					'saved'    => $data['saved'],
					'starting' => $data['starting'],
				);
			}
		);
	}
}
