<?php
/**
 * Image attachments in ID order, for the background jobs and counts.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Images;

defined( 'ABSPATH' ) || exit;

/**
 * The only place the Images module reads the posts table directly (codebase.md §4): batches of
 * raster image attachments after an ID, and the counts Optimise existing images shows.
 */
final class ImageRepository {

	/**
	 * MIME types the jobs work on.
	 *
	 * @var list<string>
	 */
	public const MIMES = array( 'image/jpeg', 'image/png', 'image/webp', 'image/avif' );

	/**
	 * Image attachment IDs after an ID, ascending.
	 *
	 * @param int $after_id Last ID done.
	 * @param int $limit    How many.
	 * @return list<int>
	 */
	public function ids_after( int $after_id, int $limit ): array {
		global $wpdb;

		$placeholders = implode( ', ', array_fill( 0, count( self::MIMES ), '%s' ) );
		$args         = array_merge( array( $after_id ), self::MIMES, array( max( 1, $limit ) ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- batch read in ID order; placeholders built above.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND ID > %d AND post_mime_type IN ( {$placeholders} ) ORDER BY ID ASC LIMIT %d", $args ) );

		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Counts for Existing images: all images, never optimised, optimised with other settings,
	 * restored and failed.
	 *
	 * @param string $settings_hash Current settings hash.
	 * @return array{total: int, never: int, stale: int, restored: int, failed: int}
	 */
	public function counts( string $settings_hash ): array {
		global $wpdb;

		$placeholders = implode( ', ', array_fill( 0, count( self::MIMES ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one aggregate read; placeholders built above.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT p.ID, m.meta_value FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type = 'attachment' AND p.post_mime_type IN ( {$placeholders} )", array_merge( array( ImageState::META ), self::MIMES ) ), ARRAY_A );

		$counts = array(
			'total'    => 0,
			'never'    => 0,
			'stale'    => 0,
			'restored' => 0,
			'failed'   => 0,
		);
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			++$counts['total'];
			$state = is_string( $row['meta_value'] ?? null ) ? json_decode( $row['meta_value'], true ) : null;
			if ( ! is_array( $state ) || ! isset( $state['state'] ) ) {
				++$counts['never'];
			} elseif ( ImageState::RESTORED === $state['state'] ) {
				++$counts['restored'];
			} elseif ( ImageState::FAILED === $state['state'] ) {
				++$counts['failed'];
			} elseif ( ( $state['settings_hash'] ?? '' ) !== $settings_hash ) {
				++$counts['stale'];
			}
		}

		return $counts;
	}

	/**
	 * Failed images, newest first.
	 *
	 * @param int $page     Page, from 1.
	 * @param int $per_page Per page.
	 * @return array{ids: list<int>, total: int}
	 */
	public function failed( int $page, int $per_page ): array {
		$query = new \WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => $per_page,
				'paged'          => max( 1, $page ),
				'fields'         => 'ids',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- small list on a settings screen.
					array(
						'key'     => ImageState::META,
						'value'   => '"state":"failed"',
						'compare' => 'LIKE',
					),
				),
			)
		);

		return array(
			'ids'   => array_map( static fn( $post ): int => is_object( $post ) ? (int) $post->ID : (int) $post, $query->posts ),
			'total' => (int) $query->found_posts,
		);
	}
}
