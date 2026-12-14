<?php
/**
 * `POST /users/{id}/invite` (rest-api.md §13e).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\SignIn\Invite\InviteFlow;
use EditorialOrbit\Support\Dates;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * **Resend invite** (EO-AUTH-005): a new 7-day link by email; the old one stops working.
 * Needs `eorb_manage_sign_in` and `edit_user` for that person; `409 eorb_auth_already_signed_in`
 * once they have signed in.
 */
final class InvitesController extends RestController {

	/**
	 * The invite flow.
	 *
	 * @var InviteFlow
	 */
	private InviteFlow $invites;

	/**
	 * Build the controller.
	 *
	 * @param InviteFlow $invites The invite flow.
	 */
	public function __construct( InviteFlow $invites ) {
		parent::__construct();
		$this->invites   = $invites;
		$this->rest_base = 'users';
	}

	/**
	 * Register the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/' . $this->rest_base . '/(?P<id>\d+)/invite',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
					'args'                => array(
						'id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
				),
			)
		);
	}

	/**
	 * `eorb_manage_sign_in` + `edit_user`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function create_item_permissions_check( $request ) {
		return $this->authorize( 'eorb_manage_sign_in', 'edit_user', (int) $request->get_param( 'id' ) );
	}

	/**
	 * Resend.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		$user = get_userdata( (int) $request->get_param( 'id' ) );
		if ( ! $user instanceof WP_User ) {
			return $this->not_found();
		}

		$result = $this->invites->resend( $user, get_current_user_id() );
		if ( $result instanceof WP_Error ) {
			return $result;
		}

		return rest_ensure_response(
			array(
				'sent'       => $result['sent'],
				'expires_at' => Dates::to_iso( $result['expires_at'] ),
			)
		);
	}
}
