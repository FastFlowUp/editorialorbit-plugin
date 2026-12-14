<?php
/**
 * Provisioning keys, SCIM groups and the address check (EO-SSO-016, EO-SSO-012, EO-SSO-015).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Sso\Connections\ConnectionRepository;
use EditorialOrbit\Modules\Sso\Identity\IdentityLinkRepository;
use EditorialOrbit\Modules\Sso\Scim\ScimTokenRepository;
use EditorialOrbit\Modules\Sso\Support\SsoLog;
use EditorialOrbit\Support\Dates;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `GET|POST /sso/scim-keys`, `DELETE /sso/scim-keys/{id}`, `GET /sso/scim-groups`,
 * `POST /sso/scim-check`. A key's value is returned once, at creation; at most 2 live keys
 * per connection.
 */
final class ScimKeysController extends RestController {

	public const STALE_DAYS = 90;

	/**
	 * Collaborators.
	 *
	 * @var array{tokens: ScimTokenRepository, connections: ConnectionRepository, links: IdentityLinkRepository, log: SsoLog}
	 */
	private array $deps;

	/**
	 * Build.
	 *
	 * @param ScimTokenRepository    $tokens      Keys.
	 * @param ConnectionRepository   $connections Connections.
	 * @param IdentityLinkRepository $links       Links.
	 * @param SsoLog                 $log         Log.
	 */
	public function __construct( ScimTokenRepository $tokens, ConnectionRepository $connections, IdentityLinkRepository $links, SsoLog $log ) {
		parent::__construct();
		$this->deps = array(
			'tokens'      => $tokens,
			'connections' => $connections,
			'links'       => $links,
			'log'         => $log,
		);
	}

	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$permission    = fn() => $this->authorize( 'eorb_manage_sso' );
		$connection_id = array(
			'type'     => 'integer',
			'required' => true,
			'minimum'  => 1,
		);
		register_rest_route(
			self::NAMESPACE,
			'/sso/scim-keys',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => $permission,
					'args'                => array( 'connection_id' => $connection_id ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => $permission,
					'args'                => array(
						'connection_id' => $connection_id,
						'name'          => array(
							'type'      => 'string',
							'maxLength' => 100,
						),
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/sso/scim-keys/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'delete_item' ),
				'permission_callback' => $permission,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/sso/scim-groups',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'groups' ),
				'permission_callback' => $permission,
				'args'                => array( 'connection_id' => $connection_id ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/sso/scim-check',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'check' ),
				'permission_callback' => $permission,
				'args'                => array( 'connection_id' => $connection_id ),
			)
		);
	}

	/**
	 * Call this site's SCIM address with a one-time key, as the provider would (EO-SSO-015):
	 * the HTTP status, or 0 when the site couldn't reach itself. The key is removed at once.
	 * Used by Check the address and Site Health's `eorb_sec_scim_auth_header`.
	 *
	 * @param ScimTokenRepository $tokens        Keys.
	 * @param int                 $connection_id Connection.
	 * @param int                 $user_id       Who asked.
	 */
	public static function loopback( ScimTokenRepository $tokens, int $connection_id, int $user_id ): int {
		$temp     = $tokens->create( $connection_id, 'Address check', $user_id );
		$response = wp_remote_get(
			self::base_url() . '/ServiceProviderConfig',
			array(
				'timeout'   => 10,
				'headers'   => array( 'Authorization' => 'Bearer ' . $temp['key'] ),
				'sslverify' => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
			)
		);
		$tokens->delete( $temp['id'] );

		return is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
	}

	/**
	 * Base address shown to admins.
	 */
	public static function base_url(): string {
		return rest_url( 'editorialorbit/v1/scim/v2' );
	}

	/**
	 * Live keys.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		$connection_id = (int) $request->get_param( 'connection_id' );
		if ( null === $this->deps['connections']->find( $connection_id ) ) {
			return $this->not_found();
		}
		$items = array();
		foreach ( $this->deps['tokens']->live_for( $connection_id ) as $row ) {
			$used    = null !== $row['last_used_at'] ? strtotime( $row['last_used_at'] . ' UTC' ) : strtotime( $row['created_at'] . ' UTC' );
			$items[] = array(
				'id'           => $row['id'],
				'name'         => (string) $row['name'],
				'last4'        => $row['last4'],
				'created_by'   => $row['created_by'],
				'created_at'   => Dates::to_iso( $row['created_at'] ),
				'last_used_at' => Dates::to_iso( $row['last_used_at'] ),
				'last_used_ip' => $row['last_used_ip'],
				'stale'        => false !== $used && time() - $used > self::STALE_DAYS * DAY_IN_SECONDS,
			);
		}

		return new WP_REST_Response( $items );
	}

	/**
	 * Create a key; its value is in this response only.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		$connection_id = (int) $request->get_param( 'connection_id' );
		if ( null === $this->deps['connections']->find( $connection_id ) ) {
			return $this->not_found();
		}
		if ( count( $this->deps['tokens']->live_for( $connection_id ) ) >= ScimTokenRepository::MAX_ACTIVE ) {
			return $this->error( 'eorb_scim_key_limit', __( 'A connection can have 2 provisioning keys. Remove one first.', 'editorialorbit' ), 409 );
		}
		$created = $this->deps['tokens']->create( $connection_id, (string) $request->get_param( 'name' ), get_current_user_id() );
		$this->deps['log']->log( 'scim.key_created', $connection_id, array( 'last4' => $created['last4'] ), array( 'actor_id' => get_current_user_id() ) );

		return new WP_REST_Response(
			array(
				'id'       => $created['id'],
				'key'      => $created['key'],
				'last4'    => $created['last4'],
				'base_url' => self::base_url(),
			),
			201
		);
	}

	/**
	 * Remove a key at once.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$row = $this->deps['tokens']->find( (int) $request->get_param( 'id' ) );
		if ( null === $row || null !== $row['revoked_at'] ) {
			return $this->not_found();
		}
		$this->deps['tokens']->revoke( $row['id'], get_current_user_id() );
		$this->deps['log']->log( 'scim.key_removed', $row['connection_id'], array( 'last4' => $row['last4'] ), array( 'actor_id' => get_current_user_id() ) );

		return new WP_REST_Response( array( 'removed' => true ) );
	}

	/**
	 * Groups received from SCIM, with how many rules use them.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function groups( $request ) {
		$connection = $this->deps['connections']->find( (int) $request->get_param( 'connection_id' ) );
		if ( null === $connection ) {
			return $this->not_found();
		}
		$rules = array_map( static fn( array $rule ): string => strtolower( $rule['group'] ), $connection->group_rules() );
		$items = array();
		foreach ( $this->deps['links']->groups_with_counts( $connection->link_id() ) as $group ) {
			$names   = array( strtolower( $group['display_name'] ), strtolower( $group['external_id'] ) );
			$items[] = array(
				'scim_id'       => $group['scim_id'],
				'display_name'  => $group['display_name'],
				'external_id'   => $group['external_id'],
				'members'       => $group['members'],
				'used_by_rules' => count( array_filter( $rules, static fn( string $r ): bool => in_array( $r, $names, true ) ) ),
			);
		}

		return new WP_REST_Response( $items );
	}

	/**
	 * Call our own ServiceProviderConfig with a temporary key: does `Authorization` reach WordPress?
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function check( $request ) {
		$connection = $this->deps['connections']->find( (int) $request->get_param( 'connection_id' ) );
		if ( null === $connection ) {
			return $this->not_found();
		}
		$status = self::loopback( $this->deps['tokens'], $connection->id(), get_current_user_id() );
		if ( 0 === $status ) {
			return $this->error( 'eorb_scim_check_failed', __( 'This site couldn\'t reach its own address. Check that it can make requests to itself.', 'editorialorbit' ), 502 );
		}
		$received = 200 === $status;
		$active   = $connection->is_active() && 1 === $connection->int( 'scim_enabled' );
		$fix      = '';
		if ( ! $received && 401 === $status && $active ) {
			$fix = __( 'Your server removes the Authorization header before WordPress sees it. On Apache, add "CGIPassAuth On" to .htaccess (or SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1). Ask your host if you can\'t.', 'editorialorbit' );
		} elseif ( ! $received && ! $active ) {
			$fix = __( 'Turn on the connection and automatic account updates, then check again.', 'editorialorbit' );
		} elseif ( ! $received && 403 === $status ) {
			$fix = __( 'Automatic account updates need HTTPS. Use the https:// address of this site.', 'editorialorbit' );
		}

		return new WP_REST_Response(
			array(
				'ok'              => $received,
				'header_received' => $received || ( 401 !== $status && $active ),
				'status'          => $status,
				'fix'             => '' === $fix ? null : $fix,
			)
		);
	}
}
