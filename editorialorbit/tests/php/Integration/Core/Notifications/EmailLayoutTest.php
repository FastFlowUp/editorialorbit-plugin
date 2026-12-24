<?php
/**
 * The shared email layout and the plugin's emails on it (notifications.md §5, R842).
 *
 * Snapshots live in `__snapshots__/mail/`; run with `EORB_UPDATE_SNAPSHOTS=1` to rewrite them.
 * The cloud's preview script copies them to cloud/mail-previews/ (plugin-*.html).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Notifications;

use EditorialOrbit\Core\Auth\AuthEvents;
use EditorialOrbit\Core\Auth\AuthSettings;
use EditorialOrbit\Core\Auth\Limits\Lockout;
use EditorialOrbit\Core\Auth\Limits\RateLimiter;
use EditorialOrbit\Core\Notifications\EmailLayout;
use EditorialOrbit\Core\Notifications\EmailRenderer;
use EditorialOrbit\Modules\SignIn\Emergency\EmergencyAdmin;
use EditorialOrbit\Modules\SignIn\Invite\InviteMailer;
use EditorialOrbit\Modules\SignIn\Link\SignInLinkMailer;
use EditorialOrbit\Modules\SignIn\Mail\AccountNotice;
use EditorialOrbit\Modules\SignIn\Mail\AuthEmail;
use EditorialOrbit\Modules\SignIn\Password\ResetFlow;
use EditorialOrbit\Plugin;
use PHPMailer\PHPMailer\PHPMailer;
use ReflectionMethod;
use WP_UnitTestCase;
use WP_User;

/**
 * Snapshots and layout rules for every plugin email.
 *
 * @covers TC-CORE-010
 * @covers TC-CORE-010f
 */
final class EmailLayoutTest extends WP_UnitTestCase {

	private const SNAPSHOTS = __DIR__ . '/__snapshots__/mail/';

	/**
	 * The recipient.
	 *
	 * @var WP_User
	 */
	private WP_User $user;

	public function set_up(): void {
		parent::set_up();
		update_option( 'blogname', 'Lumen Media' );
		update_option( 'time_format', 'H:i' );
		update_option( 'date_format', 'j F Y' );
		update_option( 'timezone_string', 'UTC' );
		$this->user = new WP_User(
			self::factory()->user->create(
				array(
					'user_email'   => 'maya@lumen.test',
					'display_name' => 'Maya Chen',
					'role'         => 'editor',
				)
			)
		);
	}

	/**
	 * Every plugin email with sample data.
	 *
	 * @return array<string, array{subject: string, html: string, text: string}>
	 */
	private function samples(): array {
		$renderer = new EmailRenderer();
		$row      = fn( string $event, array $data, string $at = '2026-12-07 14:03:00' ): array => array(
			'id'           => 1,
			'user_id'      => $this->user->ID,
			'event_type'   => $event,
			'task_id'      => 1842,
			'object_type'  => 'task',
			'object_id'    => 1842,
			'actor_id'     => 0,
			'data'         => array_merge(
				array(
					'actor' => 'Daniel Okafor',
					'task'  => 'Introducing Lumen 3.0: faster dashboards',
				),
				$data
			),
			'link'         => 'admin.php?page=eorb-task&id=1842',
			'group_key'    => null,
			'read_at'      => null,
			'email_status' => 'pending',
			'emailed_at'   => null,
			'created_at'   => $at,
		);

		$approval = $renderer->render( $this->user, array( $row( 'submitted_for_review', array( 'planned_date' => 'Tue 10 Nov 2026, 09:00' ) ) ) );
		$mention  = $renderer->render( $this->user, array( $row( 'mentioned', array( 'comment' => "Can we lead with the 40% speed-up? It's the headline.\nHappy to help rewrite the intro." ) ) ) );
		$grouped  = $renderer->render(
			$this->user,
			array(
				$row(
					'assigned',
					array(
						'step' => 'Draft',
						'due'  => 'Fri 11 Dec',
					),
					'2026-12-07 14:01:00'
				),
				$row( 'mentioned', array( 'comment' => 'See the new outline.' ), '2026-12-07 14:03:00' ),
				$row( 'approved', array(), '2026-12-07 14:05:00' ),
			)
		);

		$security = AuthEmail::build(
			'maya@lumen.test',
			'Your Lumen Media password was changed',
			'Your password was changed',
			array( 'The password for maya@lumen.test on Lumen Media was changed just now, and you were signed out everywhere else.' ),
			'Reset your password',
			'https://lumen.test/wp-login.php?action=lostpassword',
			array(),
			array(
				'eyebrow' => array(
					'text' => 'Security notice',
					'tone' => 'warning',
				),
				'facts'   => array(
					array(
						'label' => 'Account',
						'value' => 'maya@lumen.test',
					),
					array(
						'label' => 'When',
						'value' => '7 December 2026 14:03',
					),
				),
				'callout' => array(
					'title' => 'Wasn\'t you?',
					'text'  => 'If you didn\'t change it, reset your password now and tell your administrator.',
				),
			)
		);

		$one = fn( string $event, array $data, array $over = array() ): array => $renderer->render( $this->user, array( array_merge( $row( $event, $data ), $over ) ) );

		return array(
			'plugin-approval'       => $approval,
			'plugin-approved'       => $one( 'approved', array() ),
			'plugin-changes'        => $one( 'changes_requested', array( 'comment' => 'Lead with the 40% speed-up and cut the second chart.' ) ),
			'plugin-overdue'        => $one(
				'overdue',
				array(
					'step' => 'Edit',
					'due'  => 'Fri 4 Dec',
				)
			),
			'plugin-published'      => $one( 'published', array( 'permalink' => 'https://lumen.test/introducing-lumen-3/' ) ),
			'plugin-publish-failed' => $one(
				'publish_target_failed',
				array(
					'target_site' => 'Lumen Blog',
					'n'           => '3',
				)
			),
			'plugin-admin-alert'    => $one(
				'google_reconnect',
				array( 'time' => '7 December 2026 06:00' ),
				array(
					'task_id'     => null,
					'object_type' => null,
					'object_id'   => null,
					'link'        => 'admin.php?page=eorb-settings&tab=analytics',
				)
			),
			'plugin-mention'        => $mention,
			'plugin-grouped'        => $grouped,
			'plugin-sign-in'        => ( new SignInLinkMailer() )->build( $this->user, 'https://lumen.test/wp-login.php?action=eorb_link&eorb_key=abc&u=7', (int) gmmktime( 14, 18, 0, 12, 7, 2026 ), 'Chrome on macOS' ),
			'plugin-invite'         => ( new InviteMailer() )->build( $this->user, $this->user, 'https://lumen.test/wp-login.php?action=eorb_invite&eorb_key=abc' ),
			'plugin-security'       => $security,
		) + $this->sent_emails();
	}

	/**
	 * The security emails as their own code sends them (captured before `wp_mail` sends).
	 *
	 * @return array<string, array{subject: string, html: string, text: string}>
	 */
	private function sent_emails(): array {
		$c      = Plugin::instance()->container();
		$events = $c->get( AuthEvents::class );
		$admin  = new WP_User(
			self::factory()->user->create(
				array(
					'user_email'   => 'daniel@lumen.test',
					'display_name' => 'Daniel Okafor',
					'role'         => 'administrator',
				)
			)
		);

		self::factory()->user->create(
			array(
				'user_email'   => 'priya@lumen.test',
				'display_name' => 'Priya Nair',
				'role'         => 'administrator',
			)
		);

		$_SERVER['REMOTE_ADDR']     = '198.51.100.20';
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

		$lockout   = new Lockout( new RateLimiter(), new AuthSettings(), $events, static fn(): string => '198.51.100.20' );
		$reset     = new ResetFlow( new RateLimiter(), $lockout, new AuthSettings(), $events );
		$emergency = new EmergencyAdmin( new AuthSettings(), $events );
		$private   = static function ( object $on, string $method, array $args ): void {
			$m = new ReflectionMethod( $on, $method );
			$m->setAccessible( true );
			$m->invokeArgs( $on, $args );
		};

		return array(
			'plugin-reset'            => $this->capture( fn() => $reset->send_reset_email( $this->user ) ),
			'plugin-password-changed' => $this->capture( fn() => $reset->finish_reset( $this->user ) ),
			'plugin-lockout'          => $this->capture( fn() => $private( $lockout, 'email_owner', array( $this->user ) ) ),
			'plugin-new-method'       => $this->capture( fn() => AccountNotice::new_method( $this->user, 'Google' ) ),
			'plugin-two-step-off'     => $this->capture( fn() => AccountNotice::two_step_off( $this->user, $admin ) ),
			'plugin-emergency-used'   => $this->capture( fn() => $private( $emergency, 'email_admins', array( $admin ) ), $admin->user_email ),
			'plugin-emergency-lost'   => $this->capture( fn() => $private( $emergency, 'lose', array( $admin->ID ) ), 'priya@lumen.test' ),
		);
	}

	/**
	 * The email a call sends: subject, HTML and the text part PHPMailer would carry.
	 *
	 * @param callable $send Sends one or more emails.
	 * @param string   $to   Keep the email to this address ('' for the first one).
	 * @return array{subject: string, html: string, text: string}
	 */
	private function capture( callable $send, string $to = '' ): array {
		$mails = array();
		$grab  = static function ( $short, array $atts ) use ( &$mails ) {
			$mailer = new PHPMailer();
			do_action_ref_array( 'phpmailer_init', array( &$mailer ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook, run the way wp_mail() runs it.
			$mails[] = array(
				'to'      => implode( ',', (array) $atts['to'] ),
				'subject' => (string) $atts['subject'],
				'html'    => (string) $atts['message'],
				'text'    => (string) $mailer->AltBody, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
			);
			return true;
		};
		add_filter( 'pre_wp_mail', $grab, 10, 2 );
		$when = (string) wp_date( 'j F Y H:i' );
		try {
			$send();
		} finally {
			remove_filter( 'pre_wp_mail', $grab, 10 );
		}
		foreach ( $mails as $mail ) {
			if ( '' === $to || str_contains( $mail['to'], $to ) ) {
				$this->assertNotSame( '', $mail['text'], "{$mail['subject']}: a text part." );
				return array(
					'subject' => $mail['subject'],
					'html'    => str_replace( $when, '7 December 2026 14:03', $mail['html'] ),
					'text'    => str_replace( $when, '7 December 2026 14:03', $mail['text'] ),
				);
			}
		}
		$this->fail( 'No email was sent.' );
	}

	/**
	 * Stable output: the test site's address, user IDs and signed tokens vary per run.
	 *
	 * @param string $s Rendered output.
	 */
	private static function normalise( string $s ): string {
		$s = str_replace( array( untrailingslashit( home_url() ), str_replace( '/', '\/', untrailingslashit( home_url() ) ) ), 'https://lumen.test', $s );
		$s = str_replace( '>' . wp_parse_url( home_url(), PHP_URL_HOST ) . '<', '>lumen.test<', $s );
		$s = str_replace( ' · ' . wp_parse_url( home_url(), PHP_URL_HOST ) . "\n", " · lumen.test\n", $s );
		$s = (string) preg_replace( '/([?&;]u=)\d+/', '${1}7', $s );
		$s = (string) preg_replace( '/([?&;]t=)[A-Za-z0-9_-]+/', '${1}TOKEN', $s );
		$s = (string) preg_replace( '/([?&;](?:amp;|#038;)?key=)[A-Za-z0-9_-]+/', '${1}KEY', $s );
		$s = (string) preg_replace( '/([?&;](?:amp;|#038;)?login=)[A-Za-z0-9%._-]+/', '${1}maya', $s );

		return $s;
	}

	public function test_every_email_matches_its_snapshots(): void {
		foreach ( $this->samples() as $name => $email ) {
			foreach ( array(
				'html' => $email['html'],
				'txt'  => "Subject: {$email['subject']}\n\n{$email['text']}",
			) as $ext => $out ) {
				$out  = self::normalise( $out );
				$file = self::SNAPSHOTS . $name . '.' . $ext;
				if ( getenv( 'EORB_UPDATE_SNAPSHOTS' ) || ! file_exists( $file ) ) {
					wp_mkdir_p( self::SNAPSHOTS );
					file_put_contents( $file, $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test snapshots.
				}
				$this->assertSame( file_get_contents( $file ), $out, "{$name}.{$ext} changed; run with EORB_UPDATE_SNAPSHOTS=1 if that's intended." ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test snapshots.
			}
		}
	}

	public function test_every_email_keeps_the_layout_rules(): void {
		foreach ( $this->samples() as $name => $email ) {
			$html = $email['html'];
			$this->assertLessThan( 30 * 1024, strlen( $html ), "{$name}: well under Gmail's 102 KB clip." );
			$this->assertStringStartsWith( "<!DOCTYPE html>\n<html lang=\"en-US\" dir=\"ltr\"", $html, $name );
			$this->assertStringContainsString( '<meta name="color-scheme" content="light dark">', $html, $name );
			$this->assertStringContainsString( '@media (prefers-color-scheme:dark)', $html, $name );
			$this->assertStringContainsString( '[data-ogsc]', $html, $name );
			$this->assertSame( 0, preg_match( '/<table(?![^>]*role="presentation")/', $html ), "{$name}: every table is presentational." );
			$this->assertSame( 0, preg_match( '/<img\b|src=|url\(/i', $html ), "{$name}: no remote images, no tracking." );
			$this->assertStringContainsString( "\nLumen Media · lumen.test\n", self::normalise( $email['text'] ), "{$name}: the footer names the sending site, not EditorialOrbit (R134, R995)." );
			$this->assertStringNotContainsString( 'EditorialOrbit for WordPress', $email['text'], $name );
			$this->assertSame( 1, preg_match( '/<td height="4" bgcolor="#[0-9A-F]{6}"/', $html ), "{$name}: one coloured top edge." );
			$this->assertStringNotContainsString( 'rhy.io', $html, "{$name}: no author byline in emails to users (R134)." );
			$this->assertSame( 0, preg_match( '/<[a-z]/i', $email['text'] ), "{$name}: the text part is plain." );
		}
	}

	public function test_it_escapes_everything_it_is_given(): void {
		$email = EmailLayout::render(
			array(
				'subject' => '<b>S</b>',
				'heading' => '<script>alert(1)</script>',
				'body'    => array(
					array( 'p' => '<img src=x onerror=alert(1)>' ),
					array(
						'facts' => array(
							array(
								'label' => '"L"',
								'value' => '<i>v</i>',
							),
						),
					),
				),
				'action'  => array(
					'label' => 'Go',
					'url'   => 'javascript:alert(1)',
				),
				'footer'  => array( 'reason' => 'R' ),
			),
			'<Site>'
		);

		$this->assertStringNotContainsString( '<script>', $email['html'] );
		$this->assertStringNotContainsString( '<img', $email['html'] );
		$this->assertStringNotContainsString( 'javascript:', $email['html'] );
		$this->assertStringContainsString( '&lt;Site&gt;', $email['html'] );
		$this->assertStringContainsString( '&lt;i&gt;v&lt;/i&gt;', $email['html'] );
	}

	public function test_preferences_and_unsubscribe_links_only_when_the_email_can_be_turned_off(): void {
		$renderer = new EmailRenderer();
		$row      = array(
			'id'           => 1,
			'user_id'      => $this->user->ID,
			'event_type'   => 'approved',
			'task_id'      => 41,
			'object_type'  => 'task',
			'object_id'    => 41,
			'actor_id'     => 0,
			'data'         => array( 'task' => 'Pricing explainer' ),
			'link'         => '',
			'group_key'    => null,
			'read_at'      => null,
			'email_status' => 'pending',
			'emailed_at'   => null,
			'created_at'   => '2026-12-07 14:03:00',
		);

		$open = $renderer->render( $this->user, array( $row ) );
		$this->assertStringContainsString( 'profile.php#eo-notifications', $open['html'] );
		$this->assertStringContainsString( 'action=eorb_unsubscribe', $open['html'] );
		$this->assertStringContainsString( 'TSK-41', $open['html'] );
		$this->assertStringStartsWith( '[TSK-41] Approved: Pricing explainer', $open['subject'] );

		$locked = $renderer->render( $this->user, array( array_merge( $row, array( 'event_type' => 'gate_overridden' ) ) ) );
		$this->assertStringNotContainsString( 'profile.php#eo-notifications', $locked['html'] );
		$this->assertStringNotContainsString( 'action=eorb_unsubscribe', $locked['html'] );
	}

	/**
	 * R995: the top edge and chip follow the email's tone; alert cards, the secondary link and the
	 * sign-off render in both parts; admin alerts without a task say so in the chip.
	 */
	public function test_tones_alerts_secondary_link_and_sign_off(): void {
		$email = EmailLayout::render(
			array(
				'subject'   => 'S',
				'heading'   => 'H',
				'eyebrow'   => array(
					'text' => 'Not published',
					'tone' => 'danger',
				),
				'body'      => array(
					array(
						'alert' => 'Lumen Blog didn\'t accept it.',
						'title' => 'Couldn\'t publish',
						'tone'  => 'danger',
					),
				),
				'action'    => array(
					'label' => 'Open the task',
					'url'   => 'https://lumen.test/a',
				),
				'secondary' => array(
					'label' => 'Check the connection',
					'url'   => 'https://lumen.test/b',
				),
				'signoff'   => 'Lumen Media',
				'footer'    => array( 'reason' => 'R' ),
			),
			'Lumen Media'
		);

		$this->assertStringContainsString( '<td height="4" bgcolor="#C2402F"', $email['html'] );
		$this->assertStringContainsString( 'class="eo-tone-danger"', $email['html'] );
		$this->assertStringContainsString( 'class="eo-alert-danger"', $email['html'] );
		$this->assertStringContainsString( 'href="https://lumen.test/b"', $email['html'] );
		$this->assertStringContainsString( "Couldn't publish\nLumen Blog didn't accept it.\n\nOpen the task: https://lumen.test/a\n\nCheck the connection: https://lumen.test/b\n\nLumen Media\n", $email['text'] );

		$plain = EmailLayout::render(
			array(
				'subject' => 'S',
				'heading' => 'H',
				'footer'  => array( 'reason' => 'R' ),
			),
			'Lumen Media'
		);
		$this->assertStringContainsString( '<td height="4" bgcolor="#6D3FD6"', $plain['html'], 'The brand violet without a status.' );

		$samples = $this->samples();
		$this->assertStringContainsString( 'class="eo-tone-success"', $samples['plugin-approved']['html'] );
		$this->assertStringContainsString( 'class="eo-tone-warning"', $samples['plugin-changes']['html'] );
		$this->assertStringContainsString( 'class="eo-tone-danger"', $samples['plugin-publish-failed']['html'] );
		$this->assertStringContainsString( 'class="eo-tone-neutral"', $samples['plugin-approval']['html'] );
		$this->assertStringContainsString( "[Admin alert]\n", $samples['plugin-admin-alert']['text'] );
		foreach ( $samples as $name => $sample ) {
			$this->assertLessThanOrEqual( EmailRenderer::SUBJECT_MAX, mb_strlen( $sample['subject'] ), $name );
		}
	}
}
