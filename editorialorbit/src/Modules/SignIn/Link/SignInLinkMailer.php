<?php
/**
 * The sign-in link email (EO-AUTH-014).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Link;

use EditorialOrbit\Modules\SignIn\Mail\AuthEmail;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Subject "Your sign-in link for {site}", one button **Sign in to {site}**, the time it stops
 * working, the browser it was asked from and "If you didn't ask for this, ignore this email."
 */
class SignInLinkMailer {

	/**
	 * Build the email.
	 *
	 * @param WP_User $user    Recipient.
	 * @param string  $link    The link.
	 * @param int     $expires Unix time it stops working.
	 * @param string  $browser "Chrome on macOS".
	 * @return array{to: string, subject: string, html: string, text: string}
	 */
	public function build( WP_User $user, string $link, int $expires, string $browser ): array {
		$switched = switch_to_user_locale( $user->ID );
		$site     = AuthEmail::site_name();

		$email = AuthEmail::build(
			$user->user_email,
			/* translators: %s: site name. */
			sprintf( __( 'Your sign-in link for %s', 'editorialorbit' ), $site ),
			/* translators: %s: site name. */
			sprintf( __( 'Sign in to %s', 'editorialorbit' ), $site ),
			array(
				/* translators: %s: email address. */
				sprintf( __( 'Use this button to sign in as %s. No password needed.', 'editorialorbit' ), $user->user_email ),
			),
			/* translators: %s: site name. */
			sprintf( __( 'Sign in to %s', 'editorialorbit' ), $site ),
			$link,
			array(
				/* translators: %s: time, e.g. "3:45 pm". */
				sprintf( __( 'The link works once and stops working at %s.', 'editorialorbit' ), wp_date( (string) get_option( 'time_format' ), $expires ) ),
				/* translators: %s: browser and system, e.g. "Chrome on macOS". */
				sprintf( __( 'Asked from %s.', 'editorialorbit' ), $browser ),
			),
			array(
				/* translators: %s: time, e.g. "3:45 pm". */
				'preheader' => sprintf( __( 'One click signs you in. The link stops working at %s.', 'editorialorbit' ), wp_date( (string) get_option( 'time_format' ), $expires ) ),
				'eyebrow'   => array(
					'text' => __( 'Sign-in link', 'editorialorbit' ),
					'tone' => 'neutral',
				),
				'callout'   => array(
					'title' => __( 'Didn\'t ask for this?', 'editorialorbit' ),
					'text'  => __( 'Ignore this email. Nobody can sign in without the link, and it stops working on its own.', 'editorialorbit' ),
				),
				/* translators: %s: site name. */
				'reason'    => sprintf( __( 'You get this email because someone asked for a sign-in link for this address on %s.', 'editorialorbit' ), $site ),
			)
		);

		if ( $switched ) {
			restore_previous_locale();
		}

		return $email;
	}

	/**
	 * Send it.
	 *
	 * @param WP_User $user    Recipient.
	 * @param string  $link    The link.
	 * @param int     $expires Unix time it stops working.
	 * @param string  $browser "Chrome on macOS".
	 */
	public function send( WP_User $user, string $link, int $expires, string $browser ): bool {
		return AuthEmail::send( $this->build( $user, $link, $expires, $browser ) );
	}
}
