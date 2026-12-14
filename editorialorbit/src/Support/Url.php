<?php
/**
 * URLs for EditorialOrbit admin pages.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Builds wp-admin links such as `admin.php?page=eorb-task&id=12`.
 */
final class Url {

	/**
	 * Link to an EditorialOrbit admin page.
	 *
	 * @param string                    $page Page slug, e.g. `eorb-plan`.
	 * @param array<string, int|string> $args Extra query arguments.
	 */
	public static function admin( string $page, array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => $page ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Link to a task page.
	 *
	 * @param int    $task_id Task ID.
	 * @param string $tab     Tab to open, e.g. `write`.
	 */
	public static function task( int $task_id, string $tab = '' ): string {
		$args = array( 'id' => $task_id );

		if ( '' !== $tab ) {
			$args['tab'] = $tab;
		}

		return self::admin( 'eorb-task', $args );
	}
}
