<?php
/**
 * Storage for content versions (`eorb_content_versions`, data-model.md §3.30).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Editor;

use EditorialOrbit\Core\Database\DatabaseException;
use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * The only place version SQL is written. Versions are append-only; the next number is taken
 * as `MAX(version) + 1` inside the insert, and retried once if two requests race for it.
 */
class VersionRepository extends Repository {

	/**
	 * Add a version and return it.
	 *
	 * @param int         $content_id Content.
	 * @param string      $doc        Doc JSON.
	 * @param string      $title      Title.
	 * @param string      $label      Label.
	 * @param string|null $step_event Step event.
	 * @param int|null    $step_id    Step.
	 * @param int         $author_id  Who.
	 * @param string|null $created_at When (UTC, `Y-m-d H:i:s`); now when null.
	 * @throws DatabaseException When the insert fails.
	 */
	public function add( int $content_id, string $doc, string $title, string $label, ?string $step_event, ?int $step_id, int $author_id, ?string $created_at = null ): ContentVersion {
		$created_at = $created_at ?? $this->now();
		$table      = $this->table( 'content_versions' );

		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- append-only write.
			$result = $this->db->query(
				(string) $this->db->prepare(
					'INSERT INTO %i (content_id, version, doc, title, label, step_event, step_id, author_id, created_at)'
					. ' SELECT %d, COALESCE( MAX( version ), 0 ) + 1, %s, %s, %s, NULLIF( %s, \'\' ), NULLIF( %d, 0 ), %d, %s FROM %i WHERE content_id = %d',
					$table,
					$content_id,
					$doc,
					mb_substr( $title, 0, 200 ),
					mb_substr( $label, 0, 100 ),
					(string) $step_event,
					(int) $step_id,
					$author_id,
					$created_at,
					$table,
					$content_id
				)
			);
			if ( false !== $result ) {
				$version = $this->find_by_id( (int) $this->db->insert_id );
				if ( null !== $version ) {
					return $version;
				}
			}
			if ( ! str_contains( $this->db->last_error, 'Duplicate' ) ) {
				break;
			}
		}

		throw new DatabaseException( esc_html( sprintf( 'Insert into content_versions failed: %s', $this->db->last_error ) ) );
	}

	/**
	 * One version of a content by number.
	 *
	 * @param int $content_id Content.
	 * @param int $version    Version number.
	 */
	public function find( int $content_id, int $version ): ?ContentVersion {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- unique key read.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE content_id = %d AND version = %d', $this->table( 'content_versions' ), $content_id, $version ), ARRAY_A );

		return is_array( $row ) ? ContentVersion::from_row( $row ) : null;
	}

	/**
	 * The newest version of a content.
	 *
	 * @param int $content_id Content.
	 */
	public function latest( int $content_id ): ?ContentVersion {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- unique key read.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE content_id = %d ORDER BY version DESC LIMIT 1', $this->table( 'content_versions' ), $content_id ), ARRAY_A );

		return is_array( $row ) ? ContentVersion::from_row( $row ) : null;
	}

	/**
	 * A page of versions, newest first, without their docs.
	 *
	 * @param int $content_id Content.
	 * @param int $limit      Page size.
	 * @param int $offset     Rows to skip.
	 * @return list<ContentVersion>
	 */
	public function page( int $content_id, int $limit, int $offset ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- list read.
		$rows = $this->db->get_results(
			$this->db->prepare(
				'SELECT id, content_id, version, \'\' AS doc, title, label, step_event, step_id, author_id, created_at FROM %i WHERE content_id = %d ORDER BY version DESC LIMIT %d OFFSET %d',
				$this->table( 'content_versions' ),
				$content_id,
				max( 1, $limit ),
				max( 0, $offset )
			),
			ARRAY_A
		);

		return array_values( array_map( array( ContentVersion::class, 'from_row' ), is_array( $rows ) ? $rows : array() ) );
	}

	/**
	 * How many versions a content has.
	 *
	 * @param int $content_id Content.
	 */
	public function count( int $content_id ): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- count read.
		return (int) $this->db->get_var( $this->db->prepare( 'SELECT COUNT(*) FROM %i WHERE content_id = %d', $this->table( 'content_versions' ), $content_id ) );
	}

	/**
	 * One version by row ID.
	 *
	 * @param int $id Row ID.
	 */
	private function find_by_id( int $id ): ?ContentVersion {
		if ( $id <= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- primary key read.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table( 'content_versions' ), $id ), ARRAY_A );

		return is_array( $row ) ? ContentVersion::from_row( $row ) : null;
	}
}
