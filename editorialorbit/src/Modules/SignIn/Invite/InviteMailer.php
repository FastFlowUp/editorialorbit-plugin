<?php
/**
 * The invite email (EO-AUTH-005).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Invite;

use EditorialOrbit\Modules\SignIn\Mail\AuthEmail;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * "{inviter} invited you to {site}": the role in words, one **Accept invite** button and
 * "This invite works for 7 days." Built in the invited person's language.
 *
 * @phpstan-import-type Email from AuthEmail
 */
final class InviteMailer {

	/**
	 * Build the invite email.
	 *
	 * @param WP_User      $user    The invited person.
	 * @param WP_User|null $inviter Who invited them.
	 * @param string       $link    The invite link.
	 * @return Email
	 */
	public function build( WP_User $user, ?WP_User $inviter, string $link ): array {
		$switched = switch_to_user_locale( $user->ID );
		$site     = AuthEmail::site_name();
		$role     = self::role_sentence( $user );

		if ( null !== $inviter ) {
			/* translators: 1: inviter's name, 2: site name. */
			$subject = sprintf( __( '%1$s invited you to %2$s', 'editorialorbit' ), $inviter->display_name, $site );
			/* translators: 1: inviter's name, 2: site name. */
			$lead = sprintf( __( '%1$s added you to %2$s.', 'editorialorbit' ), $inviter->display_name, $site );
		} else {
			/* translators: %s: site name. */
			$subject = sprintf( __( 'You\'re invited to %s', 'editorialorbit' ), $site );
			/* translators: %s: site name. */
			$lead = sprintf( __( 'You were added to %s.', 'editorialorbit' ), $site );
		}

		$lines = array( $lead );
		if ( '' !== $role ) {
			$lines[] = $role;
		}
		/* translators: %s: email address. */
		$lines[] = sprintf( __( 'You\'ll sign in as %s.', 'editorialorbit' ), $user->user_email );

		$email = AuthEmail::build(
			$user->user_email,
			$subject,
			$subject,
			$lines,
			__( 'Accept invite', 'editorialorbit' ),
			$link,
			array(
				__( 'This invite works for 7 days.', 'editorialorbit' ),
				__( 'If you weren\'t expecting it, you can ignore this email.', 'editorialorbit' ),
			),
			array(
				'eyebrow' => array(
					'text' => __( 'Invitation', 'editorialorbit' ),
					'tone' => 'accent',
				),
			)
		);

		if ( $switched ) {
			restore_previous_locale();
		}

		return $email;
	}

	/**
	 * One sentence for what the person's role does (SCR-AUTH-04), or ''.
	 *
	 * @param WP_User $user The person.
	 */
	public static function role_sentence( WP_User $user ): string {
		$roles = array_values( (array) $user->roles );
		$role  = isset( $roles[0] ) ? (string) $roles[0] : '';

		switch ( $role ) {
			case 'administrator':
				/* translators: %s: site name. */
				return sprintf( __( 'You\'ll manage %s.', 'editorialorbit' ), AuthEmail::site_name() );
			case 'editor':
				return __( 'You\'ll plan, edit and publish.', 'editorialorbit' );
			case 'eorb_approver':
				return __( 'You\'ll review and approve posts.', 'editorialorbit' );
			case 'author':
				return __( 'You\'ll write and submit posts for review.', 'editorialorbit' );
			case 'contributor':
				return __( 'You\'ll write drafts.', 'editorialorbit' );
			default:
				return '';
		}
	}
}
