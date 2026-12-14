<?php
/**
 * Finds the facts about a task for the meta capabilities.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Capabilities\Lookups;

defined( 'ABSPATH' ) || exit;

/**
 * Implemented by the tasks repository; bound in the container as TaskLookup::class.
 */
interface TaskLookup {

	/**
	 * The task's facts, or null when it doesn't exist.
	 *
	 * @param int $id Task ID.
	 */
	public function find( int $id ): ?TaskFacts;
}
