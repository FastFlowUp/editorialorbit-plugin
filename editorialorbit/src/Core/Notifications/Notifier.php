<?php
/**
 * Creates notifications and queues their emails (EO-CORE-009, EO-CORE-010).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Notifications;

use EditorialOrbit\Core\Notifications\Jobs\SendEmailJob;
use EditorialOrbit\Core\Rest\UserPreferences;
use EditorialOrbit\Support\Dates;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * The one entry point producers call:
 *
 *     $notifier->notify( 'assigned', array( $assignee_id ), array(
 *         'task_id' => 42,
 *         'vars'    => array( 'task' => 'Launch post', 'step' => 'Review', 'due' => 'Tue 10 Nov' ),
 *     ) );
 *
 * Rules (notifications.md §1, §2): the actor is never notified; recipients are re-checked for
 * access now (`eorb_view_task` for task events, or `capability` from the context); imports send
 * nothing; in-app follows the user's preference (off = created already read, so the bell
 * doesn't count it); email is queued in the `{user}:{task}` group and sent by
 * `eorb_notification_email` when the grouping window closes. A follower who already got another
 * notification for the same task from this process in the last 10 seconds doesn't also get
 * `watched_task_changed`, so producers send the specific events first.
 */
class Notifier {

	/**
	 * A follower notified about the task this recently (same request or job) is treated as
	 * already told about the same underlying event.
	 */
	private const SAME_EVENT_SECONDS = 10;

	/**
	 * Storage.
	 *
	 * @var NotificationRepository
	 */
	private NotificationRepository $repository;

	/**
	 * Preference storage.
	 *
	 * @var UserPreferences
	 */
	private UserPreferences $preferences;

	/**
	 * The email job (for scheduling).
	 *
	 * @var SendEmailJob
	 */
	private SendEmailJob $emails;

	/**
	 * When each user was last notified per task by this process: task ID => user ID => Unix time.
	 *
	 * @var array<int, array<int, int>>
	 */
	private array $notified = array();

	/**
	 * Build the notifier.
	 *
	 * @param NotificationRepository $repository  Storage.
	 * @param UserPreferences        $preferences Preference storage.
	 * @param SendEmailJob           $emails      The email job.
	 */
	public function __construct( NotificationRepository $repository, UserPreferences $preferences, SendEmailJob $emails ) {
		$this->repository  = $repository;
		$this->preferences = $preferences;
		$this->emails      = $emails;
	}

	/**
	 * Notify people about an event.
	 *
	 * @param string               $event_type Event key from EventTypes.
	 * @param array<int, mixed>    $recipients User IDs or WP_User objects.
	 * @param array<string, mixed> $context    {
	 *     Optional.
	 *
	 *     @type int    $actor_id    Who did it; the current user when absent. Never notified.
	 *     @type int    $task_id     Task the event is about; recipients must pass `eorb_view_task`.
	 *     @type string $object_type Other object (`campaign`, `post`, `asset`, …).
	 *     @type int    $object_id   Its ID.
	 *     @type string $capability  Capability recipients must hold now (admin alerts).
	 *     @type string $link        Admin-relative link (`admin.php?page=…`); the task page by default.
	 *     @type array  $vars        Placeholder values for the copy (`task`, `step`, `due`, `comment`, …).
	 *     @type string $source      `import` sends nothing (IMP rule 7).
	 *     @type bool   $in_app_only No email (the `instance_changed` alert in safe mode, instances.md §3).
	 * }
	 * @return list<int> IDs of the notifications created.
	 */
	public function notify( string $event_type, array $recipients, array $context = array() ): array {
		$type = EventTypes::get( $event_type );
		if ( null === $type || 'import' === ( $context['source'] ?? '' ) ) {
			return array();
		}

		$actor_id    = isset( $context['actor_id'] ) ? (int) $context['actor_id'] : get_current_user_id();
		$task_id     = isset( $context['task_id'] ) && (int) $context['task_id'] > 0 ? (int) $context['task_id'] : null;
		$object_type = isset( $context['object_type'] ) && is_string( $context['object_type'] ) ? substr( $context['object_type'], 0, 20 ) : null;
		$object_id   = isset( $context['object_id'] ) ? (int) $context['object_id'] : null;
		$capability  = isset( $context['capability'] ) && is_string( $context['capability'] ) ? $context['capability'] : '';
		$link        = isset( $context['link'] ) && is_string( $context['link'] ) ? $context['link'] : '';
		$vars        = isset( $context['vars'] ) && is_array( $context['vars'] ) ? $context['vars'] : array();
		$in_app_only = ! empty( $context['in_app_only'] ) || ! self::emails_allowed();

		if ( '' === $link && null !== $task_id ) {
			$link = 'admin.php?page=eorb-task&id=' . $task_id;
		}

		$ids = self::user_ids( $recipients );

		/**
		 * Filters who gets a notification, before the actor and access checks.
		 *
		 * @param int[]                $user_ids   Recipients.
		 * @param string               $event_type Event key.
		 * @param array<string, mixed> $context    Context given to Notifier::notify().
		 */
		$ids = self::user_ids( (array) apply_filters( 'eorb_notification_recipients', $ids, $event_type, $context ) );

		$created = array();
		foreach ( $ids as $user_id ) {
			if ( $user_id === $actor_id || ! $this->may_receive( $user_id, $task_id, $capability ) ) {
				continue;
			}
			if ( 'watched_task_changed' === $event_type && null !== $task_id && time() - ( $this->notified[ $task_id ][ $user_id ] ?? 0 ) < self::SAME_EVENT_SECONDS ) {
				continue;
			}

			$id = $this->create( $user_id, $event_type, $type, $actor_id, $task_id, $object_type, $object_id, $link, $vars, $in_app_only );
			if ( null !== $id ) {
				$created[] = $id;
				if ( null !== $task_id ) {
					$this->notified[ $task_id ][ $user_id ] = time();
				}
			}
		}

		return $created;
	}

	/**
	 * Whether this site sends notification emails at all: a copy doesn't until an admin
	 * switches "Send emails from this copy" on (EO-CORE-019; the filter is InstanceService's).
	 */
	public static function emails_allowed(): bool {
		/**
		 * Filters whether EditorialOrbit queues notification emails on this site.
		 *
		 * @param bool $allowed Whether emails are queued.
		 */
		return (bool) apply_filters( 'eorb_notification_emails_allowed', true );
	}

	/**
	 * Users who hold a capability now (recipients for admin alerts).
	 *
	 * @param string $capability Capability, e.g. `eorb_manage_settings`.
	 * @return list<int>
	 */
	public function users_with_capability( string $capability ): array {
		$users = get_users( array( 'fields' => 'ID' ) );

		$ids = array();
		foreach ( $users as $user_id ) {
			if ( user_can( (int) $user_id, $capability ) ) {
				$ids[] = (int) $user_id;
			}
		}

		return $ids;
	}

	/**
	 * Group key for email grouping: `{user_id}:{task_id}`; without a task, `{user_id}:{event_type}`.
	 *
	 * @param int      $user_id    Recipient.
	 * @param int|null $task_id    Task.
	 * @param string   $event_type Event key.
	 */
	public static function group_key( int $user_id, ?int $task_id, string $event_type ): string {
		return $user_id . ':' . ( null !== $task_id ? (string) $task_id : $event_type );
	}

	/**
	 * Write one notification and queue its email.
	 *
	 * @param int                  $user_id     Recipient.
	 * @param string               $event_type  Event key.
	 * @param array<string, mixed> $type        Event type.
	 * @param int                  $actor_id    Actor.
	 * @param int|null             $task_id     Task.
	 * @param string|null          $object_type Object type.
	 * @param int|null             $object_id   Object ID.
	 * @param string               $link        Admin-relative link.
	 * @param array<string, mixed> $vars        Placeholder values.
	 * @param bool                 $in_app_only No email for this one.
	 */
	private function create( int $user_id, string $event_type, array $type, int $actor_id, ?int $task_id, ?string $object_type, ?int $object_id, string $link, array $vars, bool $in_app_only = false ): ?int {
		$channels = $this->channels( $user_id, $event_type, $type );
		if ( $in_app_only ) {
			$channels['email'] = false;
		}
		if ( ! $channels['in_app'] && ! $channels['email'] ) {
			return null;
		}

		$now          = Dates::now_utc();
		$notification = array(
			'user_id'      => $user_id,
			'event_type'   => $event_type,
			'task_id'      => $task_id,
			'object_type'  => $object_type,
			'object_id'    => $object_id,
			'actor_id'     => $actor_id,
			'data'         => self::clean_vars( $vars ),
			'link'         => $link,
			'group_key'    => $channels['email'] ? self::group_key( $user_id, $task_id, $event_type ) : null,
			'read_at'      => $channels['in_app'] ? null : $now,
			'email_status' => $channels['email'] ? NotificationRepository::EMAIL_QUEUED : NotificationRepository::EMAIL_NONE,
			'created_at'   => $now,
		);

		$id = $this->repository->insert( $notification );

		if ( $channels['email'] && null !== $notification['group_key'] ) {
			$this->emails->schedule( $notification['group_key'] );
		}

		/**
		 * Fires after a notification is stored.
		 *
		 * @param int                  $id           Notification ID.
		 * @param array<string, mixed> $notification The stored columns.
		 */
		do_action( 'eorb_notification_created', $id, array( 'id' => $id ) + $notification );

		return $id;
	}

	/**
	 * Which channels a user gets for an event: admin alerts always both; user events follow the
	 * effective preferences (site defaults, then the user's own).
	 *
	 * @param int                  $user_id    User.
	 * @param string               $event_type Event key.
	 * @param array<string, mixed> $type       Event type.
	 * @return array{in_app: bool, email: bool}
	 */
	private function channels( int $user_id, string $event_type, array $type ): array {
		if ( EventTypes::GROUP_ADMIN === $type['group'] ) {
			return array(
				'in_app' => true,
				'email'  => true,
			);
		}

		$prefs = $this->preferences->notifications( $user_id )[ (string) $type['preference_key'] ] ?? array(
			'in_app' => (bool) $type['default_in_app'],
			'email'  => (bool) $type['default_email'],
		);

		return array(
			'in_app' => (bool) $prefs['in_app'],
			'email'  => (bool) $prefs['email'] || (bool) $type['email_locked'],
		);
	}

	/**
	 * Whether the user exists and may see the event now (CORE rule 6).
	 *
	 * @param int      $user_id    User.
	 * @param int|null $task_id    Task.
	 * @param string   $capability Required capability ('' for none).
	 */
	private function may_receive( int $user_id, ?int $task_id, string $capability ): bool {
		if ( false === get_userdata( $user_id ) ) {
			return false;
		}
		if ( null !== $task_id && ! user_can( $user_id, 'eorb_view_task', $task_id ) ) {
			return false;
		}

		return '' === $capability || user_can( $user_id, $capability );
	}

	/**
	 * Placeholder values as short scalars: keys `[a-z_]`, strings cut at 1,000 characters.
	 *
	 * @param array<mixed> $vars Values.
	 * @return array<string, string|int|float|bool>
	 */
	private static function clean_vars( array $vars ): array {
		$clean = array();
		foreach ( $vars as $key => $value ) {
			if ( ! is_string( $key ) || 1 !== preg_match( '/^[a-z_]{1,40}$/', $key ) || ! is_scalar( $value ) ) {
				continue;
			}
			$clean[ $key ] = is_string( $value ) ? mb_substr( $value, 0, 1000 ) : $value;
		}

		return $clean;
	}

	/**
	 * Positive, unique user IDs from IDs or WP_User objects.
	 *
	 * @param array<int|string, mixed> $recipients Input.
	 * @return list<int>
	 */
	private static function user_ids( array $recipients ): array {
		$ids = array();
		foreach ( $recipients as $recipient ) {
			$id = $recipient instanceof WP_User ? (int) $recipient->ID : ( is_numeric( $recipient ) ? (int) $recipient : 0 );
			if ( $id > 0 ) {
				$ids[ $id ] = true;
			}
		}

		return array_keys( $ids );
	}
}
