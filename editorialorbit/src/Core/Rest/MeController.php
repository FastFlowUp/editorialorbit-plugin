<?php
/**
 * `GET|PATCH /me/preferences`: the signed-in user's notification, Plan and task page preferences.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Rest;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Any signed-in user, for their own account only (rest-api.md §2; EO-CORE-010, EO-PLAN-005, EO-PLAN-014).
 */
final class MeController extends RestController {

	/**
	 * Preference storage.
	 *
	 * @var UserPreferences
	 */
	private UserPreferences $preferences;

	/**
	 * Build the controller.
	 *
	 * @param UserPreferences $preferences Preference storage.
	 */
	public function __construct( UserPreferences $preferences ) {
		parent::__construct();
		$this->preferences = $preferences;
	}

	/**
	 * Register `GET|PATCH /me/preferences`.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/me/preferences',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => array(
						'notifications' => array(
							'type'     => 'object',
							'required' => false,
						),
						'plan'          => array(
							'type'     => 'object',
							'required' => false,
						),
						'task_page'     => array(
							'type'     => 'object',
							'required' => false,
						),
					),
				),
			)
		);
	}

	/**
	 * Signed in.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function get_item_permissions_check( $request ) {
		return $this->require_login();
	}

	/**
	 * Signed in.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function update_item_permissions_check( $request ) {
		return $this->require_login();
	}

	/**
	 * `{notifications:{event:{in_app,email}}, plan:{…}}` with site defaults merged.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		return rest_ensure_response( $this->preferences->all( get_current_user_id() ) );
	}

	/**
	 * Merge a partial change. Invalid input changes nothing and returns `400 rest_invalid_param`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$notifications = $request->get_param( 'notifications' );
		$plan          = $request->get_param( 'plan' );
		$task_page     = $request->get_param( 'task_page' );

		$errors = $this->preferences->validate( $notifications, $plan, $task_page );
		if ( array() !== $errors ) {
			return $this->invalid_params( $errors );
		}

		$user_id = get_current_user_id();
		$this->preferences->update( $user_id, $notifications, $plan, $task_page );

		return rest_ensure_response( $this->preferences->all( $user_id ) );
	}
}
