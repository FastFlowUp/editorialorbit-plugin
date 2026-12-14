<?php
/**
 * Settings › General › Notifications applied to real emails (M1-T19).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Settings;

use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Core\Notifications\Jobs\SendEmailJob;
use EditorialOrbit\Core\Notifications\NotificationRepository;
use EditorialOrbit\Core\Notifications\NotificationsServiceProvider;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\Rest\UserPreferences;
use EditorialOrbit\Core\Settings\SettingsRepository;
use EditorialOrbit\Modules\FocusedAdmin\BrandingSettings;
use EditorialOrbit\Modules\FocusedAdmin\MailFrom;
use EditorialOrbit\Plugin;
use WP_UnitTestCase;

/**
 * EO-SET-004: the site's email defaults and sender headers.
 */
final class NotificationDefaultsTest extends WP_UnitTestCase {

	/**
	 * Task author.
	 *
	 * @var int
	 */
	private int $writer;

	/**
	 * Administrator who saves the settings.
	 *
	 * @var int
	 */
	private int $admin;

	public function set_up(): void {
		parent::set_up();
		Plugin::instance()->add_provider( new NotificationsServiceProvider() );
		( new RoleInstaller( new Capabilities() ) )->install();

		reset_phpmailer_instance();
		add_filter( 'map_meta_cap', array( self::class, 'view_task' ), 99, 2 );
		add_filter( 'wp_mail_from', array( self::class, 'from_address' ) );

		$this->writer = self::factory()->user->create(
			array(
				'role'       => 'author',
				'user_email' => 'writer.t19@example.org',
			)
		);
		$this->admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
	}

	public function tear_down(): void {
		remove_filter( 'map_meta_cap', array( self::class, 'view_task' ), 99 );
		remove_filter( 'wp_mail_from', array( self::class, 'from_address' ) );
		delete_option( 'eorb_settings_general' );
		wp_set_current_user( 0 );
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
	 * Everyone may view the test task.
	 *
	 * @param array<int, string> $caps Primitive caps.
	 * @param string             $cap  Capability.
	 * @return array<int, string>
	 */
	public static function view_task( $caps, $cap ) {
		return 'eorb_view_task' === $cap ? array( 'exist' ) : $caps;
	}

	/**
	 * Site default for `approved` email off, no personal preference: in-app only.
	 *
	 * @covers TC-SET-004b
	 */
	public function test_site_email_default_off_sends_no_email(): void {
		$this->save( array( 'notifications' => array( 'approved' => array( 'email' => false ) ) ) );

		$this->notifier()->notify( 'approved', array( $this->writer ), $this->context() );

		$row = $this->repository()->for_user( $this->writer, false, 1, 1 )[0];
		$this->assertSame( 'approved', $row['event_type'] );
		$this->assertSame( NotificationRepository::EMAIL_NONE, $row['email_status'] );
		$this->assertSame( 'empty', $this->job()->run( array( 'group_key' => $this->writer . ':41' ) ) );
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_sent() );
	}

	/**
	 * Site default off, the person's own preference on: they get the email.
	 *
	 * @covers TC-SET-004c
	 */
	public function test_personal_preference_wins_over_site_default(): void {
		$this->save( array( 'notifications' => array( 'approved' => array( 'email' => false ) ) ) );
		( new UserPreferences() )->update( $this->writer, array( 'approved' => array( 'email' => true ) ), null );

		$this->notifier()->notify( 'approved', array( $this->writer ), $this->context() );

		$this->assertSame( 'sent', $this->job()->run( array( 'group_key' => $this->writer . ':41' ) ) );
		$sent = tests_retrieve_phpmailer_instance()->get_sent();
		$this->assertNotFalse( $sent );
		$this->assertSame( 'writer.t19@example.org', $sent->to[0][0] );
	}

	/**
	 * Sender name and reply-to saved through Settings are on the email; other emails keep theirs.
	 *
	 * @covers TC-SET-004d
	 */
	public function test_sender_name_and_reply_to_only_on_our_emails(): void {
		$this->save(
			array(
				'email_sender_name' => 'Lumen Editorial',
				'email_reply_to'    => 'editors@lumen.test',
			)
		);

		$this->notifier()->notify( 'assigned', array( $this->writer ), $this->context() );
		$this->assertSame( 'sent', $this->job()->run( array( 'group_key' => $this->writer . ':41' ) ) );

		$mailer = tests_retrieve_phpmailer_instance();
		$this->assertSame( 'Lumen Editorial', $mailer->FromName ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
		$this->assertStringContainsString( 'Reply-To: editors@lumen.test', (string) $mailer->get_sent()->header );

		reset_phpmailer_instance();
		wp_mail( 'someone@example.org', 'Core email', 'Hello' );
		$core = tests_retrieve_phpmailer_instance();
		$this->assertSame( 'WordPress', $core->FromName ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
		$this->assertStringNotContainsString( 'editors@lumen.test', (string) $core->get_sent()->header );
	}

	/**
	 * With Focused admin on, the Branding sender name wins over the General tab's.
	 *
	 * @covers TC-SET-004e
	 */
	public function test_focused_admin_sender_overrides_the_general_name(): void {
		$this->save(
			array(
				'email_sender_name' => 'Lumen Editorial',
				'email_reply_to'    => 'editors@lumen.test',
			)
		);
		update_option(
			BrandingSettings::OPTION,
			array(
				'enabled'     => true,
				'sender_name' => 'Lumen Newsroom',
			)
		);
		$mail_from = array( new MailFrom( new BrandingSettings() ), 'from' );
		add_filter( 'eorb_email_from', $mail_from, 20 );

		try {
			$this->notifier()->notify( 'assigned', array( $this->writer ), $this->context() );
			$this->assertSame( 'sent', $this->job()->run( array( 'group_key' => $this->writer . ':41' ) ) );
		} finally {
			remove_filter( 'eorb_email_from', $mail_from, 20 );
			delete_option( BrandingSettings::OPTION );
		}

		$mailer = tests_retrieve_phpmailer_instance();
		$this->assertSame( 'Lumen Newsroom', $mailer->FromName ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
		$this->assertStringContainsString( 'Reply-To: editors@lumen.test', (string) $mailer->get_sent()->header );
	}

	/**
	 * Save General settings the way `PUT /settings/general` does.
	 *
	 * @param array<string, mixed> $values Values.
	 */
	private function save( array $values ): void {
		Plugin::instance()->container()->get( SettingsRepository::class )->save( 'general', $values, $this->admin );
	}

	/**
	 * Context for task 41.
	 *
	 * @return array<string, mixed>
	 */
	private function context(): array {
		return array(
			'task_id' => 41,
			'vars'    => array(
				'task' => 'Launch post',
				'step' => 'Review',
				'due'  => 'Tue 10 Nov',
			),
		);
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
