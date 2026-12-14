<?php
/**
 * Watch and stop watching, auto-watch and the follower notification (EO-PLAN-036).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Watchers;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * The manual toggle is logged (`task.watched`, `task.unwatched`); auto-watch is not. Every
 * change fires `eorb_task_watched`. Follower notifications are created inline with the event's
 * other notifications (`eorb_watch_notify` in jobs.md: no job); Notifier drops the actor, people
 * who can't view the task now (CORE rule 6) and people already told about the task by a more
 * specific event in the same moment.
 */
class WatchService {

	public const OBJECT_TASK = 'task';

	/**
	 * Auto-watch events (`eorb_auto_watch_events`).
	 */
	public const EVENT_CREATED   = 'created';
	public const EVENT_ASSIGNED  = 'assigned';
	public const EVENT_MENTIONED = 'mentioned';

	/**
	 * Storage.
	 *
	 * @var WatcherRepository
	 */
	private WatcherRepository $watchers;

	/**
	 * Activity log.
	 *
	 * @var ActivityLogger
	 */
	private ActivityLogger $activity;

	/**
	 * Notifications; null when the notifications area isn't loaded.
	 *
	 * @var Notifier|null
	 */
	private ?Notifier $notifier;

	/**
	 * Build the service.
	 *
	 * @param WatcherRepository $watchers Storage.
	 * @param ActivityLogger    $activity Activity log.
	 * @param Notifier|null     $notifier Notifications.
	 */
	public function __construct( WatcherRepository $watchers, ActivityLogger $activity, ?Notifier $notifier ) {
		$this->watchers = $watchers;
		$this->activity = $activity;
		$this->notifier = $notifier;
	}

	/**
	 * Start watching a task (`PUT /tasks/{id}/watch`).
	 *
	 * @param int $task_id Task.
	 * @param int $user_id User.
	 * @return array{watching: bool, watcher_count: int}
	 */
	public function watch( int $task_id, int $user_id ): array {
		$source = $this->watchers->source( self::OBJECT_TASK, $task_id, $user_id );
		if ( WatcherRepository::SOURCE_MANUAL !== $source && WatcherRepository::SOURCE_AUTO !== $source ) {
			$this->watchers->set( self::OBJECT_TASK, $task_id, $user_id, WatcherRepository::SOURCE_MANUAL );
			$this->activity->log( 'task.watched', 'task', $task_id, array( 'after' => array( 'user_id' => $user_id ) ) );
			self::announce( $task_id, $user_id, true, WatcherRepository::SOURCE_MANUAL );
		}

		return $this->state( $task_id, $user_id );
	}

	/**
	 * Stop watching a task (`DELETE /tasks/{id}/watch`). Stored as `off` so auto-watch doesn't
	 * add the user back.
	 *
	 * @param int $task_id Task.
	 * @param int $user_id User.
	 * @return array{watching: bool, watcher_count: int}
	 */
	public function unwatch( int $task_id, int $user_id ): array {
		$source = $this->watchers->source( self::OBJECT_TASK, $task_id, $user_id );
		if ( WatcherRepository::SOURCE_OFF !== $source ) {
			$this->watchers->set( self::OBJECT_TASK, $task_id, $user_id, WatcherRepository::SOURCE_OFF );
			if ( null !== $source ) {
				$this->activity->log( 'task.unwatched', 'task', $task_id, array( 'before' => array( 'user_id' => $user_id ) ) );
				self::announce( $task_id, $user_id, false, WatcherRepository::SOURCE_OFF );
			}
		}

		return $this->state( $task_id, $user_id );
	}

	/**
	 * Watch state for the current user.
	 *
	 * @param int $task_id Task.
	 * @param int $user_id User.
	 * @return array{watching: bool, watcher_count: int}
	 */
	public function state( int $task_id, int $user_id ): array {
		$source = $this->watchers->source( self::OBJECT_TASK, $task_id, $user_id );

		return array(
			'watching'      => WatcherRepository::SOURCE_MANUAL === $source || WatcherRepository::SOURCE_AUTO === $source,
			'watcher_count' => $this->watchers->count( self::OBJECT_TASK, $task_id ),
		);
	}

	/**
	 * The watchers of a task who can still view it: `[{id, name, avatar, source}]`.
	 *
	 * @param int $task_id Task.
	 * @return list<array{id: int, name: string, avatar: string, source: string}>
	 */
	public function watchers( int $task_id ): array {
		$list = array();
		foreach ( $this->watchers->watchers( self::OBJECT_TASK, $task_id ) as $user_id => $source ) {
			$user = get_userdata( $user_id );
			if ( ! $user instanceof WP_User || ! user_can( $user, 'eorb_view_task', $task_id ) ) {
				continue;
			}
			$list[] = array(
				'id'     => $user->ID,
				'name'   => $user->display_name,
				'avatar' => (string) get_avatar_url( $user->ID ),
				'source' => $source,
			);
		}

		return $list;
	}

	/**
	 * Auto-watch: the user becomes a watcher because of an event, unless the event is switched
	 * off (`eorb_auto_watch_events`), the user can't view the task, or they already have a row
	 * (watching, or stopped watching).
	 *
	 * @param int    $task_id Task.
	 * @param int    $user_id User.
	 * @param string $event   `created`, `assigned` or `mentioned`.
	 * @return bool Whether the user became a watcher.
	 */
	public function auto_watch( int $task_id, int $user_id, string $event ): bool {
		if ( $task_id <= 0 || $user_id <= 0 || ! in_array( $event, self::auto_events(), true ) ) {
			return false;
		}
		if ( false === get_userdata( $user_id ) || ! user_can( $user_id, 'eorb_view_task', $task_id ) ) {
			return false;
		}

		if ( ! $this->watchers->add_auto( self::OBJECT_TASK, $task_id, $user_id ) ) {
			return false;
		}

		self::announce( $task_id, $user_id, true, WatcherRepository::SOURCE_AUTO );

		return true;
	}

	/**
	 * Send `watched_task_changed` to the task's watchers (inline, `eorb_watch_notify`).
	 *
	 * @param Task   $task     The task.
	 * @param string $change   Short change for the in-app line, e.g. "moved to In review".
	 * @param string $sentence Full sentence for the email body, without the final full stop.
	 * @param string $source   Where the change came from (`import` sends nothing).
	 * @return list<int> Notification IDs.
	 */
	public function notify( Task $task, string $change, string $sentence, string $source = '' ): array {
		if ( null === $this->notifier ) {
			return array();
		}

		$recipients = array_keys( $this->watchers->watchers( self::OBJECT_TASK, $task->id ) );
		if ( array() === $recipients ) {
			return array();
		}

		return $this->notifier->notify(
			'watched_task_changed',
			$recipients,
			array(
				'task_id' => $task->id,
				'source'  => $source,
				'vars'    => array(
					'task'            => $task->title,
					'change'          => $change,
					'change_sentence' => $sentence,
				),
			)
		);
	}

	/**
	 * The auto-watch events that are on.
	 *
	 * @return list<string>
	 */
	public static function auto_events(): array {
		/**
		 * Filters which events make a user watch a task automatically.
		 *
		 * @param string[] $events `created`, `assigned`, `mentioned`.
		 */
		$events = apply_filters( 'eorb_auto_watch_events', array( self::EVENT_CREATED, self::EVENT_ASSIGNED, self::EVENT_MENTIONED ) );

		/**
		 * A callback may return anything.
		 *
		 * @var mixed $events
		 */

		return is_array( $events ) ? array_values( array_filter( $events, 'is_string' ) ) : array();
	}

	/**
	 * Fire `eorb_task_watched`.
	 *
	 * @param int    $task_id  Task.
	 * @param int    $user_id  User.
	 * @param bool   $watching Whether the user now watches.
	 * @param string $source   `manual`, `auto` or `off`.
	 */
	private static function announce( int $task_id, int $user_id, bool $watching, string $source ): void {
		/**
		 * Fires when someone starts or stops watching a task or campaign.
		 *
		 * @param string $object_type `task` or `campaign`.
		 * @param int    $object_id   Object ID.
		 * @param int    $user_id     User.
		 * @param bool   $watching    Whether they now watch.
		 * @param string $source      `manual`, `auto` or `off`.
		 */
		do_action( 'eorb_task_watched', self::OBJECT_TASK, $task_id, $user_id, $watching, $source );
	}
}
