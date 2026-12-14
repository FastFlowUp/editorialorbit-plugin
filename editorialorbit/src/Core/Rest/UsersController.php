<?php
/**
 * `GET /users`: people for assignee pickers and @mention suggestions.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Rest;

use EditorialOrbit\Core\Capabilities\MetaCaps;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_User;
use WP_User_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Returns `[{id, name, avatar, roles[]}]`, never emails (rest-api.md §2; EO-WF-007, EO-WF-016, EO-PLAN-008).
 */
final class UsersController extends RestController {

	/**
	 * What the `can` filter accepts.
	 *
	 * @var list<string>
	 */
	public const CAN = array( 'view_task', 'edit_task', 'approve', 'assign', 'view_campaign' );

	/**
	 * Most users looked at before filtering by capability.
	 */
	private const CANDIDATES = 100;

	/**
	 * Register `GET /users`.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/users',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => array(
						'search'      => array(
							'description'       => __( 'Name to search for, 2 to 100 characters.', 'editorialorbit' ),
							'type'              => 'string',
							'required'          => false,
							'sanitize_callback' => 'sanitize_text_field',
							'validate_callback' => 'rest_validate_request_arg',
						),
						'can'         => array(
							'type'              => 'string',
							'required'          => false,
							'enum'              => self::CAN,
							'sanitize_callback' => 'sanitize_key',
							'validate_callback' => 'rest_validate_request_arg',
						),
						'task_id'     => array(
							'type'              => 'integer',
							'required'          => false,
							'minimum'           => 1,
							'sanitize_callback' => 'absint',
							'validate_callback' => 'rest_validate_request_arg',
						),
						'campaign_id' => array(
							'description'       => __( 'With can=view_campaign: people who can view this campaign (mentions in campaign comments).', 'editorialorbit' ),
							'type'              => 'integer',
							'required'          => false,
							'minimum'           => 1,
							'sanitize_callback' => 'absint',
							'validate_callback' => 'rest_validate_request_arg',
						),
						'per_page'    => array(
							'type'              => 'integer',
							'required'          => false,
							'default'           => 20,
							'minimum'           => 1,
							'maximum'           => 20,
							'sanitize_callback' => 'absint',
							'validate_callback' => 'rest_validate_request_arg',
						),
					),
				),
			)
		);
	}

	/**
	 * `eorb_view_plan`; with `task_id` (or `campaign_id`), the caller must also be able to view
	 * that task (or campaign), else `404 eorb_not_found`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		$task_id = (int) $request->get_param( 'task_id' );

		if ( $task_id > 0 ) {
			return $this->authorize( 'eorb_view_plan', MetaCaps::VIEW_TASK, $task_id );
		}

		$campaign_id = (int) $request->get_param( 'campaign_id' );
		if ( $campaign_id > 0 ) {
			return $this->authorize( 'eorb_view_plan', MetaCaps::VIEW_CAMPAIGN, $campaign_id );
		}

		return $this->authorize( 'eorb_view_plan' );
	}

	/**
	 * Search users by login, nice name or display name, then keep those who pass the `can` check.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		$search = trim( (string) $request->get_param( 'search' ) );
		$length = mb_strlen( $search );
		if ( $length < 2 || $length > 100 ) {
			return $this->invalid_params( array( 'search' => __( 'Type 2 to 100 characters.', 'editorialorbit' ) ) );
		}

		$can      = $request->get_param( 'can' );
		$task_id  = (int) $request->get_param( 'task_id' );
		$per_page = max( 1, min( 20, (int) $request->get_param( 'per_page' ) ) );

		$query = new WP_User_Query(
			array(
				'search'         => '*' . $search . '*',
				'search_columns' => array( 'user_login', 'user_nicename', 'display_name' ),
				'number'         => self::CANDIDATES,
				'orderby'        => 'display_name',
				'order'          => 'ASC',
				'count_total'    => false,
			)
		);

		$users = array();
		foreach ( $query->get_results() as $user ) {
			if ( ! $user instanceof WP_User || ! self::passes( $user, is_string( $can ) ? $can : null, 'view_campaign' === $can ? (int) $request->get_param( 'campaign_id' ) : $task_id ) ) {
				continue;
			}

			$users[] = self::prepare( $user );
			if ( count( $users ) >= $per_page ) {
				break;
			}
		}

		return rest_ensure_response( $users );
	}

	/**
	 * Whether a user fits the `can` filter. Everyone listed has `eorb_view_plan`.
	 *
	 * - `view_task`, `edit_task`: the meta capability on `task_id` (only `eorb_view_plan` without one).
	 * - `approve`: `eorb_approve`, and with `task_id` able to view the task.
	 * - `view_campaign`: `eorb_view_campaign` on `campaign_id` (only `eorb_view_plan` without one).
	 * - `assign` and no filter: `eorb_view_plan`.
	 *
	 * @param WP_User     $user    Candidate.
	 * @param string|null $can     Filter.
	 * @param int         $task_id Task ID (campaign ID for `view_campaign`), or 0.
	 */
	private static function passes( WP_User $user, ?string $can, int $task_id ): bool {
		if ( ! user_can( $user, 'eorb_view_plan' ) ) {
			return false;
		}

		switch ( $can ) {
			case 'view_task':
				return 0 === $task_id || user_can( $user, MetaCaps::VIEW_TASK, $task_id );
			case 'edit_task':
				return 0 === $task_id || user_can( $user, MetaCaps::EDIT_TASK, $task_id );
			case 'view_campaign':
				return 0 === $task_id || user_can( $user, MetaCaps::VIEW_CAMPAIGN, $task_id );
			case 'approve':
				return user_can( $user, 'eorb_approve' )
					&& ( 0 === $task_id || user_can( $user, MetaCaps::VIEW_TASK, $task_id ) );
		}

		return true;
	}

	/**
	 * The public shape: no email, no login.
	 *
	 * @param WP_User $user User.
	 * @return array{id: int, name: string, avatar: string, roles: list<string>}
	 */
	private static function prepare( WP_User $user ): array {
		return array(
			'id'     => (int) $user->ID,
			'name'   => (string) $user->display_name,
			'avatar' => (string) get_avatar_url( $user->ID, array( 'size' => 48 ) ),
			'roles'  => array_values( array_map( 'strval', $user->roles ) ),
		);
	}
}
