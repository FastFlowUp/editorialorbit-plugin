<?php
/**
 * Saved views (`eorb_saved_views`).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\SavedViews;

use EditorialOrbit\Core\Database\DatabaseException;
use EditorialOrbit\Core\Database\Repository;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * The only SQL for saved views. Sharing is stored as JSON lists (`shared_roles`,
 * `shared_users`) with `is_shared` as the index flag, so a list read takes the user's own views
 * and every shared one in the namespace; SavedViewService keeps those the user may see.
 */
class SavedViewRepository extends Repository {

	/**
	 * One view.
	 *
	 * @param int $id View ID.
	 */
	public function get( int $id ): ?SavedView {
		if ( $id <= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single-row read.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table( 'saved_views' ), $id ), ARRAY_A );

		return is_array( $row ) ? SavedView::from_row( $row ) : null;
	}

	/**
	 * A user's own views and every shared view in a namespace, by name.
	 *
	 * @param int    $owner_id   User ID.
	 * @param string $view_space Namespace.
	 * @return list<SavedView>
	 */
	public function own_and_shared( int $owner_id, string $view_space ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- list read, small table.
		$rows = $this->db->get_results(
			$this->db->prepare(
				'SELECT * FROM %i WHERE namespace = %s AND ( owner_id = %d OR is_shared = 1 ) ORDER BY name ASC, id ASC',
				$this->table( 'saved_views' ),
				$view_space,
				$owner_id
			),
			ARRAY_A
		);

		$views = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) ) {
				$views[] = SavedView::from_row( $row );
			}
		}

		return $views;
	}

	/**
	 * Insert a view and return its ID.
	 *
	 * @param int                  $owner_id Owner.
	 * @param array<string, mixed> $fields   `namespace`, `name`, `view_type`, `state`, `shared_roles`, `shared_users`.
	 * @throws DatabaseException When the insert fails.
	 */
	public function insert( int $owner_id, array $fields ): int {
		$now = $this->now();

		return $this->insert_row(
			'saved_views',
			array(
				'owner_id'   => $owner_id,
				'created_at' => $now,
				'updated_at' => $now,
			) + self::columns( $fields ),
			null
		);
	}

	/**
	 * Change a view.
	 *
	 * @param int                  $id     View ID.
	 * @param array<string, mixed> $fields Fields to change (as insert()).
	 * @throws DatabaseException When the update fails.
	 */
	public function update( int $id, array $fields ): void {
		$data = self::columns( $fields );
		if ( array() === $data ) {
			return;
		}
		$data['updated_at'] = $this->now();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- write.
		$result = $this->db->update( $this->table( 'saved_views' ), $data, array( 'id' => $id ) );
		if ( false === $result ) {
			throw new DatabaseException( esc_html( 'Saved view update failed: ' . $this->db->last_error ) );
		}
	}

	/**
	 * Delete a view (saved views have no soft delete: "gone for everyone", TC-PLAN-015e).
	 *
	 * @param int $id View ID.
	 */
	public function delete( int $id ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- write.
		return false !== $this->db->delete( $this->table( 'saved_views' ), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * Delete every view a user owns (their account is deleted).
	 *
	 * @param int $owner_id User ID.
	 */
	public function delete_owned_by( int $owner_id ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- write.
		$this->db->delete( $this->table( 'saved_views' ), array( 'owner_id' => $owner_id ), array( '%d' ) );
	}

	/**
	 * Row columns from fields; JSON for the state and the share lists.
	 *
	 * @param array<string, mixed> $fields Fields.
	 * @return array<string, string|int>
	 */
	private static function columns( array $fields ): array {
		$data = array();
		foreach ( array( 'namespace', 'name', 'view_type' ) as $key ) {
			if ( array_key_exists( $key, $fields ) && is_string( $fields[ $key ] ) ) {
				$data[ $key ] = $fields[ $key ];
			}
		}
		if ( array_key_exists( 'state', $fields ) && is_array( $fields['state'] ) ) {
			$data['state'] = Json::encode( (object) $fields['state'] );
		}

		$sharing = false;
		foreach ( array( 'shared_roles', 'shared_users' ) as $key ) {
			if ( array_key_exists( $key, $fields ) && is_array( $fields[ $key ] ) ) {
				$data[ $key ] = Json::encode( array_values( $fields[ $key ] ) );
				$sharing      = true;
			}
		}
		if ( $sharing ) {
			$roles             = isset( $fields['shared_roles'] ) && is_array( $fields['shared_roles'] ) ? $fields['shared_roles'] : array();
			$users             = isset( $fields['shared_users'] ) && is_array( $fields['shared_users'] ) ? $fields['shared_users'] : array();
			$data['is_shared'] = array() !== $roles || array() !== $users ? 1 : 0;
		}

		return $data;
	}
}
