<?php
/**
 * `editorialorbit/v1/cloud/push` (M8-T10, EO-CLD-011; rest-api.md §13c, R611).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Cloud\Rest;

use EditorialOrbit\Core\Notifications\AdminBarItem;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Cloud\CloudPush;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Routes, for the signed-in EditorialOrbit user and only for themselves:
 *
 * | Route | What |
 * |---|---|
 * | `GET /cloud/push` | `{available, public_key, endpoints}` |
 * | `POST /cloud/push {subscription}` | Sign this browser up (`PushSubscription.toJSON()`) |
 * | `DELETE /cloud/push {endpoint?}` | Remove this browser, or every browser of the user without `endpoint` |
 */
final class PushController extends RestController {

	/**
	 * Build the controller.
	 *
	 * @param CloudPush $push Push.
	 */
	public function __construct( private CloudPush $push ) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/cloud/push',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn() => rest_ensure_response( $this->push->state( get_current_user_id() ) ),
					'permission_callback' => array( $this, 'can_use' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'subscribe' ),
					'permission_callback' => array( $this, 'can_use' ),
					'args'                => array(
						// Not `required`: permission first, then CloudPush's 400 (R721).
						'subscription' => array( 'type' => 'object' ),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'unsubscribe' ),
					'permission_callback' => array( $this, 'can_use' ),
					'args'                => array(
						'endpoint' => array( 'type' => 'string' ),
					),
				),
			)
		);
	}

	/**
	 * Any signed-in EditorialOrbit user, for their own browsers.
	 *
	 * @return true|WP_Error
	 */
	public function can_use() {
		if ( ! is_user_logged_in() ) {
			return $this->forbidden();
		}

		return AdminBarItem::is_editorial_user( wp_get_current_user() ) ? true : $this->forbidden();
	}

	/**
	 * `POST /cloud/push`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function subscribe( WP_REST_Request $request ) {
		$user   = get_current_user_id();
		$result = $this->push->subscribe( $user, $request->get_param( 'subscription' ) );
		if ( $result instanceof WP_Error ) {
			return $result;
		}

		return rest_ensure_response( $this->push->state( $user ) );
	}

	/**
	 * `DELETE /cloud/push`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function unsubscribe( WP_REST_Request $request ): WP_REST_Response {
		$user     = get_current_user_id();
		$endpoint = $request->get_param( 'endpoint' );
		$this->push->unsubscribe( $user, is_string( $endpoint ) && '' !== $endpoint ? $endpoint : null );

		return rest_ensure_response( $this->push->state( $user ) );
	}
}
