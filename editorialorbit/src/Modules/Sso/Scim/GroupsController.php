<?php
/**
 * SCIM `/Groups` (EO-SSO-012, sso.md §5.3).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Scim;

use EditorialOrbit\Modules\Sso\Connections\Connection;
use EditorialOrbit\Modules\Sso\Identity\IdentityLinkRepository;
use EditorialOrbit\Modules\Sso\Jobs\GroupRecalcJob;
use EditorialOrbit\Modules\Sso\Scim\Filter\FilterParser;
use EditorialOrbit\Modules\Sso\Scim\Patch\PatchApplier;
use EditorialOrbit\Modules\Sso\Support\SsoLog;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * A group is a `group` row (`external_id` = the SCIM externalId, or the displayName when
 * there's none) and one `member` row per person. Every membership change recalculates the
 * people it touched: at once up to 200, else in batches of 200 (GroupRecalcJob).
 */
class GroupsController {

	/**
	 * Collaborators.
	 *
	 * @var array{auth: ScimAuth, links: IdentityLinkRepository, scim_links: ScimLinkRepository, recalc: GroupRecalcJob, log: SsoLog}
	 */
	private array $deps;

	/**
	 * Build.
	 *
	 * @param ScimAuth               $auth       Auth.
	 * @param IdentityLinkRepository $links      Links.
	 * @param ScimLinkRepository     $scim_links SCIM queries.
	 * @param GroupRecalcJob         $recalc     Recalculation.
	 * @param SsoLog                 $log        Log.
	 */
	public function __construct( ScimAuth $auth, IdentityLinkRepository $links, ScimLinkRepository $scim_links, GroupRecalcJob $recalc, SsoLog $log ) {
		$this->deps = array(
			'auth'       => $auth,
			'links'      => $links,
			'scim_links' => $scim_links,
			'recalc'     => $recalc,
			'log'        => $log,
		);
	}

	/**
	 * `GET /Groups`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, mixed>
	 */
	public function list( WP_REST_Request $request ): array {
		$connection            = $this->deps['auth']->connection();
		$filter                = (string) $request->get_param( 'filter' );
		$terms                 = '' === trim( $filter ) ? array() : FilterParser::parse( $filter, ScimLinkRepository::filterable( 'group' ) );
		list( $start, $count ) = UsersController::paging( $request );
		$found                 = $this->deps['scim_links']->search( $connection->link_id(), 'group', $terms, $start - 1, $count );
		$resources             = array();
		foreach ( $found['ids'] as $id ) {
			$group = $this->deps['links']->find( $id );
			if ( null !== $group ) {
				$resources[] = $this->resource( $connection, $group, $request );
			}
		}

		return ScimSerializer::list( $resources, $found['total'], $start );
	}

	/**
	 * `GET /Groups/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, mixed>
	 */
	public function get( WP_REST_Request $request ): array {
		$connection = $this->deps['auth']->connection();

		return $this->resource( $connection, $this->find( $connection, (string) $request->get_param( 'id' ) ), $request );
	}

	/**
	 * `POST /Groups`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @throws ScimError `400 invalidValue`, `409 uniqueness`.
	 */
	public function create( WP_REST_Request $request ): WP_REST_Response {
		$connection = $this->deps['auth']->connection();
		$body       = ScimServer::body( $request );
		$name       = self::display_name( $body );
		$external   = isset( $body['externalId'] ) && is_scalar( $body['externalId'] ) && '' !== (string) $body['externalId'] ? (string) $body['externalId'] : $name;
		if ( $this->deps['scim_links']->group_taken( $connection->link_id(), $name, $external ) ) {
			throw new ScimError( 409, 'uniqueness', 'A group with this name already exists.' );
		}

		$scim_id = wp_generate_uuid4();
		$id      = $this->deps['links']->insert(
			array(
				'connection_id'    => $connection->link_id(),
				'object_type'      => 'group',
				'external_id'      => $external,
				'scim_id'          => $scim_id,
				'scim_external_id' => isset( $body['externalId'] ) ? (string) $body['externalId'] : null,
				'display_name'     => $name,
				'local_id'         => 0,
				'source'           => 'scim',
			)
		);
		$this->deps['log']->log( 'scim.group_created', $id, array( 'group' => $name ), UsersController::actor() );

		$member_ids = $this->member_ids( $connection, $body['members'] ?? array() );
		$added      = $this->deps['links']->add_members( $connection->link_id(), $external, $member_ids );
		$this->after_change( $connection, $id, $name, $added, array() );

		$group    = $this->deps['links']->find( $id );
		$response = new WP_REST_Response( null === $group ? array() : $this->resource( $connection, $group, $request ), 201 );
		$response->header( 'Location', ScimSerializer::location( 'Groups', $scim_id ) );

		return $response;
	}

	/**
	 * `PUT /Groups/{id}`: name and full member list.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, mixed>
	 */
	public function replace( WP_REST_Request $request ): array {
		$connection = $this->deps['auth']->connection();
		$group      = $this->find( $connection, (string) $request->get_param( 'id' ) );
		$body       = ScimServer::body( $request );
		$this->save( $connection, $group, self::display_name( $body ), $this->member_ids( $connection, $body['members'] ?? array() ) );
		$fresh = $this->deps['links']->find( $group['id'] );

		return $this->resource( $connection, null === $fresh ? $group : $fresh, $request );
	}

	/**
	 * `PATCH /Groups/{id}`: `add`/`remove` members, `replace` displayName or members.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function patch( WP_REST_Request $request ): WP_REST_Response {
		$connection = $this->deps['auth']->connection();
		$group      = $this->find( $connection, (string) $request->get_param( 'id' ) );
		$members    = $this->deps['links']->member_ids( $connection->link_id(), $group['external_id'] );
		$current    = ScimSerializer::group( $group, $this->deps['scim_links']->member_refs( $connection->link_id(), $members ) );
		$changed    = PatchApplier::apply( $current, ScimServer::body( $request ) );

		$this->save( $connection, $group, self::display_name( $changed ), $this->member_ids( $connection, $changed['members'] ?? array() ), $members );

		if ( '' !== (string) $request->get_param( 'attributes' ) ) {
			$fresh = $this->deps['links']->find( $group['id'] );
			return new WP_REST_Response( $this->resource( $connection, null === $fresh ? $group : $fresh, $request ), 200 );
		}

		return new WP_REST_Response( null, 204 );
	}

	/**
	 * `DELETE /Groups/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function delete( WP_REST_Request $request ): WP_REST_Response {
		$connection = $this->deps['auth']->connection();
		$group      = $this->find( $connection, (string) $request->get_param( 'id' ) );
		$removed    = $this->deps['links']->remove_members( $connection->link_id(), $group['external_id'] );
		$this->deps['links']->delete( $group['id'] );
		$this->deps['log']->log(
			'scim.group_deleted',
			$group['id'],
			array(
				'group'   => (string) $group['display_name'],
				'members' => count( $removed ),
			),
			UsersController::actor()
		);
		$this->deps['recalc']->recalculate( $connection, $removed );

		return new WP_REST_Response( null, 204 );
	}

	/**
	 * Rename and set members, then recalculate who changed.
	 *
	 * @param Connection           $connection Connection.
	 * @param array<string, mixed> $group      Group row.
	 * @param string               $name       New name.
	 * @param array<int, int>      $member_ids New members.
	 * @param array<int, int>|null $before     Members before (read when null).
	 * @throws ScimError `409 uniqueness` when the new name is taken.
	 */
	private function save( Connection $connection, array $group, string $name, array $member_ids, ?array $before = null ): void {
		$before = $before ?? $this->deps['links']->member_ids( $connection->link_id(), $group['external_id'] );
		if ( $name !== $group['display_name'] ) {
			if ( $this->deps['scim_links']->group_taken( $connection->link_id(), $name, '\0', $group['id'] ) ) {
				throw new ScimError( 409, 'uniqueness', 'A group with this name already exists.' );
			}
			$this->deps['links']->update( $group['id'], array( 'display_name' => $name ) );
			$this->deps['log']->log(
				'scim.group_updated',
				$group['id'],
				array(
					'group'   => $name,
					'changed' => array( 'displayName' ),
				),
				UsersController::actor()
			);
		}
		$add     = array_values( array_diff( $member_ids, $before ) );
		$drop    = array_values( array_diff( $before, $member_ids ) );
		$added   = $this->deps['links']->add_members( $connection->link_id(), $group['external_id'], $add );
		$removed = array() === $drop ? array() : $this->deps['links']->remove_members( $connection->link_id(), $group['external_id'], $drop );
		$this->after_change( $connection, $group['id'], $name, $added, $removed );
	}

	/**
	 * Log membership changes and recalculate the people they touched.
	 *
	 * @param Connection      $connection Connection.
	 * @param int             $group_id   Group row.
	 * @param string          $name       Group name.
	 * @param array<int, int> $added      Added people.
	 * @param array<int, int> $removed    Removed people.
	 */
	private function after_change( Connection $connection, int $group_id, string $name, array $added, array $removed ): void {
		if ( array() !== $added ) {
			$this->deps['log']->log(
				'scim.group_member_added',
				$group_id,
				array(
					'group'    => $name,
					'count'    => count( $added ),
					'user_ids' => array_slice( $added, 0, 50 ),
				),
				UsersController::actor()
			);
		}
		if ( array() !== $removed ) {
			$this->deps['log']->log(
				'scim.group_member_removed',
				$group_id,
				array(
					'group'    => $name,
					'count'    => count( $removed ),
					'user_ids' => array_slice( $removed, 0, 50 ),
				),
				UsersController::actor()
			);
		}
		$this->deps['recalc']->recalculate( $connection, array_merge( $added, $removed ) );
	}

	/**
	 * User IDs for `members` (`[{value: scim id}]`); unknown IDs are ignored.
	 *
	 * @param Connection $connection Connection.
	 * @param mixed      $members    Members.
	 * @return array<int, int>
	 */
	private function member_ids( Connection $connection, $members ): array {
		$ids = array();
		foreach ( is_array( $members ) ? $members : array() as $member ) {
			if ( is_array( $member ) && is_scalar( $member['value'] ?? null ) ) {
				$ids[] = (string) $member['value'];
			}
		}

		return array_values( array_unique( array_values( $this->deps['scim_links']->users_by_scim_ids( $connection->link_id(), $ids ) ) ) );
	}

	/**
	 * The group for a SCIM ID, or `404 noTarget`.
	 *
	 * @param Connection $connection Connection.
	 * @param string     $scim_id    SCIM ID.
	 * @return array<string, mixed>
	 * @throws ScimError `404 noTarget`.
	 */
	private function find( Connection $connection, string $scim_id ): array {
		$group = $this->deps['links']->find_by_scim_id( $connection->link_id(), 'group', $scim_id );
		if ( null === $group ) {
			throw new ScimError( 404, 'noTarget', 'No such group.' );
		}

		return $group;
	}

	/**
	 * The Group resource with `attributes` / `excludedAttributes` applied.
	 *
	 * @param Connection           $connection Connection.
	 * @param array<string, mixed> $group      Row.
	 * @param WP_REST_Request      $request    Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, mixed>
	 */
	private function resource( Connection $connection, array $group, WP_REST_Request $request ): array {
		$excluded = (string) $request->get_param( 'excludedAttributes' );
		$members  = 1 === preg_match( '/(^|,)\s*members\s*(,|$)/i', $excluded )
			? null
			: $this->deps['scim_links']->member_refs( $connection->link_id(), $this->deps['links']->member_ids( $connection->link_id(), (string) $group['external_id'] ) );

		return ScimSerializer::project( ScimSerializer::group( $group, $members ), (string) $request->get_param( 'attributes' ), $excluded );
	}

	/**
	 * `displayName`, required.
	 *
	 * @param array<string, mixed> $body Body.
	 * @throws ScimError `400 invalidValue`.
	 */
	private static function display_name( array $body ): string {
		foreach ( $body as $key => $value ) {
			if ( 'displayname' === strtolower( (string) $key ) && is_string( $value ) && '' !== trim( $value ) ) {
				return trim( $value );
			}
		}

		throw new ScimError( 400, 'invalidValue', 'displayName is required.' );
	}
}
