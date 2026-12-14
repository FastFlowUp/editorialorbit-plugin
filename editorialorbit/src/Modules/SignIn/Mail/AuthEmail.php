<?php
/**
 * The EditorialOrbit email template for sign-in emails (auth.md §10): reset, password changed
 * and invite.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Mail;

use EditorialOrbit\Core\Notifications\EmailLayout;
use PHPMailer\PHPMailer\PHPMailer;

defined( 'ABSPATH' ) || exit;

/**
 * The shared email layout (R842) with a text alternative: one heading, a few short lines, at
 * most one button, quiet notes, then a footer naming the site (no author byline in emails to
 * users, R134). No remote images, no tracking. Links use `wp_login_url()`, so a moved login
 * address (WPS Hide Login) is followed.
 *
 * @phpstan-type Email array{to: string, subject: string, html: string, text: string}
 */
final class AuthEmail {

	/**
	 * Build an email on the shared layout (`Core\Notifications\EmailLayout`, R842).
	 *
	 * @param string $to      Recipient address.
	 * @param string $subject Subject.
	 * @param string $heading Heading inside the email.
	 * @param array  $lines   Paragraphs before the button.
	 * @param string $button  Button label, or '' for none.
	 * @param string $link    Button address.
	 * @param array  $after   Quiet paragraphs after the button.
	 * @param array  $options Optional: `eyebrow` {text, tone}, `facts` [{label, value}] after the
	 *                        paragraphs, `callout` {title, text} at the end, `preheader`, `reason`.
	 * @phpstan-param list<string> $lines
	 * @phpstan-param list<string> $after
	 * @phpstan-param array{eyebrow?: array{text: string, tone?: string}, facts?: list<array{label: string, value: string}>, callout?: array{title?: string, text: string}, preheader?: string, reason?: string} $options
	 * @return Email
	 */
	public static function build( string $to, string $subject, string $heading, array $lines, string $button = '', string $link = '', array $after = array(), array $options = array() ): array {
		$site = self::site_name();
		$body = array_map( static fn( string $line ): array => array( 'p' => $line ), $lines );
		if ( ! empty( $options['facts'] ) ) {
			$body[] = array( 'facts' => $options['facts'] );
		}
		$tail = array_map( static fn( string $line ): array => array( 'note' => $line ), $after );
		if ( isset( $options['callout'] ) ) {
			$tail[] = array_merge( array( 'callout' => $options['callout']['text'] ), isset( $options['callout']['title'] ) ? array( 'title' => $options['callout']['title'] ) : array() );
		}

		$content = array(
			'subject'   => $subject,
			'preheader' => $options['preheader'] ?? ( $lines[0] ?? $heading ),
			'heading'   => $heading,
			'body'      => $body,
			'after'     => $tail,
			'footer'    => array(
				/* translators: %s: site name. */
				'reason' => $options['reason'] ?? sprintf( __( 'You get this email because of your account on %s.', 'editorialorbit' ), $site ),
			),
		);
		if ( '' !== $button && '' !== $link ) {
			$content['action']    = array(
				'label' => $button,
				'url'   => $link,
			);
			$content['show_link'] = true;
		}
		if ( isset( $options['eyebrow'] ) ) {
			$content['eyebrow'] = $options['eyebrow'];
		}

		$email = EmailLayout::render( $content, $site );

		return array(
			'to'      => $to,
			'subject' => $subject,
			'html'    => $email['html'],
			'text'    => $email['text'],
		);
	}

	/**
	 * Send an email as HTML with its text alternative.
	 *
	 * @param array $email The email.
	 * @phpstan-param Email $email
	 * @return bool Whether `wp_mail` accepted it.
	 */
	public static function send( array $email ): bool {
		return EmailLayout::send( $email );
	}

	/**
	 * Make core's `wp_mail()` arguments (for filters such as `retrieve_password_notification_email`)
	 * send this email as HTML, with the text part added when PHPMailer runs.
	 *
	 * @param array $email The email.
	 * @phpstan-param Email $email
	 * @return array{to: string, subject: string, message: string, headers: list<string>}
	 */
	public static function as_wp_mail_args( array $email ): array {
		$text = $email['text'];

		$alt_body = static function ( $phpmailer ) use ( &$alt_body, $text ): void {
			if ( $phpmailer instanceof PHPMailer ) {
				$phpmailer->AltBody = $text; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
			}
			remove_action( 'phpmailer_init', $alt_body );
		};
		add_action( 'phpmailer_init', $alt_body );

		return array(
			'to'      => $email['to'],
			'subject' => $email['subject'],
			'message' => $email['html'],
			'headers' => array( 'Content-Type: text/html; charset=UTF-8' ),
		);
	}

	/**
	 * The site name as people read it.
	 */
	public static function site_name(): string {
		return wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
	}
}
