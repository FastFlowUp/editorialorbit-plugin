<?php
/**
 * Labels on records that aren't posts (`eorb_object_terms`, data-model.md §3.14).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Labels;

use EditorialOrbit\Core\Database\DatabaseException;
use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Tasks without a linked post and campaigns keep their label terms here, as
 * `term_taxonomy_id`s, because they aren't in `wp_posts`. When a task gets a post,
 * PostLinker moves its rows to `wp_term_relationships` and calls take().
 */
class ObjectTermsRepository extends Repository {

	/**
	 * Object types stored here.
	 *
	 * @var list<string>
	 */
	public const OBJECT_TYPES = LabelType::OWN_OBJECT_TYPES;

	/**
	 * Term taxonomy IDs on an object, ascending.
	 *
	 * @param string $object_type `task` or `campaign`.
	 * @param int    $object_id   Object ID.
	 * @return list<int>
	 */
	public function term_taxonomy_ids( string $object_type, int $object_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one object's rows.
		$ids = $this->db->get_col(
			$this->db->prepare(
				'SELECT term_taxonomy_id FROM %i WHERE object_type = %s AND object_id = %d ORDER BY term_taxonomy_id ASC',
				$this->table( 'object_terms' ),
				$object_type,
				$object_id
			)
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * Term taxonomy IDs on many objects of one type, by object ID.
	 *
	 * @param string $object_type `task` or `campaign`.
	 * @param int[]  $object_ids  Object IDs.
	 * @return array<int, list<int>>
	 */
	public function term_taxonomy_ids_for( string $object_type, array $object_ids ): array {
		$object_ids = array_values( array_unique( array_filter( array_map( 'intval', $object_ids ) ) ) );
		if ( array() === $object_ids ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $object_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
		$sql = $this->db->prepare(
			"SELECT object_id, term_taxonomy_id FROM %i WHERE object_type = %s AND object_id IN ($placeholders) ORDER BY object_id ASC, term_taxonomy_id ASC",
			array_merge( array( $this->table( 'object_terms' ), $object_type ), $object_ids )
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		$rows = $this->db->get_results( (string) $sql, ARRAY_A );

		$map = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$map[ (int) $row['object_id'] ][] = (int) $row['term_taxonomy_id'];
		}

		return $map;
	}

	/**
	 * Objects of one type that carry a term, ascending.
	 *
	 * @param string $object_type      `task` or `campaign`.
	 * @param int    $term_taxonomy_id Term taxonomy ID.
	 * @return list<int>
	 */
	public function object_ids( string $object_type, int $term_taxonomy_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- indexed lookup.
		$ids = $this->db->get_col(
			$this->db->prepare(
				'SELECT object_id FROM %i WHERE object_type = %s AND term_taxonomy_id = %d ORDER BY object_id ASC',
				$this->table( 'object_terms' ),
				$object_type,
				$term_taxonomy_id
			)
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * Replace an object's terms within one taxonomy; terms of other taxonomies stay.
	 *
	 * @param string $object_type       `task` or `campaign`.
	 * @param int    $object_id         Object ID.
	 * @param string $taxonomy          Taxonomy the new terms belong to.
	 * @param int[]  $term_taxonomy_ids New term taxonomy IDs (all in `$taxonomy`).
	 * @throws DatabaseException When a write fails.
	 */
	public function set( string $object_type, int $object_id, string $taxonomy, array $term_taxonomy_ids ): void {
		$term_taxonomy_ids = array_values( array_unique( array_filter( array_map( 'intval', $term_taxonomy_ids ) ) ) );
		$table             = $this->table( 'object_terms' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one object's rows in one taxonomy.
		$result = $this->db->query(
			(string) $this->db->prepare(
				'DELETE ot FROM %i ot INNER JOIN %i tt ON tt.term_taxonomy_id = ot.term_taxonomy_id WHERE ot.object_type = %s AND ot.object_id = %d AND tt.taxonomy = %s',
				$table,
				$this->db->term_taxonomy,
				$object_type,
				$object_id,
				$taxonomy
			)
		);

		if ( false === $result ) {
			throw new DatabaseException( esc_html( 'Object terms delete failed: ' . $this->db->last_error ) );
		}

		foreach ( $term_taxonomy_ids as $term_taxonomy_id ) {
			$this->insert_row(
				'object_terms',
				array(
					'object_type'      => $object_type,
					'object_id'        => $object_id,
					'term_taxonomy_id' => $term_taxonomy_id,
				),
				array( '%s', '%d', '%d' )
			);
		}
	}

	/**
	 * Remove every row of an object (it was deleted), returning how many went.
	 *
	 * @param string $object_type `task` or `campaign`.
	 * @param int    $object_id   Object ID.
	 */
	public function delete_for_object( string $object_type, int $object_id ): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one object's rows.
		$deleted = $this->db->delete(
			$this->table( 'object_terms' ),
			array(
				'object_type' => $object_type,
				'object_id'   => $object_id,
			),
			array( '%s', '%d' )
		);

		return false === $deleted ? 0 : (int) $deleted;
	}

	/**
	 * Read and remove an object's rows: PostLinker moves them to the linked post.
	 *
	 * @param string $object_type `task` or `campaign`.
	 * @param int    $object_id   Object ID.
	 * @return list<int> The term taxonomy IDs that were removed.
	 */
	public function take( string $object_type, int $object_id ): array {
		$ids = $this->term_taxonomy_ids( $object_type, $object_id );
		$this->delete_for_object( $object_type, $object_id );

		return $ids;
	}

	/**
	 * Rows that use a term (EditorialOrbit's share of a term's use count).
	 *
	 * @param int $term_taxonomy_id Term taxonomy ID.
	 */
	public function count_for_term( int $term_taxonomy_id ): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- indexed count.
		return (int) $this->db->get_var(
			$this->db->prepare(
				'SELECT COUNT(*) FROM %i WHERE term_taxonomy_id = %d',
				$this->table( 'object_terms' ),
				$term_taxonomy_id
			)
		);
	}
}
