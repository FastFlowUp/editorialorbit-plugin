<?php
/**
 * Which posts a report reader may see (ANA rule 6).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Reports;

defined( 'ABSPATH' ) || exit;

/**
 * The SQL form of `read_post`, for report queries over many posts. Posts with a public status
 * are readable by everyone; private ones need the post type's own `read_private_posts`
 * capability, any other status its `edit_others_posts`, or being the author.
 */
final class PostAccess {

	/**
	 * A condition on the posts alias `p`. Rows without a post (the unmatched total) pass.
	 *
	 * @param int $user_id Reader.
	 * @return array{0: string, 1: list<int|string>} Condition and its arguments.
	 */
	public static function sql( int $user_id ): array {
		$public  = array_values( get_post_stati( array( 'public' => true ) ) );
		$public  = array_map( 'strval', array_merge( $public, array( 'inherit' ) ) );
		$private = array();
		$others  = array();
		foreach ( get_post_types( array(), 'objects' ) as $type ) {
			if ( user_can( $user_id, (string) $type->cap->read_private_posts ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the post type's capability.
				$private[] = $type->name;
			}
			if ( user_can( $user_id, (string) $type->cap->edit_others_posts ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the post type's capability.
				$others[] = $type->name;
			}
		}

		$sql  = '(p.ID IS NULL OR p.post_author = %d OR p.post_status IN (' . self::marks( $public ) . ')';
		$args = array_merge( array( $user_id ), $public );
		if ( array() !== $private ) {
			$sql .= " OR (p.post_status = 'private' AND p.post_type IN (" . self::marks( $private ) . '))';
			$args = array_merge( $args, $private );
		}
		if ( array() !== $others ) {
			$sql .= " OR (p.post_status <> 'private' AND p.post_type IN (" . self::marks( $others ) . '))';
			$args = array_merge( $args, $others );
		}

		return array( $sql . ')', $args );
	}

	/**
	 * `%s` placeholders.
	 *
	 * @param array<int, string> $values Values.
	 */
	private static function marks( array $values ): string {
		return implode( ', ', array_fill( 0, count( $values ), '%s' ) );
	}
}
