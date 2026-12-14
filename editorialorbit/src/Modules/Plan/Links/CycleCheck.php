<?php
/**
 * Refuses a Depends on link that would make tasks depend on each other (EO-PLAN-037).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Links;

defined( 'ABSPATH' ) || exit;

/**
 * "A depends on B" closes a cycle when A = B or when B already reaches A by following
 * `depends_on` edges. Walks breadth-first, one query per level.
 */
class CycleCheck {

	/**
	 * Edges.
	 *
	 * @var TaskLinkRepository
	 */
	private TaskLinkRepository $links;

	/**
	 * Build the check.
	 *
	 * @param TaskLinkRepository $links Edges.
	 */
	public function __construct( TaskLinkRepository $links ) {
		$this->links = $links;
	}

	/**
	 * Whether `$task_id depends on $depends_on_id` would create a cycle.
	 *
	 * @param int $task_id       The task that would depend.
	 * @param int $depends_on_id The task it would depend on.
	 */
	public function creates_cycle( int $task_id, int $depends_on_id ): bool {
		if ( $task_id === $depends_on_id ) {
			return true;
		}

		$seen     = array( $depends_on_id => true );
		$frontier = array( $depends_on_id );
		while ( array() !== $frontier ) {
			$next = array();
			foreach ( $this->links->depends_on_of( $frontier ) as $id ) {
				if ( $id === $task_id ) {
					return true;
				}
				if ( ! isset( $seen[ $id ] ) ) {
					$seen[ $id ] = true;
					$next[]      = $id;
				}
			}
			$frontier = $next;
		}

		return false;
	}
}
