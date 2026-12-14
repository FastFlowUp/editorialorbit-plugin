<?php
/**
 * `GET /sso/people`, `POST /sso/people/{user_id}/deactivate|reactivate` (EO-SSO-013, 016).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Modules\Sso\Connections\ConnectionResolver;
use EditorialOrbit\Modules\Sso\Deprovision\UserDeactivator;
use EditorialOrbit\Modules\Sso\Identity\EffectiveGroups;
use EditorialOrbit\Modules\Sso\Identity\IdentityLinkRepository;
use EditorialOrbit\Modules\Sso\Login\SignInFinisher;
use EditorialOrbit\Modules\Sso\SsoTab;
use EditorialOrbit\Support\Dates;
use InvalidArgumentException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Linked people with status, source and last sign-in; turning access off or on by hand.
 */
final class PeopleController extends RestController {

	/**
	 * Collaborators.
	 *
	 * @var array{links: IdentityLinkRepository, connections: ConnectionResolver, groups: EffectiveGroups, teams: TeamRepository, deactivator: UserDeactivator}
	 */
	private array $deps;

	/**
	 * Build.
	 *
	 * @param IdentityLinkRepository $links       Links.
	 * @param ConnectionResolver     $connections Connections.
	 * @param EffectiveGroups        $groups      Groups.
	 * @param TeamRepository         $teams       Teams.
	 * @param UserDeactivator        $deactivator Turn off access.
	 */
	public function __construct( IdentityLinkRepository $links, ConnectionResolver $connections, EffectiveGroups $groups, TeamRepository $teams, UserDeactivator $deactivator ) {
		parent::__construct();
		$this->deps = array(
			'links'       => $links,
			'connections' => $connections,
			'groups'      => $groups,
			'teams'       => $teams,
			'deactivator' => $deactivator,
		);
	}

	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$permission = fn() => $this->authorize( 'eorb_manage_sso' );
		register_rest_route(
			self::NAMESPACE,
			'/sso/people',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_items' ),
				'permission_callback' => $permission,
				'args'                => array(
					'connection_id' => array( 'type' => 'integer' ),
					'status'        => array(
						'type'    => 'string',
						'enum'    => array( 'active', 'off', 'all' ),
						'default' => 'all',
					),
					'source'        => array(
						'type' => 'string',
						'enum' => array( 'sso', 'scim', 'manual' ),
					),
					'search'        => array( 'type' => 'string' ),
					'page'          => array(
						'type'    => 'integer',
						'default' => 1,
						'minimum' => 1,
					),
					'per_page'      => array(
						'type'    => 'integer',
						'default' => 50,
						'minimum' => 1,
						'maximum' => 200,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/sso/people/(?P<user_id>\d+)/deactivate',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'deactivate' ),
				'permission_callback' => $permission,
				'args'                => array( 'reassign_to' => array( 'type' => array( 'object', 'null' ) ) ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/sso/people/(?P<user_id>\d+)/reactivate',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'reactivate' ),
				'permission_callback' => $permission,
			)
		);
	}

	/**
	 * Linked people.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_items( $request ): WP_REST_Response {
		$connection_id = (int) $request->get_param( 'connection_id' );
		$status        = (string) $request->get_param( 'status' );
		$source        = (string) $request->get_param( 'source' );
		$search        = strtolower( trim( (string) $request->get_param( 'search' ) ) );
		$roles         = wp_roles()->get_names();
		$items         = array();
		$link_id       = 0;
		if ( $connection_id > 0 ) {
			$connection = $this->deps['connections']->by_id( $connection_id );
			$link_id    = null === $connection ? -1 : $connection->link_id();
		}

		foreach ( $this->deps['links']->people( max( 0, $link_id ) ) as $link ) {
			if ( $link_id < 0 ) {
				break;
			}
			$user = get_userdata( $link['local_id'] );
			if ( false === $user ) {
				continue;
			}
			$off  = SignInFinisher::is_turned_off( $user->ID );
			$meta = get_user_meta( $user->ID, UserDeactivator::META, true );
			if ( ( 'active' === $status && $off ) || ( 'off' === $status && ! $off ) ) {
				continue;
			}
			$link_source = $off && is_array( $meta ) && 'manual' === ( $meta['source'] ?? '' ) ? 'manual' : (string) $link['source'];
			if ( '' !== $source && $source !== $link_source ) {
				continue;
			}
			if ( '' !== $search && ! str_contains( strtolower( $user->display_name . ' ' . $user->user_email . ' ' . $user->user_login ), $search ) ) {
				continue;
			}
			$connection = $this->deps['connections']->by_link_id( $link['connection_id'] );
			$teams      = array();
			foreach ( $this->deps['teams']->team_ids_for_user( $user->ID ) as $team_id ) {
				$team = $this->deps['teams']->find( $team_id );
				if ( null !== $team ) {
					$teams[] = $team->name;
				}
			}
			$role    = (string) ( array_values( (array) $user->roles )[0] ?? '' );
			$items[] = array(
				'user_id'        => $user->ID,
				'name'           => (string) $user->display_name,
				'email'          => (string) $user->user_email,
				'connection'     => null === $connection ? null : array(
					'id'   => $connection->id(),
					'name' => $connection->name(),
				),
				'source'         => $link_source,
				'active'         => ! $off,
				'role'           => '' === $role ? '' : translate_user_role( (string) ( $roles[ $role ] ?? $role ) ),
				'teams'          => $teams,
				'groups'         => null === $connection ? array() : $this->deps['groups']->for_user( $connection, $user->ID ),
				'last_login_at'  => Dates::to_iso( $link['last_login_at'] ),
				'provisioned_at' => Dates::to_iso( $link['provisioned_at'] ),
				'deactivated_at' => $off && is_array( $meta ) ? Dates::to_iso( (string) ( $meta['at'] ?? '' ) ) : null,
			);
		}

		$per_page = (int) $request->get_param( 'per_page' );
		$page     = (int) $request->get_param( 'page' );
		$total    = count( $items );

		return $this->with_pagination( new WP_REST_Response( array_slice( $items, ( $page - 1 ) * $per_page, $per_page ) ), $total, $per_page );
	}

	/**
	 * Turn access off by hand.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function deactivate( $request ) {
		return $this->respond(
			function () use ( $request ): array {
				$target = $request->get_param( 'reassign_to' );
				if ( null !== $target ) {
					try {
						$target = SsoTab::validate_reassign( $target );
					} catch ( InvalidArgumentException $error ) {
						throw new RestError( 'rest_invalid_param', esc_html( $error->getMessage() ), 400, array( 'params' => array( 'reassign_to' => esc_html( $error->getMessage() ) ) ) );
					}
				}

				return $this->deps['deactivator']->deactivate( (int) $request->get_param( 'user_id' ), 'manual', get_current_user_id(), $target );
			}
		);
	}

	/**
	 * Turn access back on.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function reactivate( $request ) {
		return $this->respond(
			fn(): array => $this->deps['deactivator']->reactivate( (int) $request->get_param( 'user_id' ), 'manual', get_current_user_id() )
		);
	}
}
