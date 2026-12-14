<?php
/**
 * `eorb_collections` and `eorb_collection_items` (data-model.md §3.18, §3.19).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Library\Collections;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the repository owns these tables.

/**
 * Collections group assets across folders; an asset can be in many (LIB rule 2). Deleting a
 * collection never touches its assets.
 *
 * @phpstan-type CollectionRow array{id: int, name: string, description: string|null, campaign_id: int|null, owner_id: int, created_at: string, updated_at: string, count: int}
 */
class CollectionRepository extends Repository {

	/**
	 * A page of collections with their item counts.
	 *
	 * @param int|null $campaign_id Campaign filter.
	 * @param string   $search      Name search.
	 * @param int      $page        Page.
	 * @param int      $per_page    Per page.
	 * @return array{rows: list<CollectionRow>, total: int}
	 */
	public function search( ?int $campaign_id, string $search, int $page, int $per_page ): array {
		$where  = '1=1';
		$params = array();
		if ( null !== $campaign_id ) {
			$where   .= ' AND c.campaign_id = %d';
			$params[] = $campaign_id;
		}
		if ( '' !== $search ) {
			$where   .= ' AND c.name LIKE %s';
			$params[] = '%' . $this->db->esc_like( $search ) . '%';
		}

		$table = $this->table( 'collections' );
		$items = $this->table( 'collection_items' );
		$total = (int) $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM %i c WHERE $where", array_merge( array( $table ), $params ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed clauses with placeholders.
		$rows  = $this->db->get_results(
			$this->db->prepare(
				"SELECT c.*, (SELECT COUNT(*) FROM %i i WHERE i.collection_id = c.id) AS count FROM %i c WHERE $where ORDER BY c.updated_at DESC, c.id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above.
				array_merge( array( $items, $table ), $params, array( $per_page, max( 0, ( $page - 1 ) * $per_page ) ) )
			),
			ARRAY_A
		);

		return array(
			'rows'  => array_map( array( self::class, 'hydrate' ), (array) $rows ),
			'total' => $total,
		);
	}

	/**
	 * One collection, or null.
	 *
	 * @param int $id Collection.
	 * @return CollectionRow|null
	 */
	public function find( int $id ): ?array {
		$row = $this->db->get_row(
			$this->db->prepare( 'SELECT c.*, (SELECT COUNT(*) FROM %i i WHERE i.collection_id = c.id) AS count FROM %i c WHERE c.id = %d', $this->table( 'collection_items' ), $this->table( 'collections' ), $id ),
			ARRAY_A
		);

		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * Create a collection.
	 *
	 * @param string      $name        Name.
	 * @param string|null $description Description.
	 * @param int|null    $campaign_id Campaign.
	 * @param int         $owner_id    Owner.
	 */
	public function create( string $name, ?string $description, ?int $campaign_id, int $owner_id ): int {
		$now = $this->now();

		return $this->insert_row(
			'collections',
			array(
				'name'        => $name,
				'description' => $description,
				'campaign_id' => $campaign_id,
				'owner_id'    => $owner_id,
				'created_at'  => $now,
				'updated_at'  => $now,
			)
		);
	}

	/**
	 * Update columns.
	 *
	 * @param int                                  $id     Collection.
	 * @param array<string, string|int|float|null> $fields Column => value.
	 */
	public function update( int $id, array $fields ): void {
		$fields['updated_at'] = $this->now();
		$this->db->update( $this->table( 'collections' ), $fields, array( 'id' => $id ) );
	}

	/**
	 * Delete a collection and its memberships (assets stay).
	 *
	 * @param int $id Collection.
	 */
	public function delete( int $id ): void {
		$this->db->delete( $this->table( 'collection_items' ), array( 'collection_id' => $id ), array( '%d' ) );
		$this->db->delete( $this->table( 'collections' ), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * Ordered attachment IDs of a collection.
	 *
	 * @param int $id Collection.
	 * @return list<int>
	 */
	public function items( int $id ): array {
		$ids = $this->db->get_col( $this->db->prepare( 'SELECT attachment_id FROM %i WHERE collection_id = %d ORDER BY position, added_at', $this->table( 'collection_items' ), $id ) );

		return array_map( 'intval', $ids );
	}

	/**
	 * Replace membership and order.
	 *
	 * @param int             $id      Collection.
	 * @param array<int, int> $ids     Ordered attachments.
	 * @param int             $user_id Who adds.
	 */
	public function set_items( int $id, array $ids, int $user_id ): void {
		( function () use ( $id, $ids, $user_id ): void {
				$table = $this->table( 'collection_items' );
				$added = array();
			foreach ( (array) $this->db->get_results( $this->db->prepare( 'SELECT attachment_id, added_by, added_at FROM %i WHERE collection_id = %d', $table, $id ), ARRAY_A ) as $row ) {
				$added[ (int) $row['attachment_id'] ] = $row;
			}
				$this->db->delete( $table, array( 'collection_id' => $id ), array( '%d' ) );
				$now = $this->now();
			foreach ( array_values( $ids ) as $position => $attachment_id ) {
				$this->db->insert(
					$table,
					array(
						'collection_id' => $id,
						'attachment_id' => $attachment_id,
						'position'      => $position,
						'added_by'      => isset( $added[ $attachment_id ] ) ? (int) $added[ $attachment_id ]['added_by'] : $user_id,
						'added_at'      => isset( $added[ $attachment_id ] ) ? (string) $added[ $attachment_id ]['added_at'] : $now,
					),
					array( '%d', '%d', '%d', '%d', '%s' )
				);
			}
		} )();
		$this->update( $id, array() );
	}

	/**
	 * Collections an attachment belongs to.
	 *
	 * @param int $attachment_id Attachment.
	 * @return list<int>
	 */
	public function collections_of( int $attachment_id ): array {
		return array_map( 'intval', $this->db->get_col( $this->db->prepare( 'SELECT collection_id FROM %i WHERE attachment_id = %d', $this->table( 'collection_items' ), $attachment_id ) ) );
	}

	/**
	 * Typed row.
	 *
	 * @param mixed $row Raw row.
	 * @return CollectionRow
	 */
	private static function hydrate( $row ): array {
		$row = (array) $row;

		return array(
			'id'          => (int) $row['id'],
			'name'        => (string) $row['name'],
			'description' => null === $row['description'] ? null : (string) $row['description'],
			'campaign_id' => null === $row['campaign_id'] ? null : (int) $row['campaign_id'],
			'owner_id'    => (int) $row['owner_id'],
			'created_at'  => (string) $row['created_at'],
			'updated_at'  => (string) $row['updated_at'],
			'count'       => (int) ( $row['count'] ?? 0 ),
		);
	}
}
// phpcs:enable
