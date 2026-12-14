<?php
/**
 * SQL for `eorb_site_term_maps` and `eorb_site_author_maps` (EO-HUB-009).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites\Mappings;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Term maps: a term here (`term_taxonomy_id`: a category, a tag or a label term) → a term on the
 * site in `remote_taxonomy` (`category` or `post_tag`). Author maps: a user here → a user ID on
 * the site. Saving replaces a site's whole list.
 *
 * @phpstan-type TermMap array{term_taxonomy_id: int, remote_taxonomy: string, remote_term_id: int}
 * @phpstan-type AuthorMap array{user_id: int, remote_user_id: int}
 */
class MappingRepository extends Repository {

	/**
	 * A site's term maps.
	 *
	 * @param int $site_id Site.
	 * @return list<TermMap>
	 */
	public function term_maps( int $site_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT term_taxonomy_id, remote_taxonomy, remote_term_id FROM %i WHERE site_id = %d ORDER BY term_taxonomy_id, remote_taxonomy', $this->table( 'site_term_maps' ), $site_id ), ARRAY_A );

		return array_values(
			array_map(
				static fn( array $row ): array => array(
					'term_taxonomy_id' => (int) $row['term_taxonomy_id'],
					'remote_taxonomy'  => (string) $row['remote_taxonomy'],
					'remote_term_id'   => (int) $row['remote_term_id'],
				),
				$rows ?? array()
			)
		);
	}

	/**
	 * A site's author maps.
	 *
	 * @param int $site_id Site.
	 * @return list<AuthorMap>
	 */
	public function author_maps( int $site_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT user_id, remote_user_id FROM %i WHERE site_id = %d ORDER BY user_id', $this->table( 'site_author_maps' ), $site_id ), ARRAY_A );

		return array_values(
			array_map(
				static fn( array $row ): array => array(
					'user_id'        => (int) $row['user_id'],
					'remote_user_id' => (int) $row['remote_user_id'],
				),
				$rows ?? array()
			)
		);
	}

	/**
	 * Replace a site's term maps.
	 *
	 * @param int   $site_id Site.
	 * @param array $maps    Maps.
	 * @phpstan-param list<TermMap> $maps
	 */
	public function replace_term_maps( int $site_id, array $maps ): void {
		// No transaction of its own: a nested START TRANSACTION would commit the caller's.
		(
			function () use ( $site_id, $maps ): void {
				$this->db->delete( $this->table( 'site_term_maps' ), array( 'site_id' => $site_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
				foreach ( $maps as $map ) {
					$this->db->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
						$this->table( 'site_term_maps' ),
						array(
							'site_id'          => $site_id,
							'term_taxonomy_id' => $map['term_taxonomy_id'],
							'remote_taxonomy'  => $map['remote_taxonomy'],
							'remote_term_id'   => $map['remote_term_id'],
						),
						array( '%d', '%d', '%s', '%d' )
					);
				}
			}
		)();
	}

	/**
	 * Replace a site's author maps.
	 *
	 * @param int   $site_id Site.
	 * @param array $maps    Maps.
	 * @phpstan-param list<AuthorMap> $maps
	 */
	public function replace_author_maps( int $site_id, array $maps ): void {
		(
			function () use ( $site_id, $maps ): void {
				$this->db->delete( $this->table( 'site_author_maps' ), array( 'site_id' => $site_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
				foreach ( $maps as $map ) {
					$this->db->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
						$this->table( 'site_author_maps' ),
						array(
							'site_id'        => $site_id,
							'user_id'        => $map['user_id'],
							'remote_user_id' => $map['remote_user_id'],
						),
						array( '%d', '%d', '%d' )
					);
				}
			}
		)();
	}

	/**
	 * Forget a site's maps (the site was removed and added again).
	 *
	 * @param int $site_id Site.
	 */
	public function delete_site( int $site_id ): void {
		$this->db->delete( $this->table( 'site_term_maps' ), array( 'site_id' => $site_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
		$this->db->delete( $this->table( 'site_author_maps' ), array( 'site_id' => $site_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
	}
}
