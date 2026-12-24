<?php
/**
 * Short account emails for the M5 ways to sign in (auth.md §10 notification keys).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Mail;

use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * "Google is now a way to sign in", two-step turned off or reset, emergency sign-in. Each email
 * uses the EditorialOrbit template, the person's language and `wp_login_url()` links.
 */
final class AccountNotice {

	/**
	 * Send one notice to a person.
	 *
	 * @param WP_User  $user    Recipient.
	 * @param string   $subject Subject (also the heading).
	 * @param string[] $lines   Paragraphs.
	 * @param string   $button  Button label, or ''.
	 * @param string   $link    Button address.
	 * @param string   $wasnt   What to do if it wasn't them ("Wasn't you?" callout), or ''.
	 */
	public static function send( WP_User $user, string $subject, array $lines, string $button = '', string $link = '', string $wasnt = '' ): bool {
		if ( '' === (string) $user->user_email ) {
			return false;
		}

		return AuthEmail::send(
			AuthEmail::build(
				$user->user_email,
				$subject,
				$subject,
				$lines,
				$button,
				$link,
				array(),
				array_merge(
					array(
						'eyebrow' => array(
							'text' => __( 'Security notice', 'editorialorbit' ),
							'tone' => 'warning',
						),
						'facts'   => array(
							array(
								'label' => __( 'Account', 'editorialorbit' ),
								'value' => (string) $user->user_email,
							),
							array(
								'label' => __( 'When', 'editorialorbit' ),
								'value' => (string) wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ) ),
							),
						),
					),
					'' !== $wasnt ? array(
						'callout' => array(
							'title' => __( 'Wasn\'t you?', 'editorialorbit' ),
							'text'  => $wasnt,
						),
					) : array()
				)
			)
		);
	}

	/**
	 * Run a builder in the person's language.
	 *
	 * @param WP_User  $user  The person.
	 * @param callable $build `fn(): bool`.
	 */
	public static function in_locale( WP_User $user, callable $build ): bool {
		$switched = switch_to_user_locale( $user->ID );
		$result   = (bool) $build();
		if ( $switched ) {
			restore_previous_locale();
		}

		return $result;
	}

	/**
	 * A provider became a way to sign in (`auth_new_sign_in_method`, EO-AUTH-013).
	 *
	 * @param WP_User $user     The person.
	 * @param string  $provider `Google` or `Microsoft`.
	 */
	public static function new_method( WP_User $user, string $provider ): bool {
		return self::in_locale(
			$user,
			static function () use ( $user, $provider ): bool {
				$site = AuthEmail::site_name();

				return self::send(
					$user,
					/* translators: 1: Google or Microsoft, 2: site name. */
					sprintf( __( '%1$s is now a way to sign in to %2$s', 'editorialorbit' ), $provider, $site ),
					array(
						/* translators: 1: Google or Microsoft, 2: site name. */
						sprintf( __( 'You can now sign in to your %2$s account with %1$s.', 'editorialorbit' ), $provider, $site ),
					),
					__( 'Change your password', 'editorialorbit' ),
					wp_lostpassword_url(),
					__( 'Change your password now and tell your administrator.', 'editorialorbit' )
				);
			}
		);
	}

	/**
	 * Two-step verification was turned off or reset (`auth_two_step_reset`).
	 *
	 * @param WP_User      $user The person.
	 * @param WP_User|null $by   The administrator who reset it, or null when the person turned it off.
	 */
	public static function two_step_off( WP_User $user, ?WP_User $by ): bool {
		return self::in_locale(
			$user,
			static function () use ( $user, $by ): bool {
				$site  = AuthEmail::site_name();
				$lines = array();
				if ( null === $by ) {
					$lines[] = __( 'Your authenticator app, backup codes and remembered devices no longer work for this account.', 'editorialorbit' );
				} else {
					/* translators: %s: administrator's name. */
					$lines[] = sprintf( __( '%s reset it, so your authenticator app, backup codes and remembered devices no longer work. You were signed out everywhere.', 'editorialorbit' ), $by->display_name );
					$lines[] = __( 'Set it up again from your profile after you sign in.', 'editorialorbit' );
				}

				return self::send(
					$user,
					/* translators: %s: site name. */
					sprintf( __( 'Two-step verification is off for your %s account', 'editorialorbit' ), $site ),
					$lines,
					__( 'Sign in', 'editorialorbit' ),
					wp_login_url(),
					__( 'If you didn\'t expect this, change your password and tell your administrator.', 'editorialorbit' )
				);
			}
		);
	}
}
