<?php
/**
 * Task events that add watchers and tell watchers (EO-PLAN-036).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Watchers;

use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Auto-watch: the creator (`eorb_task_created`), the assignee (task assignee on create or
 * change, a started step's assignee, a reassigned step's new assignee) and @mentioned users
 * (`eorb_comment_created`).
 *
 * Follower notification `watched_task_changed` on a new comment, a status change (Scheduled
 * and Published read as "scheduled" and "published") and a step change. The listeners run at
 * priority 20, after the producers' own more specific notifications, so Notifier can skip a
 * follower who was just told about the same task.
 *
 * The comment and step hooks belong to the Workflows module (not built yet): their objects are
 * read by property (`task_id`, `object_type`/`object_id`, `assignee_id`, `name`) so this class
 * doesn't depend on those classes.
 */
class AutoWatch {

	/**
	 * Priority of the notifying listeners.
	 */
	public const NOTIFY_PRIORITY = 20;

	/**
	 * Watch rules.
	 *
	 * @var WatchService
	 */
	private WatchService $service;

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
	 * Build the listeners.
	 *
	 * @param WatchService   $service  Watch rules.
	 * @param TaskRepository $tasks    Tasks.
	 * @param StatusRegistry $statuses Status labels.
	 */
	public function __construct( WatchService $service, TaskRepository $tasks, StatusRegistry $statuses ) {
		$this->service  = $service;
		$this->tasks    = $tasks;
		$this->statuses = $statuses;
	}

	/**
	 * `eorb_task_created`: the creator and the assignee watch.
	 *
	 * @param mixed $task Task.
	 */
	public function task_created( $task ): void {
		if ( ! $task instanceof Task ) {
			return;
		}

		$this->service->auto_watch( $task->id, $task->created_by, WatchService::EVENT_CREATED );
		if ( null !== $task->assignee_id ) {
			$this->service->auto_watch( $task->id, $task->assignee_id, WatchService::EVENT_ASSIGNED );
		}
	}

	/**
	 * `eorb_task_updated`: a new assignee watches.
	 *
	 * @param mixed $task    Task, after the change.
	 * @param mixed $changes Field => [old, new].
	 */
	public function task_updated( $task, $changes ): void {
		if ( ! $task instanceof Task || ! is_array( $changes ) || ! array_key_exists( 'assignee_id', $changes ) || null === $task->assignee_id ) {
			return;
		}

		$this->service->auto_watch( $task->id, $task->assignee_id, WatchService::EVENT_ASSIGNED );
	}

	/**
	 * `eorb_task_status_changed`: tell watchers (scheduled, published or another status).
	 *
	 * @param mixed $task       Task.
	 * @param mixed $old_status Old status.
	 * @param mixed $new_status New status.
	 * @param mixed $source     Where it came from.
	 */
	public function status_changed( $task, $old_status, $new_status, $source = '' ): void {
		if ( ! $task instanceof Task || ! is_string( $new_status ) || $old_status === $new_status ) {
			return;
		}

		$actor = self::actor_name();
		if ( StatusRegistry::SCHEDULED === $new_status ) {
			$change = __( 'scheduled', 'editorialorbit' );
			/* translators: 1: person, 2: task title. */
			$sentence = sprintf( __( '%1$s scheduled "%2$s"', 'editorialorbit' ), $actor, $task->title );
		} elseif ( StatusRegistry::PUBLISHED === $new_status ) {
			$change = __( 'published', 'editorialorbit' );
			/* translators: %s: task title. */
			$sentence = sprintf( __( '"%s" was published', 'editorialorbit' ), $task->title );
		} else {
			$label = $this->statuses->label( $new_status, $task->is_sent_back );
			/* translators: %s: status name. */
			$change = sprintf( __( 'moved to %s', 'editorialorbit' ), $label );
			/* translators: 1: person, 2: task title, 3: status name. */
			$sentence = sprintf( __( '%1$s moved "%2$s" to %3$s', 'editorialorbit' ), $actor, $task->title, $label );
		}

		$this->service->notify( $task, $change, $sentence, is_string( $source ) ? $source : '' );
	}

	/**
	 * `eorb_comment_created` (priority 10): @mentioned users who can view the task watch.
	 *
	 * @param mixed $comment   Comment.
	 * @param mixed $mentioned Mentioned user IDs.
	 */
	public function comment_mentions( $comment, $mentioned = array() ): void {
		$task_id = self::comment_task_id( $comment );
		if ( $task_id <= 0 || ! is_array( $mentioned ) ) {
			return;
		}

		foreach ( $mentioned as $user_id ) {
			if ( is_numeric( $user_id ) ) {
				$this->service->auto_watch( $task_id, (int) $user_id, WatchService::EVENT_MENTIONED );
			}
		}
	}

	/**
	 * `eorb_comment_created` (priority 20): tell watchers about the new comment.
	 *
	 * @param mixed $comment Comment.
	 */
	public function comment_created( $comment ): void {
		$task = $this->tasks->get( self::comment_task_id( $comment ) );
		if ( null === $task ) {
			return;
		}

		$this->service->notify(
			$task,
			__( 'new comment', 'editorialorbit' ),
			/* translators: 1: person, 2: task title. */
			sprintf( __( '%1$s commented on "%2$s"', 'editorialorbit' ), self::actor_name(), $task->title ),
			self::prop_string( $comment, 'origin' )
		);
	}

	/**
	 * `eorb_step_started` (priority 10): the step's assignee watches.
	 *
	 * @param mixed $step_run Step run.
	 * @param mixed $run      Run.
	 */
	public function step_assignee( $step_run, $run = null ): void {
		$task_id = self::step_task_id( $step_run, $run );
		$user_id = self::prop_int( $step_run, 'assignee_id' );
		if ( $task_id > 0 && $user_id > 0 ) {
			$this->service->auto_watch( $task_id, $user_id, WatchService::EVENT_ASSIGNED );
		}
	}

	/**
	 * `eorb_step_started` (priority 20): tell watchers the task moved to another step.
	 *
	 * @param mixed $step_run Step run.
	 * @param mixed $run      Run.
	 */
	public function step_started( $step_run, $run = null ): void {
		$task = $this->tasks->get( self::step_task_id( $step_run, $run ) );
		if ( null === $task ) {
			return;
		}

		$step = self::prop_string( $step_run, 'name' );
		if ( '' === $step ) {
			$change = __( 'moved to the next step', 'editorialorbit' );
			/* translators: %s: task title. */
			$sentence = sprintf( __( '"%s" moved to the next step', 'editorialorbit' ), $task->title );
		} else {
			/* translators: %s: step name. */
			$change = sprintf( __( 'now at %s', 'editorialorbit' ), $step );
			/* translators: 1: task title, 2: step name. */
			$sentence = sprintf( __( '"%1$s" is now at %2$s', 'editorialorbit' ), $task->title, $step );
		}

		$this->service->notify( $task, $change, $sentence );
	}

	/**
	 * `eorb_step_reassigned`: the new assignee watches.
	 *
	 * @param mixed $step_run Step run.
	 * @param mixed $from     Previous assignee.
	 * @param mixed $to       New assignee.
	 */
	public function step_reassigned( $step_run, $from = 0, $to = 0 ): void {
		$task_id = self::prop_int( $step_run, 'task_id' );
		if ( $task_id > 0 && is_numeric( $to ) && (int) $to > 0 ) {
			$this->service->auto_watch( $task_id, (int) $to, WatchService::EVENT_ASSIGNED );
		}
	}

	/**
	 * The task a comment belongs to: `task_id`, or `object_id` when `object_type` is `task`.
	 *
	 * @param mixed $comment Comment.
	 */
	private static function comment_task_id( $comment ): int {
		$task_id = self::prop_int( $comment, 'task_id' );
		if ( $task_id > 0 ) {
			return $task_id;
		}

		$type = self::prop_string( $comment, 'object_type' );

		return '' === $type || 'task' === $type ? self::prop_int( $comment, 'object_id' ) : 0;
	}

	/**
	 * The task of a step run (or of its run).
	 *
	 * @param mixed $step_run Step run.
	 * @param mixed $run      Run.
	 */
	private static function step_task_id( $step_run, $run ): int {
		$task_id = self::prop_int( $step_run, 'task_id' );

		return $task_id > 0 ? $task_id : self::prop_int( $run, 'task_id' );
	}

	/**
	 * An integer property of an object or array key, or 0.
	 *
	 * @param mixed  $value Object or array.
	 * @param string $name  Property.
	 */
	private static function prop_int( $value, string $name ): int {
		$prop = self::prop( $value, $name );

		return is_numeric( $prop ) ? (int) $prop : 0;
	}

	/**
	 * A string property of an object or array key, or ''.
	 *
	 * @param mixed  $value Object or array.
	 * @param string $name  Property.
	 */
	private static function prop_string( $value, string $name ): string {
		$prop = self::prop( $value, $name );

		return is_string( $prop ) ? $prop : '';
	}

	/**
	 * A property of an object (public property) or an array key.
	 *
	 * @param mixed  $value Object or array.
	 * @param string $name  Property.
	 * @return mixed
	 */
	private static function prop( $value, string $name ) {
		if ( is_array( $value ) ) {
			return $value[ $name ] ?? null;
		}
		if ( is_object( $value ) && isset( $value->{$name} ) ) {
			return $value->{$name};
		}

		return null;
	}

	/**
	 * The current user's display name, or "Someone".
	 */
	private static function actor_name(): string {
		$user = wp_get_current_user();

		return $user instanceof WP_User && $user->exists() ? $user->display_name : __( 'Someone', 'editorialorbit' );
	}
}
