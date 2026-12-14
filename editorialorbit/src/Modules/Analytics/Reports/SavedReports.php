<?php
/**
 * Saved reports and export definitions in `eorb_reports` (EO-ANA-018, EO-ANA-021).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Reports;

use EditorialOrbit\Core\Database\Repository;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * `kind = saved_report` (a report screen's range, comparison and filters) or
 * `kind = export_definition` (a CSV builder setup). The owner edits and deletes; people it is
 * shared with (roles or users) open and duplicate it, read-only (TC-ANA-018b).
 *
 * @phpstan-type SavedRow array{id: int, owner_id: int, kind: string, name: string, screen: string, state: array<string, mixed>, shared_roles: list<string>, shared_users: list<int>, is_shared: bool, last_run_at: string|null, created_at: string, updated_at: string}
 */
class SavedReports extends Repository {

	public const KINDS   = array( 'saved_report', 'export_definition' );
	public const SCREENS = array( 'overview', 'audience', 'content', 'search', 'losing-traffic', 'ai-assistants', 'goals', 'team', 'post', 'exports' );

	/**
	 * One row.
	 *
	 * @param int $id ID.
	 * @return SavedRow|null
	 */
	public function find( int $id ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- primary key read.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table( 'reports' ), $id ), ARRAY_A );

		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * Rows a user may open: their own and those shared with them or one of their roles.
	 *
	 * @param int    $user_id User.
	 * @param string $kind    Kind.
	 * @return list<SavedRow>
	 */
	public function visible_to( int $user_id, string $kind ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- indexed read.
		$rows = (array) $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE kind = %s AND ( owner_id = %d OR is_shared = 1 ) ORDER BY name ASC, id ASC', $this->table( 'reports' ), $kind, $user_id ), ARRAY_A );
		$out  = array();
		foreach ( $rows as $row ) {
			$saved = self::hydrate( $row );
			if ( $this->can_open( $saved, $user_id ) ) {
				$out[] = $saved;
			}
		}

		return $out;
	}

	/**
	 * Whether a user may open (and duplicate) a row.
	 *
	 * @param array $saved   Row.
	 * @param int   $user_id User.
	 * @phpstan-param SavedRow $saved
	 */
	public function can_open( array $saved, int $user_id ): bool {
		if ( $saved['owner_id'] === $user_id ) {
			return true;
		}
		if ( in_array( $user_id, $saved['shared_users'], true ) ) {
			return true;
		}
		$user = get_userdata( $user_id );

		return false !== $user && array() !== array_intersect( (array) $user->roles, $saved['shared_roles'] );
	}

	/**
	 * Store a row.
	 *
	 * @param int                  $owner_id Owner.
	 * @param string               $kind     Kind.
	 * @param string               $name     Name (1–80).
	 * @param string               $screen   Screen.
	 * @param array<string, mixed> $state    State.
	 * @param array<int, string>   $roles    Shared roles.
	 * @param array<int, int>      $users    Shared users.
	 */
	public function create( int $owner_id, string $kind, string $name, string $screen, array $state, array $roles = array(), array $users = array() ): int {
		$now = $this->now();

		return $this->insert_row(
			'reports',
			array(
				'owner_id'     => $owner_id,
				'kind'         => $kind,
				'name'         => $name,
				'screen'       => $screen,
				'state'        => Json::encode( (object) $state ),
				'shared_roles' => Json::encode( array_values( $roles ) ),
				'shared_users' => Json::encode( array_values( $users ) ),
				'is_shared'    => array() !== $roles || array() !== $users ? 1 : 0,
				'created_at'   => $now,
				'updated_at'   => $now,
			)
		);
	}

	/**
	 * Change a row.
	 *
	 * @param int                  $id      ID.
	 * @param array<string, mixed> $changes `name`, `screen`, `state`, `shared_roles`, `shared_users`, `last_run_at`.
	 */
	public function update( int $id, array $changes ): void {
		$data = array();
		foreach ( array( 'name', 'screen', 'last_run_at' ) as $key ) {
			if ( array_key_exists( $key, $changes ) ) {
				$data[ $key ] = $changes[ $key ];
			}
		}
		if ( array_key_exists( 'state', $changes ) ) {
			$data['state'] = Json::encode( (object) (array) $changes['state'] );
		}
		$current = $this->find( $id );
		$roles   = array_key_exists( 'shared_roles', $changes ) ? array_values( (array) $changes['shared_roles'] ) : ( $current['shared_roles'] ?? array() );
		$users   = array_key_exists( 'shared_users', $changes ) ? array_values( (array) $changes['shared_users'] ) : ( $current['shared_users'] ?? array() );
		if ( array_key_exists( 'shared_roles', $changes ) || array_key_exists( 'shared_users', $changes ) ) {
			$data['shared_roles'] = Json::encode( $roles );
			$data['shared_users'] = Json::encode( $users );
			$data['is_shared']    = array() !== $roles || array() !== $users ? 1 : 0;
		}
		$data['updated_at'] = $this->now();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- update by primary key.
		$this->db->update( $this->table( 'reports' ), $data, array( 'id' => $id ) );
	}

	/**
	 * Delete a row.
	 *
	 * @param int $id ID.
	 */
	public function delete( int $id ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- delete by primary key.
		$this->db->delete( $this->table( 'reports' ), array( 'id' => $id ) );
	}

	/**
	 * A user's report CSV exports, newest first (export history, TC-ANA-021b).
	 *
	 * @param int $user_id User.
	 * @param int $limit   Rows.
	 * @param int $offset  Offset.
	 * @return list<array<string, mixed>>
	 */
	public function export_history( int $user_id, int $limit = 20, int $offset = 0 ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- indexed read.
		$rows = (array) $this->db->get_results( $this->db->prepare( "SELECT id FROM %i WHERE user_id = %d AND type = 'report_csv' ORDER BY id DESC LIMIT %d OFFSET %d", $this->table( 'exports' ), $user_id, max( 1, min( 100, $limit ) ), max( 0, $offset ) ), ARRAY_A );

		return array_values( array_map( static fn( array $row ): array => array( 'id' => (int) $row['id'] ), $rows ) );
	}

	/**
	 * Link an export to the definition it ran.
	 *
	 * @param int $export_id Export.
	 * @param int $report_id Definition.
	 */
	public function link_export( int $export_id, int $report_id ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- update by primary key.
		$this->db->update( $this->table( 'exports' ), array( 'report_id' => $report_id ), array( 'id' => $export_id ) );
	}

	/**
	 * The public shape for a reader.
	 *
	 * @param array $saved   Row.
	 * @param int   $user_id Reader.
	 * @phpstan-param SavedRow $saved
	 * @return array<string, mixed>
	 */
	public function shape( array $saved, int $user_id ): array {
		$owner = get_userdata( $saved['owner_id'] );

		return array(
			'id'           => $saved['id'],
			'name'         => $saved['name'],
			'screen'       => $saved['screen'],
			'state'        => (object) $saved['state'],
			'owner'        => array(
				'id'   => $saved['owner_id'],
				'name' => false === $owner ? '' : $owner->display_name,
			),
			'is_owner'     => $saved['owner_id'] === $user_id,
			'shared_roles' => $saved['shared_roles'],
			'shared_users' => $saved['shared_users'],
			'last_run_at'  => $saved['last_run_at'],
			'updated_at'   => $saved['updated_at'],
		);
	}

	/**
	 * A row from the database.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return SavedRow
	 */
	private static function hydrate( array $row ): array {
		$state = Json::decode_or( is_string( $row['state'] ?? null ) ? $row['state'] : null, array() );
		$roles = Json::decode_or( is_string( $row['shared_roles'] ?? null ) ? $row['shared_roles'] : null, array() );
		$users = Json::decode_or( is_string( $row['shared_users'] ?? null ) ? $row['shared_users'] : null, array() );

		return array(
			'id'           => (int) $row['id'],
			'owner_id'     => (int) $row['owner_id'],
			'kind'         => (string) $row['kind'],
			'name'         => (string) $row['name'],
			'screen'       => (string) $row['screen'],
			'state'        => is_array( $state ) ? $state : array(),
			'shared_roles' => is_array( $roles ) ? array_values( array_map( 'strval', $roles ) ) : array(),
			'shared_users' => is_array( $users ) ? array_values( array_map( 'intval', $users ) ) : array(),
			'is_shared'    => (bool) (int) $row['is_shared'],
			'last_run_at'  => null === $row['last_run_at'] ? null : (string) $row['last_run_at'],
			'created_at'   => (string) $row['created_at'],
			'updated_at'   => (string) $row['updated_at'],
		);
	}
}
