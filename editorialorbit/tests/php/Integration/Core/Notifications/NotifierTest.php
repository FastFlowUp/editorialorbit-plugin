<?php
/**
 * Notifier and the email job against WordPress (M1-T14 back end, M1-T15).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Notifications;

use ActionScheduler_Store;
use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Notifications\Jobs\DailyDigestJob;
use EditorialOrbit\Core\Notifications\Jobs\SendEmailJob;
use EditorialOrbit\Core\Notifications\NotificationRepository;
use EditorialOrbit\Core\Notifications\NotificationsServiceProvider;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\Rest\UserPreferences;
use EditorialOrbit\Plugin;
use WP_UnitTestCase;

/**
 * EO-CORE-009, EO-CORE-010.
 */
final class NotifierTest extends WP_UnitTestCase {

	/**
	 * Users who can't view any task (access check at send time).
	 *
	 * @var array<int, true>
	 */
	public static array $no_access = array();

	/**
	 * `wp_mail` calls seen by `pre_wp_mail`.
	 *
	 * @var int
	 */
	private int $mail_calls = 0;

	/**
	 * Writer.
	 *
	 * @var int
	 */
	private int $writer;

	/**
	 * Editor (the usual actor).
	 *
	 * @var int
	 */
	private int $editor;

	public function set_up(): void {
		parent::set_up();
		Plugin::instance()->add_provider( new NotificationsServiceProvider() );
		( new RoleInstaller( new Capabilities() ) )->install();

		self::$no_access  = array();
		$this->mail_calls = 0;
		add_filter( 'map_meta_cap', array( self::class, 'view_task' ), 99, 4 );
		reset_phpmailer_instance();
		add_filter( 'wp_mail_from', array( self::class, 'from_address' ) );

		$this->writer = self::factory()->user->create(
			array(
				'role'         => 'author',
				'display_name' => 'Writer One',
				'user_email'   => 'writer1@example.org',
			)
		);
		$this->editor = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'display_name' => 'Priya Editor',
			)
		);
		wp_set_current_user( $this->editor );
	}

	public function tear_down(): void {
		remove_filter( 'map_meta_cap', array( self::class, 'view_task' ), 99 );
		remove_filter( 'wp_mail_from', array( self::class, 'from_address' ) );
		wp_set_current_user( 0 );
		delete_option( 'eorb_settings_general' );
		delete_option( DailyDigestJob::OPTION );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( SendEmailJob::HOOK );
		}
		parent::tear_down();
	}

	/**
	 * The test site is `localhost`, which PHPMailer refuses as a sender domain.
	 */
	public static function from_address(): string {
		return 'wordpress@example.org';
	}

	/**
	 * Test stand-in for the task rules: everyone may view a task except `$no_access` users.
	 *
	 * @param array<int, string> $caps    Primitive caps.
	 * @param string             $cap     Capability.
	 * @param int                $user_id User.
	 * @return array<int, string>
	 */
	public static function view_task( $caps, $cap, $user_id ) {
		if ( 'eorb_view_task' !== $cap ) {
			return $caps;
		}

		return isset( self::$no_access[ (int) $user_id ] ) ? array( 'do_not_allow' ) : array( 'exist' );
	}

	/**
	 * Every event of TC-CORE-009b creates one unread notification of its type.
	 *
	 * @covers TC-CORE-009b
	 */
	public function test_each_event_creates_one_unread_notification(): void {
		$notifier = $this->notifier();

		foreach ( array( 'mentioned', 'approved', 'changes_requested', 'skipped' ) as $event ) {
			$this->assertCount( 1, $notifier->notify( $event, array( $this->writer ), $this->context() ), $event );
		}

		$rows = $this->repository()->for_user( $this->writer, true, 1, 20 );
		$this->assertSame(
			array( 'skipped', 'changes_requested', 'approved', 'mentioned' ),
			array_column( $rows, 'event_type' )
		);
		$this->assertSame( 4, $this->repository()->unread_count( $this->writer ) );
		$this->assertSame( 'admin.php?page=eorb-task&id=41', $rows[0]['link'] );
	}

	/**
	 * The actor is never notified about their own action.
	 *
	 * @covers TC-CORE-009e
	 */
	public function test_actor_is_not_notified(): void {
		$this->assertSame( array(), $this->notifier()->notify( 'assigned', array( $this->editor ), $this->context() ) );
		$this->assertSame( 0, $this->repository()->unread_count( $this->editor ) );
	}

	/**
	 * Access is checked at send time.
	 *
	 * @covers TC-CORE-009f
	 */
	public function test_recipient_without_access_gets_nothing(): void {
		$writer2                     = self::factory()->user->create( array( 'role' => 'author' ) );
		self::$no_access[ $writer2 ] = true;

		$this->assertSame( array(), $this->notifier()->notify( 'mentioned', array( $writer2 ), $this->context() ) );
		$this->assertSame( 0, $this->repository()->count_for_user( $writer2, false ) );
	}

	/**
	 * A follower gets `watched_task_changed`; the actor doesn't; someone who already got a more
	 * specific event for the task in this request gets only that.
	 *
	 * @covers TC-CORE-009j
	 */
	public function test_followers_get_watched_task_changed(): void {
		$follower = self::factory()->user->create( array( 'role' => 'author' ) );
		$notifier = $this->notifier();

		$notifier->notify( 'assigned', array( $this->writer ), $this->context() );
		$created = $notifier->notify(
			'watched_task_changed',
			array( $follower, $this->writer, $this->editor ),
			$this->context( array( 'change' => 'due date changed' ) )
		);

		$this->assertCount( 1, $created );
		$this->assertSame( 'watched_task_changed', $this->repository()->for_user( $follower, false, 1, 5 )[0]['event_type'] );
		$this->assertSame( array( 'assigned' ), array_column( $this->repository()->for_user( $this->writer, false, 1, 5 ), 'event_type' ) );
		$this->assertSame( 0, $this->repository()->count_for_user( $this->editor, false ) );
	}

	/**
	 * Admin alerts go to the holders of the capability, never the actor, in-app and email.
	 *
	 * @covers TC-CORE-009m
	 */
	public function test_publishing_paused_reaches_other_admins_only(): void {
		$admin_a = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$admin_b = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_a );

		$notifier   = $this->notifier();
		$recipients = $notifier->users_with_capability( 'eorb_manage_settings' );
		$this->assertContains( $admin_a, $recipients );
		$this->assertContains( $admin_b, $recipients );

		$notifier->notify(
			'publishing_paused',
			$recipients,
			array(
				'capability' => 'eorb_manage_settings',
				'link'       => 'admin.php?page=eorb-settings&tab=general',
				'vars'       => array( 'change' => 'paused all publishing' ),
			)
		);

		$rows = $this->repository()->for_user( $admin_b, false, 1, 5 );
		$this->assertCount( 1, $rows );
		$this->assertSame( NotificationRepository::EMAIL_QUEUED, $rows[0]['email_status'] );
		$this->assertSame( 0, $this->repository()->count_for_user( $admin_a, false ) );
		$this->assertArrayNotHasKey( 'publishing_paused', ( new UserPreferences() )->notifications( $admin_b ) );
	}

	/**
	 * One email through `wp_mail`, with a link to the task, when the job runs; the subject
	 * carries the task reference instead of the site name (R172).
	 *
	 * @covers TC-CORE-010
	 * @covers TC-CORE-010h
	 */
	public function test_assigned_sends_one_email_with_the_task_link(): void {
		update_option( 'blogname', 'Lumen' );
		$this->notifier()->notify( 'assigned', array( $this->writer ), $this->context( array( 'step' => 'Draft' ) ) );

		$this->assertSame( 'sent', $this->job()->run( array( 'group_key' => $this->writer . ':41' ) ) );

		$mailer = tests_retrieve_phpmailer_instance();
		$sent   = $mailer->get_sent();
		$this->assertNotFalse( $sent );
		$this->assertSame( '[TSK-41] New task for you: Launch post', $sent->subject );
		$this->assertSame( 'writer1@example.org', $sent->to[0][0] );
		$this->assertStringContainsString( 'page=eorb-task', $sent->body );
		$this->assertStringContainsString( 'id=41', $sent->body );
		$this->assertStringContainsString( 'Priya Editor gave you the Draft step', $sent->body );
		$this->assertStringContainsString( 'profile.php#eo-notifications', $sent->body );
		$this->assertFalse( $mailer->get_sent( 1 ) );

		$row = $this->repository()->for_user( $this->writer, false, 1, 1 )[0];
		$this->assertSame( NotificationRepository::EMAIL_SENT, $row['email_status'] );
		$this->assertNotNull( $row['emailed_at'] );
	}

	/**
	 * Email off in the profile: no email, the in-app notification still comes.
	 *
	 * @covers TC-CORE-010b
	 */
	public function test_email_off_still_creates_in_app(): void {
		( new UserPreferences() )->update( $this->writer, array( 'assigned' => array( 'email' => false ) ), null );

		$this->notifier()->notify( 'assigned', array( $this->writer ), $this->context() );

		$row = $this->repository()->for_user( $this->writer, true, 1, 1 )[0];
		$this->assertSame( NotificationRepository::EMAIL_NONE, $row['email_status'] );
		$this->assertSame( 'empty', $this->job()->run( array( 'group_key' => $this->writer . ':41' ) ) );
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_sent() );
	}

	/**
	 * Ten events for one task and one recipient: one job, one email listing them in order.
	 *
	 * @covers TC-CORE-010c
	 */
	public function test_ten_events_make_one_grouped_email(): void {
		$events = array( 'assigned', 'mentioned', 'approved', 'changes_requested', 'sent_back', 'approval_reset', 'due_soon', 'overdue', 'escalated', 'publish_blocked' );
		foreach ( $events as $event ) {
			$this->notifier()->notify( $event, array( $this->writer ), $this->context() );
		}

		$this->assertCount( 1, $this->pending_jobs() );

		$this->assertSame( 'sent', $this->job()->run( array( 'group_key' => $this->writer . ':41' ) ) );
		$mailer = tests_retrieve_phpmailer_instance();
		$sent   = $mailer->get_sent();
		$this->assertNotFalse( $sent );
		$this->assertSame( '[TSK-41] 10 updates on Launch post', $sent->subject );
		$this->assertFalse( $mailer->get_sent( 1 ) );

		$first = strpos( $sent->body, 'gave you' );
		$last  = strpos( $sent->body, 'didn&#039;t publish' );
		$this->assertNotFalse( $first );
		$this->assertNotFalse( $last );
		$this->assertLessThan( $last, $first );
	}

	/**
	 * The triggering request doesn't send: the job is queued at +5 minutes.
	 *
	 * @covers TC-CORE-010d
	 */
	public function test_request_only_queues_the_email(): void {
		add_filter( 'pre_wp_mail', array( $this, 'count_mail' ) );
		$before = time();

		$this->notifier()->notify( 'assigned', array( $this->writer ), $this->context() );

		remove_filter( 'pre_wp_mail', array( $this, 'count_mail' ) );
		$this->assertSame( 0, $this->mail_calls );

		$jobs = $this->pending_jobs();
		$this->assertCount( 1, $jobs );
		$when = reset( $jobs )->get_schedule()->get_date();
		$this->assertNotNull( $when );
		$this->assertGreaterThanOrEqual( $before + 300, $when->getTimestamp() );
		$this->assertLessThanOrEqual( time() + 300, $when->getTimestamp() );
	}

	/**
	 * `wp_mail` false: retried at 5 min, 30 min, 2 h, then failed; never sent twice.
	 *
	 * @covers TC-CORE-010e
	 */
	public function test_failed_mail_is_retried_then_marked_failed(): void {
		$this->notifier()->notify( 'assigned', array( $this->writer ), $this->context() );
		add_filter( 'pre_wp_mail', '__return_false' );

		$group = $this->writer . ':41';
		$this->assertSame( 'retry', $this->job()->run( array( 'group_key' => $group ) ) );
		$this->assertSame( NotificationRepository::EMAIL_QUEUED, $this->latest()['email_status'] );
		$this->assertCount(
			1,
			$this->pending_jobs(
				array(
					'group_key' => $group,
					'attempt'   => 1,
				)
			)
		);

		$this->assertSame(
			'retry',
			$this->job()->run(
				array(
					'group_key' => $group,
					'attempt'   => 1,
				)
			)
		);
		$this->assertSame(
			'retry',
			$this->job()->run(
				array(
					'group_key' => $group,
					'attempt'   => 2,
				)
			)
		);
		$this->assertSame(
			'failed',
			$this->job()->run(
				array(
					'group_key' => $group,
					'attempt'   => 3,
				)
			)
		);
		$this->assertSame( NotificationRepository::EMAIL_FAILED, $this->latest()['email_status'] );

		remove_filter( 'pre_wp_mail', '__return_false' );
		$this->assertSame( 'empty', $this->job()->run( array( 'group_key' => $group ) ) );
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_sent() );
	}

	/**
	 * A retry after a success sends nothing more.
	 *
	 * @covers TC-CORE-010e
	 */
	public function test_sent_group_is_not_sent_again(): void {
		$this->notifier()->notify( 'assigned', array( $this->writer ), $this->context() );
		$group = $this->writer . ':41';

		$this->assertSame( 'sent', $this->job()->run( array( 'group_key' => $group ) ) );
		$this->assertSame(
			'empty',
			$this->job()->run(
				array(
					'group_key' => $group,
					'attempt'   => 1,
				)
			)
		);
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_sent( 1 ) );
	}

	/**
	 * `gate_overridden` email can't be turned off and has no preferences link.
	 *
	 * @covers TC-CORE-010f
	 */
	public function test_gate_overridden_email_is_sent_even_when_turned_off(): void {
		update_user_option( $this->writer, UserPreferences::NOTIFICATIONS_KEY, (string) wp_json_encode( array( 'gate_overridden' => array( 'email' => false ) ) ) );

		$this->notifier()->notify( 'gate_overridden', array( $this->writer ), $this->context( array( 'reason' => 'Embargo lifted' ) ) );

		$this->assertSame( 'sent', $this->job()->run( array( 'group_key' => $this->writer . ':41' ) ) );
		$sent = tests_retrieve_phpmailer_instance()->get_sent();
		$this->assertNotFalse( $sent );
		$this->assertStringContainsString( 'Published without approval', $sent->subject );
		$this->assertStringNotContainsString( 'profile.php#eo-notifications', $sent->body );
	}

	/**
	 * A mention read in-app before the window closes is not emailed.
	 *
	 * @covers TC-CORE-010g
	 */
	public function test_mention_read_in_app_drops_the_email(): void {
		$ids = $this->notifier()->notify( 'mentioned', array( $this->writer ), $this->context( array( 'comment' => 'Can you check the intro?' ) ) );
		$this->repository()->mark_read( $ids[0], $this->writer );

		$this->assertSame( 'empty', $this->job()->run( array( 'group_key' => $this->writer . ':41' ) ) );
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_sent() );
		$this->assertSame( NotificationRepository::EMAIL_SKIPPED, $this->latest()['email_status'] );
	}

	/**
	 * Sender name and reply-to come from Settings › General; there is a text alternative.
	 *
	 * @covers TC-CORE-010
	 */
	public function test_sender_name_reply_to_and_text_part(): void {
		update_option(
			'eorb_settings_general',
			array(
				'email_sender_name' => 'Lumen Editorial',
				'email_reply_to'    => 'desk@example.org',
			)
		);
		$this->notifier()->notify( 'approved', array( $this->writer ), $this->context() );

		$this->job()->run( array( 'group_key' => $this->writer . ':41' ) );

		$mailer = tests_retrieve_phpmailer_instance();
		$this->assertSame( 'Lumen Editorial', $mailer->FromName ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
		$this->assertStringContainsString( 'Reply-To: desk@example.org', (string) $mailer->get_sent()->header );
		$this->assertStringContainsString( 'Open the task: http', $mailer->AltBody ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
	}

	/**
	 * Without Action Scheduler ready, the email falls back to WP-Cron.
	 *
	 * @covers TC-CORE-SEC-05
	 */
	public function test_wp_cron_fallback_without_action_scheduler(): void {
		$jobs = new class() extends JobScheduler {
			public function is_ready(): bool {
				return false;
			}
		};
		$job  = new SendEmailJob( $this->repository(), new \EditorialOrbit\Core\Notifications\EmailRenderer(), $jobs );

		$job->schedule( '7:99' );

		$this->assertNotFalse( wp_next_scheduled( SendEmailJob::HOOK, array( array( 'group_key' => '7:99' ) ) ) );
		wp_clear_scheduled_hook( SendEmailJob::HOOK, array( array( 'group_key' => '7:99' ) ) );
	}

	/**
	 * Imports send nothing.
	 */
	public function test_import_source_sends_nothing(): void {
		$this->assertSame( array(), $this->notifier()->notify( 'assigned', array( $this->writer ), array( 'source' => 'import' ) + $this->context() ) );
	}

	/**
	 * The daily digest runs its sections once per day.
	 */
	public function test_daily_digest_runs_once_per_day(): void {
		$runs = 0;
		$hook = static function () use ( &$runs ): void {
			++$runs;
		};
		add_action( 'eorb_daily_digest_run', $hook );

		$digest = Plugin::instance()->container()->get( DailyDigestJob::class );
		$this->assertTrue( $digest->run( array( 'date' => '2026-12-04' ) ) );
		$this->assertFalse( $digest->run( array( 'date' => '2026-12-04' ) ) );
		$this->assertTrue( $digest->run( array( 'date' => '2026-12-05' ) ) );

		remove_action( 'eorb_daily_digest_run', $hook );
		$this->assertSame( 2, $runs );
	}

	/**
	 * `sent_back` follows the `changes_requested` preference (R94).
	 */
	public function test_sent_back_follows_the_changes_requested_preference(): void {
		( new UserPreferences() )->update( $this->writer, array( 'changes_requested' => array( 'email' => false ) ), null );

		$this->notifier()->notify( 'sent_back', array( $this->writer ), $this->context( array( 'comment' => 'Tighten the intro' ) ) );

		$row = $this->latest();
		$this->assertSame( 'sent_back', $row['event_type'] );
		$this->assertSame( NotificationRepository::EMAIL_NONE, $row['email_status'] );
	}

	/**
	 * `pre_wp_mail` counter.
	 *
	 * @param mixed $value Short-circuit value.
	 * @return mixed
	 */
	public function count_mail( $value ) {
		++$this->mail_calls;

		return $value;
	}

	/**
	 * Context for task 41.
	 *
	 * @param array<string, string> $vars Extra placeholder values.
	 * @return array<string, mixed>
	 */
	private function context( array $vars = array() ): array {
		return array(
			'task_id' => 41,
			'vars'    => $vars + array(
				'task' => 'Launch post',
				'step' => 'Review',
				'due'  => 'Tue 10 Nov',
			),
		);
	}

	/**
	 * Pending email jobs.
	 *
	 * @param array<string, mixed>|null $payload Only this payload.
	 * @return array<int, \ActionScheduler_Action>
	 */
	private function pending_jobs( ?array $payload = null ): array {
		$query = array(
			'hook'     => SendEmailJob::HOOK,
			'status'   => ActionScheduler_Store::STATUS_PENDING,
			'per_page' => -1,
		);
		if ( null !== $payload ) {
			$query['args'] = array( $payload );
		}

		return as_get_scheduled_actions( $query );
	}

	/**
	 * The writer's newest notification.
	 *
	 * @return array<string, mixed>
	 */
	private function latest(): array {
		return $this->repository()->for_user( $this->writer, false, 1, 1 )[0];
	}

	private function notifier(): Notifier {
		return Plugin::instance()->container()->get( Notifier::class );
	}

	private function repository(): NotificationRepository {
		return Plugin::instance()->container()->get( NotificationRepository::class );
	}

	private function job(): SendEmailJob {
		return Plugin::instance()->container()->get( SendEmailJob::class );
	}
}
