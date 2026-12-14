<?php
/**
 * `eorb_notification_email`: sends one email per `{user}:{task}` group (jobs.md §2, EO-CORE-010).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Notifications\Jobs;

use ActionScheduler;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Notifications\EmailFrom;
use EditorialOrbit\Core\Notifications\EmailRenderer;
use EditorialOrbit\Core\Notifications\EventTypes;
use EditorialOrbit\Core\Notifications\NotificationRepository;
use EditorialOrbit\Support\Dates;
use PHPMailer\PHPMailer\PHPMailer;

defined( 'ABSPATH' ) || exit;

/**
 * Scheduled once per group when its first email is queued, `email_grouping_minutes` later
 * (default 5); later events in the window join it. The run claims the group's queued rows
 * (`queued` → `sent`, so a second run can't send them again), sends one email through
 * `wp_mail`, and on failure puts them back and retries at 5 min, 30 min and 2 h before marking
 * them `failed`. Without Action Scheduler it falls back to WP-Cron (TC-CORE-SEC-05).
 *
 * @phpstan-import-type Row from NotificationRepository
 */
class SendEmailJob {

	public const HOOK   = 'eorb_notification_email';
	public const MODULE = 'core';

	/**
	 * Seconds before each retry.
	 *
	 * @var list<int>
	 */
	public const RETRY_DELAYS = array( 300, 1800, 7200 );

	/**
	 * Storage.
	 *
	 * @var NotificationRepository
	 */
	private NotificationRepository $repository;

	/**
	 * Builds the email.
	 *
	 * @var EmailRenderer
	 */
	private EmailRenderer $renderer;

	/**
	 * Action Scheduler wiring.
	 *
	 * @var JobScheduler
	 */
	private JobScheduler $jobs;

	/**
	 * Build the job.
	 *
	 * @param NotificationRepository $repository Storage.
	 * @param EmailRenderer          $renderer   Builds the email.
	 * @param JobScheduler           $jobs       Action Scheduler wiring.
	 */
	public function __construct( NotificationRepository $repository, EmailRenderer $renderer, JobScheduler $jobs ) {
		$this->repository = $repository;
		$this->renderer   = $renderer;
		$this->jobs       = $jobs;
	}

	/**
	 * Queue the group's email unless one is already pending for it. The window starts at the
	 * first event, so a pending job is never moved.
	 *
	 * @param string   $group_key `{user}:{task}`.
	 * @param int      $attempt   Retry number (0 for the first send).
	 * @param int|null $delay     Seconds from now; the grouping window when null.
	 */
	public function schedule( string $group_key, int $attempt = 0, ?int $delay = null ): void {
		$payload = array( 'group_key' => $group_key );
		if ( $attempt > 0 ) {
			$payload['attempt'] = $attempt;
		}
		$when = time() + ( $delay ?? self::grouping_seconds() );

		if ( $this->jobs->is_ready() ) {
			if ( ! $this->pending( $payload ) ) {
				as_schedule_single_action( $when, self::HOOK, array( $payload ), JobScheduler::group( self::MODULE ) );
			}
			return;
		}

		if ( class_exists( ActionScheduler::class ) && ! did_action( 'action_scheduler_init' ) ) {
			add_action(
				'action_scheduler_init',
				function () use ( $group_key, $attempt, $when ): void {
					$this->schedule( $group_key, $attempt, max( 0, $when - time() ) );
				}
			);
			return;
		}

		// WP-Cron fallback when Action Scheduler isn't available.
		if ( false === wp_next_scheduled( self::HOOK, array( $payload ) ) ) {
			wp_schedule_single_event( $when, self::HOOK, array( $payload ) );
		}
	}

	/**
	 * Send the group's email.
	 *
	 * @param array<string, mixed> $payload `{group_key, attempt?}`.
	 * @return string What happened: `sent`, `empty`, `skipped`, `retry` or `failed`.
	 */
	public function run( array $payload ): string {
		$group_key = isset( $payload['group_key'] ) && is_string( $payload['group_key'] ) ? $payload['group_key'] : '';
		$attempt   = isset( $payload['attempt'] ) ? max( 0, (int) $payload['attempt'] ) : 0;
		if ( '' === $group_key ) {
			return 'empty';
		}

		$rows = $this->sendable( $this->repository->queued_in_group( $group_key ) );
		if ( array() === $rows ) {
			return 'empty';
		}

		$user = get_userdata( $rows[0]['user_id'] );
		if ( false === $user || '' === (string) $user->user_email ) {
			$this->repository->set_email_status( self::ids( $rows ), NotificationRepository::EMAIL_QUEUED, NotificationRepository::EMAIL_SKIPPED );
			return 'skipped';
		}

		$ids     = self::ids( $rows );
		$claimed = $this->repository->set_email_status( $ids, NotificationRepository::EMAIL_QUEUED, NotificationRepository::EMAIL_SENT, Dates::now_utc() );
		if ( 0 === $claimed ) {
			return 'empty';
		}

		$switched = switch_to_user_locale( (int) $user->ID );
		try {
			$email = $this->renderer->render( $user, $rows );
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}

		if ( $this->send( $email, $rows ) ) {
			return 'sent';
		}

		if ( $attempt < count( self::RETRY_DELAYS ) ) {
			$this->repository->set_email_status( $ids, NotificationRepository::EMAIL_SENT, NotificationRepository::EMAIL_QUEUED );
			$this->schedule( $group_key, $attempt + 1, self::RETRY_DELAYS[ $attempt ] );
			return 'retry';
		}

		$this->repository->set_email_status( $ids, NotificationRepository::EMAIL_SENT, NotificationRepository::EMAIL_FAILED );

		return 'failed';
	}

	/**
	 * The grouping window in seconds (`eorb_settings_general.email_grouping_minutes`, 1–60, default 5).
	 */
	public static function grouping_seconds(): int {
		$minutes = (int) self::general( 'email_grouping_minutes', 5 );

		return ( $minutes >= 1 && $minutes <= 60 ? $minutes : 5 ) * MINUTE_IN_SECONDS;
	}

	/**
	 * Drop rows that shouldn't be emailed any more: comments already read in-app, and
	 * recipients who lost access to the task. Returns the rest.
	 *
	 * @param array $rows Queued rows.
	 * @phpstan-param list<Row> $rows
	 * @return list<Row>
	 */
	private function sendable( array $rows ): array {
		$keep = array();
		$drop = array();
		foreach ( $rows as $row ) {
			$type  = EventTypes::get( $row['event_type'] );
			$quiet = null !== $row['read_at'] && in_array( $row['event_type'], EventTypes::QUIET_WHEN_READ, true );
			$gone  = null !== $row['task_id'] && ! user_can( $row['user_id'], 'eorb_view_task', $row['task_id'] );
			if ( null === $type || $quiet || $gone ) {
				$drop[] = $row['id'];
				continue;
			}
			$keep[] = $row;
		}

		$this->repository->set_email_status( $drop, NotificationRepository::EMAIL_QUEUED, NotificationRepository::EMAIL_SKIPPED );

		return $keep;
	}

	/**
	 * Hand the email to `wp_mail` with the sender name, reply-to and a text alternative.
	 *
	 * @param array{to: string, subject: string, html: string, text: string, link: string} $email Rendered email.
	 * @param array                                                                        $rows  The notifications in it.
	 * @phpstan-param list<Row> $rows
	 */
	private function send( array $email, array $rows ): bool {
		$headers  = array( 'Content-Type: text/html; charset=UTF-8' );
		$reply_to = (string) self::general( 'email_reply_to', '' );
		if ( '' !== $reply_to && is_email( $reply_to ) ) {
			$headers[] = 'Reply-To: ' . $reply_to;
		}

		$mail = array(
			'to'      => $email['to'],
			'subject' => $email['subject'],
			'message' => $email['html'],
			'headers' => $headers,
		);

		/**
		 * Filters a notification email before it is sent (Branding overrides the sender here).
		 *
		 * @param array{to: string, subject: string, message: string, headers: list<string>} $mail          The email.
		 * @param list<array<string, mixed>>                                                   $notifications The notifications in it.
		 */
		$filtered = self::as_array( apply_filters( 'eorb_notification_email_message', $mail, $rows ) );
		$mail     = array(
			'to'      => is_string( $filtered['to'] ?? null ) ? $filtered['to'] : $mail['to'],
			'subject' => is_string( $filtered['subject'] ?? null ) ? $filtered['subject'] : $mail['subject'],
			'message' => is_string( $filtered['message'] ?? null ) ? $filtered['message'] : $mail['message'],
			'headers' => is_array( $filtered['headers'] ?? null ) ? array_values( array_map( 'strval', $filtered['headers'] ) ) : $mail['headers'],
		);

		/**
		 * Short-circuits sending a notification email: return true or false (sent or not) to
		 * skip `wp_mail()`, null to send it as usual. EditorialOrbit Cloud hands the email to
		 * its delivery service here when connected (EO-CLD-011).
		 *
		 * @param bool|null                                                                    $sent          Null.
		 * @param array{to: string, subject: string, message: string, headers: list<string>} $mail          The email.
		 * @param list<array<string, mixed>>                                                   $notifications The notifications in it.
		 * @param array{text: string, link: string}                                            $extra         Text version and the link.
		 */
		$extra = array(
			'text' => $email['text'],
			'link' => $email['link'],
		);
		$pre   = apply_filters( 'eorb_pre_notification_email', null, $mail, $rows, $extra );
		if ( is_bool( $pre ) ) {
			return $pre;
		}

		$text     = $email['text'];
		$alt_body = static function ( $phpmailer ) use ( $text ): void {
			if ( $phpmailer instanceof PHPMailer ) {
				$phpmailer->AltBody = $text; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
			}
		};

		// The sender (General name, or Branding's name and address through `eorb_email_from`)
		// applies only around this call (EO-ADM-008).
		add_action( 'phpmailer_init', $alt_body );
		try {
			$sent = EmailFrom::around(
				static fn() => wp_mail(
					$mail['to'],
					$mail['subject'],
					$mail['message'],
					$mail['headers']
				)
			);
		} finally {
			remove_action( 'phpmailer_init', $alt_body );
		}

		return (bool) $sent;
	}

	/**
	 * Whether an identical job is pending.
	 *
	 * @param array<string, mixed> $payload Payload.
	 */
	private function pending( array $payload ): bool {
		$ids = as_get_scheduled_actions(
			array(
				'hook'     => self::HOOK,
				'args'     => array( $payload ),
				'group'    => JobScheduler::group( self::MODULE ),
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
			),
			'ids'
		);

		return array() !== $ids;
	}

	/**
	 * A key from `eorb_settings_general`.
	 *
	 * @param string $key      Key.
	 * @param mixed  $fallback Value when absent.
	 * @return mixed
	 */
	private static function general( string $key, $fallback ) {
		$general = get_option( 'eorb_settings_general', array() );

		return is_array( $general ) && array_key_exists( $key, $general ) ? $general[ $key ] : $fallback;
	}

	/**
	 * A filtered value as an array (callbacks may return anything).
	 *
	 * @param mixed $value Value.
	 * @return array<mixed>
	 */
	private static function as_array( $value ): array {
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Row IDs.
	 *
	 * @param array $rows Rows.
	 * @phpstan-param list<Row> $rows
	 * @return list<int>
	 */
	private static function ids( array $rows ): array {
		return array_map( static fn( array $row ): int => $row['id'], $rows );
	}
}
