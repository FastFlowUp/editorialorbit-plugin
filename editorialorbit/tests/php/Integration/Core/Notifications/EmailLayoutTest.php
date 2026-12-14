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

use EditorialOrbit\Core\Notifications\EmailLayout;
use EditorialOrbit\Core\Notifications\EmailRenderer;
use EditorialOrbit\Modules\SignIn\Invite\InviteMailer;
use EditorialOrbit\Modules\SignIn\Link\SignInLinkMailer;
use EditorialOrbit\Modules\SignIn\Mail\AuthEmail;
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

		return array(
			'plugin-approval' => $approval,
			'plugin-mention'  => $mention,
			'plugin-grouped'  => $grouped,
			'plugin-sign-in'  => ( new SignInLinkMailer() )->build( $this->user, 'https://lumen.test/wp-login.php?action=eorb_link&eorb_key=abc&u=7', (int) gmmktime( 14, 18, 0, 12, 7, 2026 ), 'Chrome on macOS' ),
			'plugin-invite'   => ( new InviteMailer() )->build( $this->user, $this->user, 'https://lumen.test/wp-login.php?action=eorb_invite&eorb_key=abc' ),
			'plugin-security' => $security,
		);
	}

	/**
	 * Stable output: the test site's address, user IDs and signed tokens vary per run.
	 *
	 * @param string $s Rendered output.
	 */
	private static function normalise( string $s ): string {
		$s = str_replace( array( untrailingslashit( home_url() ), str_replace( '/', '\/', untrailingslashit( home_url() ) ) ), 'https://lumen.test', $s );
		$s = (string) preg_replace( '/([?&;]u=)\d+/', '${1}7', $s );
		$s = (string) preg_replace( '/([?&;]t=)[A-Za-z0-9_-]+/', '${1}TOKEN', $s );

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
			$this->assertStringContainsString( 'Sent by Lumen Media with EditorialOrbit for WordPress', $email['text'], $name );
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
}
