<?php
/**
 * Teams routes: list, create, read, rename, delete and set members (EO-SET-016, R47b).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Teams\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Teams\Team;
use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Core\Teams\TeamService;
use EditorialOrbit\Support\Dates;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Reads need `eorb_view_plan` (assignee pickers); writes need `eorb_manage_settings`
 * (rest-api.md §2). Members are `{id, name, avatar}`, never emails.
 */
final class TeamsController extends RestController {

	/**
	 * Storage.
	 *
	 * @var TeamRepository
	 */
	private TeamRepository $teams;

	/**
	 * Team rules.
	 *
	 * @var TeamService
	 */
	private TeamService $service;

	/**
	 * Build the controller.
	 *
	 * @param TeamRepository $teams   Storage.
	 * @param TeamService    $service Team rules.
	 */
	public function __construct( TeamRepository $teams, TeamService $service ) {
		parent::__construct();
		$this->teams   = $teams;
		$this->service = $service;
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

		$member_ids = array(
			'description' => __( 'User IDs of the members.', 'editorialorbit' ),
			'type'        => 'array',
			'items'       => array( 'type' => 'integer' ),
		);

		register_rest_route(
			self::NAMESPACE,
			'/teams',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'read_permissions_check' ),
					'args'                => array(
						'search'          => array(
							'type'              => 'string',
							'maxLength'         => 100,
							'sanitize_callback' => 'sanitize_text_field',
							'validate_callback' => 'rest_validate_request_arg',
						),
						'include_members' => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'page'            => array(
							'type'              => 'integer',
							'default'           => 1,
							'minimum'           => 1,
							'sanitize_callback' => 'absint',
							'validate_callback' => 'rest_validate_request_arg',
						),
						'per_page'        => array(
							'type'              => 'integer',
							'default'           => 20,
							'minimum'           => 1,
							'maximum'           => 100,
							'sanitize_callback' => 'absint',
							'validate_callback' => 'rest_validate_request_arg',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'write_permissions_check' ),
					'args'                => array(
						'name'        => array(
							'description' => __( 'Team name, 1 to 100 characters, unique.', 'editorialorbit' ),
							'type'        => 'string',
						),
						'description' => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_textarea_field',
						),
						'member_ids'  => $member_ids,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/teams/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'read_permissions_check' ),
					'args'                => $id_arg,
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'write_permissions_check' ),
					'args'                => $id_arg + array(
						'name'        => array( 'type' => 'string' ),
						'description' => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_textarea_field',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'write_permissions_check' ),
					'args'                => $id_arg + array(
						'replacement' => array(
							'description' => __( 'Who takes over the team\'s steps: required when the team is in use.', 'editorialorbit' ),
							'type'        => 'object',
							'properties'  => array(
								'type'  => array(
									'type' => 'string',
									'enum' => array( 'user', 'team' ),
								),
								'value' => array( 'type' => 'integer' ),
							),
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/teams/(?P<id>\d+)/members',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'update_members' ),
					'permission_callback' => array( $this, 'write_permissions_check' ),
					'args'                => $id_arg + array( 'member_ids' => $member_ids ),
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
	public function read_permissions_check( $request ) {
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
	 * `GET /teams`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		$search   = trim( (string) $request->get_param( 'search' ) );
		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$per_page = max( 1, min( 100, (int) $request->get_param( 'per_page' ) ) );
		$members  = (bool) $request->get_param( 'include_members' );

		$teams = $this->teams->search( $search, $page, $per_page );
		$data  = array_map( fn( Team $team ): array => $this->prepare_team( $team, $members ), $teams );

		return $this->with_pagination( rest_ensure_response( $data ), $this->teams->count( $search ), $per_page );
	}

	/**
	 * `POST /teams` → `201 Team`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		$response = $this->respond(
			fn(): array => $this->prepare_team(
				$this->service->create(
					(string) $request->get_param( 'name' ),
					(string) $request->get_param( 'description' ),
					self::ids( $request->get_param( 'member_ids' ) )
				),
				true
			)
		);

		if ( $response instanceof WP_REST_Response ) {
			$response->set_status( 201 );
		}

		return $response;
	}

	/**
	 * `GET /teams/{id}`: the team with members and where it is used.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		$team = $this->teams->find( (int) $request->get_param( 'id' ) );
		if ( null === $team ) {
			return $this->not_found();
		}

		$data            = $this->prepare_team( $team, true );
		$data['used_by'] = $this->service->usage( $team->id );

		return rest_ensure_response( $data );
	}

	/**
	 * `PATCH /teams/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$params      = $request->get_params();
		$name        = array_key_exists( 'name', $params ) ? (string) $request->get_param( 'name' ) : null;
		$description = array_key_exists( 'description', $params ) ? (string) $request->get_param( 'description' ) : null;

		return $this->respond(
			fn(): array => $this->prepare_team(
				$this->service->update( (int) $request->get_param( 'id' ), $name, $description ),
				true
			)
		);
	}

	/**
	 * `DELETE /teams/{id}` → `{deleted: true, reassigned_steps}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$replacement = $request->get_param( 'replacement' );

		return $this->respond(
			fn(): array => array(
				'deleted'          => true,
				'reassigned_steps' => $this->service->delete(
					(int) $request->get_param( 'id' ),
					is_array( $replacement ) ? $replacement : null
				),
			)
		);
	}

	/**
	 * `PUT /teams/{id}/members` → Team with `members[]`, `added`, `removed`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_members( $request ) {
		if ( ! is_array( $request->get_param( 'member_ids' ) ) ) {
			return $this->invalid_params( array( 'member_ids' => __( 'Send the full list of members.', 'editorialorbit' ) ) );
		}

		return $this->respond(
			function () use ( $request ): array {
				$result = $this->service->set_members(
					(int) $request->get_param( 'id' ),
					self::ids( $request->get_param( 'member_ids' ) )
				);

				return $this->prepare_team( $result['team'], true ) + array(
					'added'   => $result['added'],
					'removed' => $result['removed'],
				);
			}
		);
	}

	/**
	 * The public Team shape.
	 *
	 * @param Team $team    Team.
	 * @param bool $members Include `members[]`.
	 * @return array<string, mixed>
	 */
	public function prepare_team( Team $team, bool $members ): array {
		$data = array(
			'id'           => $team->id,
			'name'         => $team->name,
			'slug'         => $team->slug,
			'description'  => $team->description,
			'member_count' => count( $team->member_ids ),
		);

		if ( $members ) {
			$data['members'] = array_values(
				array_filter( array_map( array( self::class, 'member' ), $team->member_ids ) )
			);
		}

		$data['created_at'] = Dates::to_iso( $team->created_at );
		$data['updated_at'] = Dates::to_iso( $team->updated_at );

		return $data;
	}

	/**
	 * `{id, name, avatar}` for a member; null when the user no longer exists.
	 *
	 * @param int $user_id User ID.
	 * @return array{id: int, name: string, avatar: string}|null
	 */
	private static function member( int $user_id ): ?array {
		$user = get_userdata( $user_id );
		if ( ! $user instanceof WP_User ) {
			return null;
		}

		return array(
			'id'     => $user_id,
			'name'   => (string) $user->display_name,
			'avatar' => (string) get_avatar_url( $user_id, array( 'size' => 48 ) ),
		);
	}

	/**
	 * A list param as given, for the service to validate.
	 *
	 * @param mixed $value Param.
	 * @return array<mixed>
	 */
	private static function ids( $value ): array {
		return is_array( $value ) ? array_values( $value ) : array();
	}
}
