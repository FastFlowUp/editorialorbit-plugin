<?php
/**
 * Add, remove and list Depends on, Blocks and Related links (EO-PLAN-037).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Links;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Support\Url;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

/**
 * `blocks` is stored as the reverse `depends_on`. Dependencies are informational and never
 * block a status change (Plan rule 14). Links are logged on the task they were added from
 * (`task.link_added`, `task.link_removed`) and announced with `eorb_task_link_saved`.
 */
class LinkService {

	public const TYPE_BLOCKS = 'blocks';

	/**
	 * Types a request may ask for.
	 *
	 * @var list<string>
	 */
	public const TYPES = array( TaskLinkRepository::DEPENDS_ON, self::TYPE_BLOCKS, TaskLinkRepository::RELATED );

	/**
	 * Link storage.
	 *
	 * @var TaskLinkRepository
	 */
	private TaskLinkRepository $links;

	/**
	 * Cycle check.
	 *
	 * @var CycleCheck
	 */
	private CycleCheck $cycles;

	/**
	 * Tasks.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Status labels.
	 *
	 * @var StatusRegistry
	 */
	private StatusRegistry $statuses;

	/**
	 * Activity log.
	 *
	 * @var ActivityLogger
	 */
	private ActivityLogger $activity;

	/**
	 * Build the service.
	 *
	 * @param TaskLinkRepository $links    Link storage.
	 * @param CycleCheck         $cycles   Cycle check.
	 * @param TaskRepository     $tasks    Tasks.
	 * @param StatusRegistry     $statuses Status labels.
	 * @param ActivityLogger     $activity Activity log.
	 */
	public function __construct( TaskLinkRepository $links, CycleCheck $cycles, TaskRepository $tasks, StatusRegistry $statuses, ActivityLogger $activity ) {
		$this->links    = $links;
		$this->cycles   = $cycles;
		$this->tasks    = $tasks;
		$this->statuses = $statuses;
		$this->activity = $activity;
	}

	/**
	 * Add a link from a task.
	 *
	 * @param Task   $task           The task the link is added from.
	 * @param int    $linked_task_id The other task (must exist; the caller checks it can be viewed).
	 * @param string $type           `depends_on`, `blocks` or `related`.
	 * @return array<string, mixed> The link as seen from `$task`.
	 * @throws RestError 400 for a bad type, the same task or a cycle; 404 for a missing task; 409 for a duplicate.
	 */
	public function add( Task $task, int $linked_task_id, string $type ): array {
		if ( ! in_array( $type, self::TYPES, true ) ) {
			throw new RestError( 'rest_invalid_param', __( 'Choose Depends on, Blocks or Related.', 'editorialorbit' ), 400, array( 'params' => array( 'type' => __( 'Choose Depends on, Blocks or Related.', 'editorialorbit' ) ) ) );
		}
		if ( $linked_task_id === $task->id ) {
			throw new RestError( 'rest_invalid_param', __( 'A task can\'t be linked to itself.', 'editorialorbit' ), 400, array( 'params' => array( 'linked_task_id' => __( 'A task can\'t be linked to itself.', 'editorialorbit' ) ) ) );
		}
		$other = $this->tasks->get( $linked_task_id );
		if ( null === $other ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that.', 'editorialorbit' ), 404 );
		}

		// Stored direction: `blocks` is the other task depending on this one.
		$from   = self::TYPE_BLOCKS === $type ? $other->id : $task->id;
		$to     = self::TYPE_BLOCKS === $type ? $task->id : $other->id;
		$stored = TaskLinkRepository::RELATED === $type ? TaskLinkRepository::RELATED : TaskLinkRepository::DEPENDS_ON;

		if ( $this->links->exists( $from, $to, $stored ) ) {
			throw new RestError( 'eorb_link_exists', __( 'These tasks are already linked that way.', 'editorialorbit' ), 409 );
		}
		if ( TaskLinkRepository::DEPENDS_ON === $stored && $this->cycles->creates_cycle( $from, $to ) ) {
			throw new RestError( 'eorb_link_cycle', __( 'That would make the tasks depend on each other.', 'editorialorbit' ), 400 );
		}

		$id = $this->links->insert( $from, $to, $stored, get_current_user_id() );

		$this->activity->log(
			'task.link_added',
			'task',
			$task->id,
			array(
				'after' => array(
					'link_id'        => $id,
					'linked_task_id' => $other->id,
					'type'           => $type,
				),
			)
		);

		/**
		 * Fires after a link between two tasks is added.
		 *
		 * @param int    $task_id        The task (for `depends_on`, the one that depends).
		 * @param int    $linked_task_id The linked task.
		 * @param string $type           Stored type: `depends_on` or `related`.
		 * @param bool   $created        True: the link is new.
		 */
		do_action( 'eorb_task_link_saved', $from, $to, $stored, true );

		return $this->item( $id, $type, $other );
	}

	/**
	 * Remove a link that touches the task.
	 *
	 * @param Task $task    The task the link is removed from.
	 * @param int  $link_id Link ID.
	 * @return bool False when the link doesn't exist or doesn't touch the task.
	 */
	public function remove( Task $task, int $link_id ): bool {
		$link = $this->links->find( $link_id );
		if ( null === $link || ( $link['task_id'] !== $task->id && $link['linked_task_id'] !== $task->id ) ) {
			return false;
		}

		if ( ! $this->links->delete( $link_id ) ) {
			return false;
		}

		$this->activity->log(
			'task.link_removed',
			'task',
			$task->id,
			array(
				'before' => array(
					'link_id'        => $link_id,
					'linked_task_id' => $link['task_id'] === $task->id ? $link['linked_task_id'] : $link['task_id'],
					'type'           => self::type_from( $task->id, $link ),
				),
			)
		);

		return true;
	}

	/**
	 * The links of a task grouped by type, as seen from the task, keeping only linked tasks
	 * the user can view (Plan rule 6).
	 *
	 * @param Task $task Task.
	 * @return array{depends_on: list<array<string, mixed>>, blocks: list<array<string, mixed>>, related: list<array<string, mixed>>}
	 */
	public function grouped( Task $task ): array {
		$depends_on = array();
		$blocks     = array();
		$related    = array();

		$links  = $this->links->for_task( $task->id );
		$others = array();
		foreach ( $links as $link ) {
			$others[] = $link['task_id'] === $task->id ? $link['linked_task_id'] : $link['task_id'];
		}

		$by_id = array();
		foreach ( $this->tasks->get_many( array_values( array_unique( $others ) ) ) as $other ) {
			$by_id[ $other->id ] = $other;
		}

		foreach ( $links as $index => $link ) {
			$other = $by_id[ $others[ $index ] ] ?? null;
			if ( null === $other || ! current_user_can( 'eorb_view_task', $other->id ) ) {
				continue;
			}
			$type = self::type_from( $task->id, $link );
			$item = $this->item( $link['id'], $type, $other );
			if ( TaskLinkRepository::DEPENDS_ON === $type ) {
				$depends_on[] = $item;
			} elseif ( self::TYPE_BLOCKS === $type ) {
				$blocks[] = $item;
			} else {
				$related[] = $item;
			}
		}

		return array(
			TaskLinkRepository::DEPENDS_ON => $depends_on,
			self::TYPE_BLOCKS              => $blocks,
			TaskLinkRepository::RELATED    => $related,
		);
	}

	/**
	 * A link as seen from one task: `blocks` when the other task depends on it.
	 *
	 * @param int                                                    $task_id Task.
	 * @param array{task_id: int, linked_task_id: int, type: string} $link    Link row.
	 */
	private static function type_from( int $task_id, array $link ): string {
		if ( TaskLinkRepository::RELATED === $link['type'] ) {
			return TaskLinkRepository::RELATED;
		}

		return $link['task_id'] === $task_id ? TaskLinkRepository::DEPENDS_ON : self::TYPE_BLOCKS;
	}

	/**
	 * TaskLite plus status: `{link_id, type, id, ref, title, status, status_label, page_url, done, archived}`.
	 * `done` is true when the task is Published or completed (no "Waiting on" marker).
	 *
	 * @param int    $link_id Link ID.
	 * @param string $type    Type as seen from the task.
	 * @param Task   $other   The linked task.
	 * @return array<string, mixed>
	 */
	private function item( int $link_id, string $type, Task $other ): array {
		return array(
			'link_id'      => $link_id,
			'type'         => $type,
			'id'           => $other->id,
			'ref'          => $other->ref(),
			'title'        => $other->title,
			'status'       => $other->status,
			'status_label' => $this->statuses->label( $other->status, $other->is_sent_back ),
			'page_url'     => Url::task( $other->id ),
			'done'         => StatusRegistry::PUBLISHED === $other->status || null !== $other->completed_at,
			'archived'     => null !== $other->archived_at,
		);
	}
}
