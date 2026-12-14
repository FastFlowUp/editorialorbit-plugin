<?php
/**
 * Stand-in until the tasks repository exists: no task is ever found.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Capabilities\Lookups;

defined( 'ABSPATH' ) || exit;

/**
 * Every object check on a task fails closed while this is bound.
 */
final class NullTaskLookup implements TaskLookup {

	/**
	 * Nothing to find yet.
	 *
	 * @param int $id Task ID.
	 */
	public function find( int $id ): ?TaskFacts {
		return null;
	}
}
