<?php
/**
 * SCIM `/Users` (EO-SSO-011, sso.md §5.3).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Scim;

use EditorialOrbit\Modules\Sso\Connections\Connection;
use EditorialOrbit\Modules\Sso\Deprovision\UserDeactivator;
use EditorialOrbit\Modules\Sso\Identity\Attributes;
use EditorialOrbit\Modules\Sso\Identity\EffectiveGroups;
use EditorialOrbit\Modules\Sso\Identity\GroupMapper;
use EditorialOrbit\Modules\Sso\Identity\IdentityLinkRepository;
use EditorialOrbit\Modules\Sso\Identity\IdentityResolver;
use EditorialOrbit\Modules\Sso\Login\SignInFinisher;
use EditorialOrbit\Modules\Sso\Scim\Filter\FilterParser;
use EditorialOrbit\Modules\Sso\Scim\Patch\PatchApplier;
use EditorialOrbit\Modules\Sso\SsoSettings;
use EditorialOrbit\Modules\Sso\Support\SsoLog;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Accounts are created and linked with the same rules as accounts on first sign-in (SCIM
 * emails count as verified; Create accounts on first sign-in doesn't apply). Roles come only
 * from group rules; a `password` is refused; other attributes are kept and ignored. The
 * emergency admin can't be changed (`403`).
 */
class UsersController {

	/**
	 * Attributes we understand; everything else is stored in the link's `attributes.scim`.
	 */
	private const KNOWN = array( 'schemas', 'id', 'externalid', 'username', 'name', 'displayname', 'emails', 'active', 'groups', 'meta', 'password' );

	/**
	 * Collaborators.
	 *
	 * @var array{auth: ScimAuth, links: IdentityLinkRepository, scim_links: ScimLinkRepository, resolver: IdentityResolver, groups: EffectiveGroups, mapper: GroupMapper, deactivator: UserDeactivator, settings: SsoSettings, log: SsoLog}
	 */
	private array $deps;

	/**
	 * Build.
	 *
	 * @param ScimAuth               $auth        Auth.
	 * @param IdentityLinkRepository $links       Links.
	 * @param ScimLinkRepository     $scim_links  SCIM queries.
	 * @param IdentityResolver       $resolver    Identity.
	 * @param EffectiveGroups        $groups      Groups.
	 * @param GroupMapper            $mapper      Rules.
	 * @param UserDeactivator        $deactivator Turn off access.
	 * @param SsoSettings            $settings    Settings.
	 * @param SsoLog                 $log         Log.
	 */
	public function __construct( ScimAuth $auth, IdentityLinkRepository $links, ScimLinkRepository $scim_links, IdentityResolver $resolver, EffectiveGroups $groups, GroupMapper $mapper, UserDeactivator $deactivator, SsoSettings $settings, SsoLog $log ) {
		$this->deps = array(
			'auth'        => $auth,
			'links'       => $links,
			'scim_links'  => $scim_links,
			'resolver'    => $resolver,
			'groups'      => $groups,
			'mapper'      => $mapper,
			'deactivator' => $deactivator,
			'settings'    => $settings,
			'log'         => $log,
		);
	}

	/**
	 * `GET /Users`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, mixed>
	 */
	public function list( WP_REST_Request $request ): array {
		$connection            = $this->deps['auth']->connection();
		$filter                = (string) $request->get_param( 'filter' );
		$terms                 = '' === trim( $filter ) ? array() : FilterParser::parse( $filter, ScimLinkRepository::filterable( 'user' ) );
		list( $start, $count ) = self::paging( $request );

		$found     = $this->deps['scim_links']->search( $connection->link_id(), 'user', $terms, $start - 1, $count );
		$resources = array();
		foreach ( $found['ids'] as $id ) {
			$link = $this->deps['links']->find( $id );
			if ( null !== $link ) {
				$resources[] = ScimSerializer::project( $this->resource( $connection, $link ), (string) $request->get_param( 'attributes' ), (string) $request->get_param( 'excludedAttributes' ) );
			}
		}

		return ScimSerializer::list( $resources, $found['total'], $start );
	}

	/**
	 * `GET /Users/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, mixed>
	 */
	public function get( WP_REST_Request $request ): array {
		$connection = $this->deps['auth']->connection();
		$link       = $this->find( $connection, (string) $request->get_param( 'id' ) );

		return ScimSerializer::project( $this->resource( $connection, $link ), (string) $request->get_param( 'attributes' ), (string) $request->get_param( 'excludedAttributes' ) );
	}

	/**
	 * `POST /Users`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @throws ScimError `400 invalidValue|mutability`, `409 uniqueness`.
	 */
	public function create( WP_REST_Request $request ): WP_REST_Response {
		$connection = $this->deps['auth']->connection();
		$body       = ScimServer::body( $request );
		self::validate( $body );
		$user_name = (string) $body['userName'];
		if ( $this->deps['scim_links']->user_name_taken( $connection->link_id(), $user_name ) ) {
			$this->refuse( 409, 'uniqueness', 'A person with this userName already exists.' );
		}

		$attributes = self::attributes( $body, null );
		// SCIM provisioning is explicit: Create accounts on first sign-in doesn't apply.
		$scim_connection = $connection->with( array( 'jit_enabled' => 1 ) );
		$decision        = $this->deps['resolver']->decide( $scim_connection, $attributes );

		if ( 'existing' === $decision['action'] ) {
			$existing = $this->deps['links']->find( $decision['link_id'] );
			if ( null !== $existing && null !== $existing['scim_id'] ) {
				$this->refuse( 409, 'uniqueness', 'This person is already linked.' );
			}
		}
		if ( 'refuse' === $decision['action'] ) {
			if ( 'email_in_use' === $decision['reason'] ) {
				$this->refuse( 409, 'uniqueness', 'There\'s already an account with this email that can\'t be linked automatically.' );
			}
			$this->refuse( 400, 'invalidValue', 'This person can\'t be given an account on this site (' . $decision['reason'] . ').' );
		}
		if ( $decision['user_id'] > 0 && $this->deps['settings']->is_emergency_admin( $decision['user_id'] ) ) {
			$this->refuse( 403, '', 'The emergency admin can\'t be changed by automatic account updates.' );
		}

		$role    = $this->deps['mapper']->map( $connection, array() )['role'];
		$applied = $this->deps['resolver']->apply( $scim_connection, $attributes, 'scim', $role );
		if ( 'refuse' === $applied['action'] ) {
			$this->refuse( 400, 'invalidValue', 'This person can\'t be given an account on this site (' . $applied['reason'] . ').' );
		}

		$link    = $this->deps['links']->find( $applied['link_id'] );
		$scim_id = wp_generate_uuid4();
		$this->deps['links']->update(
			$applied['link_id'],
			array(
				'scim_id'          => $scim_id,
				'user_name'        => $user_name,
				'scim_external_id' => isset( $body['externalId'] ) ? (string) $body['externalId'] : null,
				'source'           => 'scim',
				'attributes'       => array_merge( null === $link ? array() : $link['attributes'], array( 'scim' => self::extras( $body ) ) ),
			)
		);
		if ( 'link' === $applied['action'] ) {
			$this->deps['log']->log( 'scim.user_updated', $applied['user_id'], array( 'changed' => array( 'linked' ) ), self::actor() );
		}
		if ( false === ( $body['active'] ?? true ) ) {
			$this->deps['deactivator']->deactivate( $applied['user_id'], 'scim' );
		} elseif ( SignInFinisher::is_turned_off( $applied['user_id'] ) ) {
			$this->deps['deactivator']->reactivate( $applied['user_id'], 'scim' );
		}

		$link     = $this->deps['links']->find( $applied['link_id'] );
		$resource = null === $link ? array() : $this->resource( $connection, $link );
		$response = new WP_REST_Response( $resource, 201 );
		$response->header( 'Location', ScimSerializer::location( 'Users', $scim_id ) );

		return $response;
	}

	/**
	 * `PUT /Users/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, mixed>
	 */
	public function replace( WP_REST_Request $request ): array {
		$connection = $this->deps['auth']->connection();
		$link       = $this->find( $connection, (string) $request->get_param( 'id' ) );
		$this->guard_emergency( $link );
		$body = ScimServer::body( $request );
		self::validate( $body );

		return $this->save( $connection, $link, $body );
	}

	/**
	 * `PATCH /Users/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, mixed>
	 */
	public function patch( WP_REST_Request $request ): array {
		$connection = $this->deps['auth']->connection();
		$link       = $this->find( $connection, (string) $request->get_param( 'id' ) );
		$this->guard_emergency( $link );
		$current = $this->resource( $connection, $link );
		$current = array_merge( $current, isset( $link['attributes']['scim'] ) && is_array( $link['attributes']['scim'] ) ? $link['attributes']['scim'] : array() );
		$changed = PatchApplier::apply( $current, ScimServer::body( $request ) );
		if ( ! isset( $changed['userName'] ) || ! is_string( $changed['userName'] ) || '' === $changed['userName'] ) {
			$changed['userName'] = $current['userName'];
		}
		self::validate( $changed );

		return $this->save( $connection, $link, $changed );
	}

	/**
	 * `DELETE /Users/{id}`: access off, SCIM link removed, user and content kept.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function delete( WP_REST_Request $request ): WP_REST_Response {
		$connection = $this->deps['auth']->connection();
		$link       = $this->find( $connection, (string) $request->get_param( 'id' ) );
		$this->guard_emergency( $link );
		$user_id = $link['local_id'];

		if ( ! SignInFinisher::is_turned_off( $user_id ) ) {
			$this->deps['deactivator']->deactivate( $user_id, 'scim' );
		}
		$this->deps['links']->update(
			$link['id'],
			array(
				'scim_id' => null,
				'active'  => 0,
				'source'  => 'scim',
			)
		);
		$this->deps['links']->remove_user_memberships( $connection->link_id(), $user_id );
		$this->deps['log']->log( 'scim.user_deleted', $user_id, array( 'connection' => $connection->slug() ), self::actor() );

		return new WP_REST_Response( null, 204 );
	}

	/**
	 * Apply a full User (PUT, or PATCH after the operations).
	 *
	 * @param Connection           $connection Connection.
	 * @param array<string, mixed> $link       Link.
	 * @param array<string, mixed> $body       User.
	 * @return array<string, mixed>
	 */
	private function save( Connection $connection, array $link, array $body ): array {
		$user_name = (string) $body['userName'];
		if ( $this->deps['scim_links']->user_name_taken( $connection->link_id(), $user_name, $link['id'] ) ) {
			$this->refuse( 409, 'uniqueness', 'A person with this userName already exists.' );
		}
		$user_id = $link['local_id'];
		$changed = array();
		if ( $user_name !== $link['user_name'] ) {
			$changed[] = 'userName';
		}
		$external = isset( $body['externalId'] ) && is_scalar( $body['externalId'] ) ? (string) $body['externalId'] : $link['scim_external_id'];
		if ( $external !== $link['scim_external_id'] ) {
			$changed[] = 'externalId';
		}
		$this->deps['links']->update(
			$link['id'],
			array(
				'user_name'        => $user_name,
				'scim_external_id' => $external,
				'attributes'       => array_merge( $link['attributes'], array( 'scim' => self::extras( $body ) ) ),
			)
		);
		if ( array() !== $changed ) {
			$this->deps['log']->log( 'scim.user_updated', $user_id, array( 'changed' => $changed ), self::actor() );
		}

		$this->deps['resolver']->refresh( $connection, self::attributes( $body, $link ), $user_id, $link['id'], 'scim' );

		$active = $body['active'] ?? null;
		if ( is_string( $active ) ) {
			$active = 'true' === strtolower( $active );
		}
		if ( false === $active && ! SignInFinisher::is_turned_off( $user_id ) ) {
			$this->deps['deactivator']->deactivate( $user_id, 'scim' );
			$this->deps['log']->log( 'scim.user_deactivated', $user_id, array(), self::actor() );
		} elseif ( true === $active && SignInFinisher::is_turned_off( $user_id ) ) {
			$this->deps['deactivator']->reactivate( $user_id, 'scim' );
			$this->deps['log']->log( 'scim.user_updated', $user_id, array( 'changed' => array( 'active' ) ), self::actor() );
		}

		$fresh = $this->deps['links']->find( $link['id'] );

		return $this->resource( $connection, null === $fresh ? $link : $fresh );
	}

	/**
	 * The link for a SCIM ID, or `404 noTarget`.
	 *
	 * @param Connection $connection Connection.
	 * @param string     $scim_id    SCIM ID.
	 * @return array<string, mixed>
	 * @throws ScimError `404 noTarget`.
	 */
	private function find( Connection $connection, string $scim_id ): array {
		$link = $this->deps['links']->find_by_scim_id( $connection->link_id(), 'user', $scim_id );
		if ( null === $link || false === get_userdata( $link['local_id'] ) ) {
			throw new ScimError( 404, 'noTarget', 'No such person.' );
		}

		return $link;
	}

	/**
	 * The User resource; gives people linked by sign-in a SCIM ID on first sight.
	 *
	 * @param Connection           $connection Connection.
	 * @param array<string, mixed> $link       Link.
	 * @return array<string, mixed>
	 */
	private function resource( Connection $connection, array $link ): array {
		if ( null === $link['scim_id'] || '' === $link['scim_id'] ) {
			$link['scim_id'] = wp_generate_uuid4();
			$this->deps['links']->update( (int) $link['id'], array( 'scim_id' => $link['scim_id'] ) );
		}
		$user = get_userdata( (int) $link['local_id'] );

		return ScimSerializer::user( $link, false === $user ? null : $user, $this->deps['scim_links']->groups_of( $connection->link_id(), (int) $link['local_id'] ) );
	}

	/**
	 * Refuse changes to the emergency admin.
	 *
	 * @param array<string, mixed> $link Link.
	 */
	private function guard_emergency( array $link ): void {
		if ( $this->deps['settings']->is_emergency_admin( (int) $link['local_id'] ) ) {
			$this->refuse( 403, '', 'The emergency admin can\'t be changed by automatic account updates.' );
		}
	}

	/**
	 * Throw a refusal.
	 *
	 * @param int    $status    Status.
	 * @param string $scim_type Type.
	 * @param string $detail    Detail.
	 * @return never
	 * @throws ScimError Always.
	 */
	private function refuse( int $status, string $scim_type, string $detail ) {
		throw new ScimError( $status, $scim_type, $detail ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API error, never HTML.
	}

	/**
	 * Check a User body.
	 *
	 * @param array<string, mixed> $body Body.
	 * @throws ScimError `400 mutability` for a password, `400 invalidValue` without userName.
	 */
	private static function validate( array $body ): void {
		foreach ( $body as $key => $value ) {
			if ( 'password' === strtolower( (string) $key ) && null !== $value && '' !== $value ) {
				throw new ScimError( 400, 'mutability', 'Passwords can\'t be set: people sign in through your provider.' );
			}
		}
		if ( ! isset( $body['userName'] ) || ! is_string( $body['userName'] ) || '' === trim( $body['userName'] ) ) {
			throw new ScimError( 400, 'invalidValue', 'userName is required.' );
		}
	}

	/**
	 * Attributes from a User body.
	 *
	 * @param array<string, mixed>      $body Body.
	 * @param array<string, mixed>|null $link Existing link (keeps its provider ID).
	 */
	private static function attributes( array $body, ?array $link ): Attributes {
		$email  = '';
		$emails = isset( $body['emails'] ) && is_array( $body['emails'] ) ? $body['emails'] : array();
		foreach ( $emails as $entry ) {
			if ( is_array( $entry ) && ! empty( $entry['primary'] ) && is_string( $entry['value'] ?? null ) ) {
				$email = $entry['value'];
				break;
			}
		}
		if ( '' === $email ) {
			foreach ( $emails as $entry ) {
				if ( is_array( $entry ) && is_string( $entry['value'] ?? null ) && '' !== $entry['value'] ) {
					$email = $entry['value'];
					break;
				}
			}
		}
		$user_name = (string) $body['userName'];
		if ( '' === $email && is_email( $user_name ) ) {
			$email = $user_name;
		}
		$name = isset( $body['name'] ) && is_array( $body['name'] ) ? $body['name'] : array();

		$external = null !== $link ? (string) $link['external_id'] : ( isset( $body['externalId'] ) && is_scalar( $body['externalId'] ) && '' !== (string) $body['externalId'] ? (string) $body['externalId'] : $user_name );

		return new Attributes(
			array(
				'external_id'    => $external,
				'email'          => $email,
				'email_verified' => true,
				'first_name'     => (string) ( $name['givenName'] ?? '' ),
				'last_name'      => (string) ( $name['familyName'] ?? '' ),
				'display_name'   => (string) ( $body['displayName'] ?? ( $name['formatted'] ?? '' ) ),
			)
		);
	}

	/**
	 * Attributes we don't use, kept as sent (never a password).
	 *
	 * @param array<string, mixed> $body Body.
	 * @return array<string, mixed>
	 */
	private static function extras( array $body ): array {
		$extras = array();
		foreach ( $body as $key => $value ) {
			if ( ! in_array( strtolower( (string) $key ), self::KNOWN, true ) ) {
				$extras[ (string) $key ] = $value;
			}
		}

		return SsoLog::redact( $extras );
	}

	/**
	 * `startIndex` (≥1) and `count` (0–200, default 100).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array{0: int, 1: int}
	 */
	public static function paging( WP_REST_Request $request ): array {
		$start = max( 1, (int) ( $request->get_param( 'startIndex' ) ?? 1 ) );
		$count = $request->get_param( 'count' );
		$count = null === $count ? 100 : max( 0, min( 200, (int) $count ) );

		return array( $start, $count );
	}

	/**
	 * Log args for SCIM changes.
	 *
	 * @return array<string, mixed>
	 */
	public static function actor(): array {
		return array(
			'actor_id'    => 0,
			'actor_label' => SsoLog::ACTOR_SCIM,
			'object_type' => 'scim',
		);
	}
}
