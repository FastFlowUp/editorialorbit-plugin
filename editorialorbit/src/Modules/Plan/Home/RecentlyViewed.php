<?php
/**
 * Recently viewed tasks and campaigns (EO-PLAN-039), kept in user meta `eorb_recent`.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Home;

use EditorialOrbit\Core\Refs;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Support\Dates;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * Stored per site with update_user_option() as JSON `[{type, id, at}]`, newest first, at
 * most 10 distinct items (data-model §7). Archived tasks, deleted campaigns and anything the
 * user can no longer see are left out when the list is read; they stay stored so access
 * coming back brings them back until newer views push them out.
 */
class RecentlyViewed {

	public const META_KEY = 'eorb_recent';

	public const MAX = 10;

	public const TYPES = array( 'task', 'campaign' );

	/**
	 * Tasks.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Campaign titles.
	 *
	 * @var HomeQuery
	 */
	private HomeQuery $query;

	/**
	 * Build the list.
	 *
	 * @param TaskRepository $tasks Tasks.
	 * @param HomeQuery      $query Campaign titles.
	 */
	public function __construct( TaskRepository $tasks, HomeQuery $query ) {
		$this->tasks = $tasks;
		$this->query = $query;
	}

	/**
	 * Record a view. False when the item doesn't exist or the user can't see it.
	 *
	 * @param int    $user_id User.
	 * @param string $type    `task` or `campaign`.
	 * @param int    $id      Item ID.
	 */
	public function record( int $user_id, string $type, int $id ): bool {
		if ( ! in_array( $type, self::TYPES, true ) || $id <= 0 ) {
			return false;
		}

		$entries = array(
			array(
				'type' => $type,
				'id'   => $id,
				'at'   => Dates::now_utc(),
			),
		);
		// An archived task still opens on the task page, so its view is recorded (the card
		// leaves it out until it's restored).
		if ( array() === $this->resolve( $entries, $user_id, true ) ) {
			return false;
		}

		foreach ( $this->stored( $user_id ) as $entry ) {
			if ( $entry['type'] !== $type || $entry['id'] !== $id ) {
				$entries[] = $entry;
			}
		}

		update_user_option( $user_id, self::META_KEY, Json::encode( array_slice( $entries, 0, self::MAX ) ) );

		return true;
	}

	/**
	 * The card's items: `[{type, id, ref, title, display_title, viewed_at}]`, newest first, only what the
	 * user can still see.
	 *
	 * @param int $user_id User.
	 * @return list<array{type: string, id: int, ref: string, title: string, display_title: string, viewed_at: string|null, post_type?: string, post_type_label?: string}>
	 */
	public function items( int $user_id ): array {
		return $this->resolve( $this->stored( $user_id ), $user_id );
	}

	/**
	 * The stored entries, cleaned.
	 *
	 * @param int $user_id User.
	 * @return list<array{type: string, id: int, at: string}>
	 */
	public function stored( int $user_id ): array {
		$raw     = get_user_option( self::META_KEY, $user_id );
		$decoded = is_string( $raw ) ? Json::decode_or( $raw, array() ) : array();

		$entries = array();
		foreach ( is_array( $decoded ) ? $decoded : array() as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['type'], $entry['id'] ) || ! in_array( $entry['type'], self::TYPES, true ) || ! is_numeric( $entry['id'] ) ) {
				continue;
			}

			$entries[] = array(
				'type' => (string) $entry['type'],
				'id'   => (int) $entry['id'],
				'at'   => isset( $entry['at'] ) && is_string( $entry['at'] ) ? $entry['at'] : '',
			);
		}

		return array_slice( $entries, 0, self::MAX );
	}

	/**
	 * Turn entries into card items, leaving out what's gone or hidden.
	 *
	 * @param list<array{type: string, id: int, at: string}> $entries          Entries.
	 * @param int                                            $user_id          User.
	 * @param bool                                           $include_archived Keep archived tasks.
	 * @return list<array{type: string, id: int, ref: string, title: string, display_title: string, viewed_at: string|null, post_type?: string, post_type_label?: string}>
	 */
	private function resolve( array $entries, int $user_id, bool $include_archived = false ): array {
		$task_ids     = array();
		$campaign_ids = array();
		foreach ( $entries as $entry ) {
			if ( 'task' === $entry['type'] ) {
				$task_ids[] = $entry['id'];
			} else {
				$campaign_ids[] = $entry['id'];
			}
		}

		$tasks = array();
		foreach ( $this->tasks->get_many( $task_ids ) as $task ) {
			if ( ( $include_archived || null === $task->archived_at ) && user_can( $user_id, 'eorb_view_task', $task->id ) ) {
				$tasks[ $task->id ] = $task;
			}
		}
		$campaigns = $this->query->campaign_titles( $campaign_ids );

		$items = array();
		foreach ( $entries as $entry ) {
			$id = $entry['id'];
			if ( 'task' === $entry['type'] ) {
				if ( ! isset( $tasks[ $id ] ) ) {
					continue;
				}
				$ref     = $tasks[ $id ]->ref();
				$title   = $tasks[ $id ]->title;
				$display = $tasks[ $id ]->display_title();
				$type    = $tasks[ $id ]->post_type;
				$object  = get_post_type_object( $type );
				$extra   = array(
					'post_type'       => $type,
					'post_type_label' => null !== $object ? (string) $object->labels->singular_name : $type,
				);
			} else {
				if ( ! isset( $campaigns[ $id ] ) || ! user_can( $user_id, 'eorb_view_campaign', $id ) ) {
					continue;
				}
				$ref     = Refs::campaign( $id );
				$title   = $campaigns[ $id ];
				$display = $title;
				$extra   = array();
			}

			$items[] = array(
				'type'          => $entry['type'],
				'id'            => $id,
				'ref'           => $ref,
				'title'         => $title,
				'display_title' => $display,
				'viewed_at'     => '' === $entry['at'] ? null : Dates::to_iso( $entry['at'] ),
			) + $extra;
		}

		return $items;
	}
}
