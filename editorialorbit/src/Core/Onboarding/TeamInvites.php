<?php
/**
 * The wizard's "Invite your team" step (R258, SCR-CORE-01): add people by email with a role
 * and send each one an invite.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Onboarding;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Works like Users › Add New with "Send the new user an email": each person gets a WordPress
 * account with the chosen role, then `wp_new_user_notification()` sends the email. With the
 * Sign-in module on, that email is the EditorialOrbit invite (a 7-day link, R116; InviteFlow
 * answers `wp_new_user_notification_email`), otherwise it is WordPress's own. Every row is
 * checked before anyone is added, so a bad row never leaves half a batch behind.
 */
final class TeamInvites {

	/**
	 * Most people in one request.
	 */
	public const MAX = 20;

	/**
	 * Check the rows.
	 *
	 * @param mixed $rows `[{email, role}]` from the request.
	 * @return array{0: list<array{email: string, role: string}>, 1: array<string, string>} Clean rows and `field => message` problems.
	 */
	public function check( $rows ): array {
		$errors = array();
		$clean  = array();

		if ( ! is_array( $rows ) || array() === $rows ) {
			return array( array(), array( 'invites' => __( 'Add at least one email address.', 'editorialorbit' ) ) );
		}
		if ( count( $rows ) > self::MAX ) {
			return array( array(), array( 'invites' => __( 'Invite at most 20 people at a time.', 'editorialorbit' ) ) );
		}

		$roles = self::roles();
		$seen  = array();

		foreach ( array_values( $rows ) as $index => $row ) {
			$row   = is_array( $row ) ? $row : array();
			$email = isset( $row['email'] ) && is_string( $row['email'] ) ? sanitize_email( trim( $row['email'] ) ) : '';
			$role  = isset( $row['role'] ) && is_string( $row['role'] ) ? $row['role'] : '';

			if ( '' === $email || ! is_email( $email ) ) {
				$errors[ "invites.$index.email" ] = __( 'Enter an email address, for example name@example.com.', 'editorialorbit' );
			} elseif ( isset( $seen[ strtolower( $email ) ] ) ) {
				$errors[ "invites.$index.email" ] = __( 'This email is already in the list.', 'editorialorbit' );
			} elseif ( false !== email_exists( $email ) ) {
				$errors[ "invites.$index.email" ] = __( 'Someone with this email already has an account.', 'editorialorbit' );
			}
			$seen[ strtolower( $email ) ] = true;

			if ( ! isset( $roles[ $role ] ) ) {
				$errors[ "invites.$index.role" ] = __( 'Choose a role.', 'editorialorbit' );
			}

			$clean[] = array(
				'email' => $email,
				'role'  => $role,
			);
		}

		return array( $clean, $errors );
	}

	/**
	 * Add each person and send their invite.
	 *
	 * @param list<array{email: string, role: string}> $rows       Rows from check(), without problems.
	 * @param int                                      $inviter_id Who invites them.
	 * @return list<array{email: string, role: string, user_id: int, error: string|null}>
	 */
	public function invite( array $rows, int $inviter_id ): array {
		$results = array();
		$roles   = self::roles();

		foreach ( $rows as $row ) {
			if ( ! isset( $roles[ $row['role'] ] ) ) {
				$results[] = array(
					'email'   => $row['email'],
					'role'    => $row['role'],
					'user_id' => 0,
					'error'   => __( 'Choose a role.', 'editorialorbit' ),
				);
				continue; // Never a role the inviter can't give (Users › Add New has the same list).
			}
			$user_id = wp_insert_user(
				array(
					'user_login' => self::login_for( $row['email'] ),
					'user_email' => $row['email'],
					'user_pass'  => wp_generate_password( 32, true, true ),
					'role'       => $row['role'],
				)
			);

			if ( $user_id instanceof WP_Error ) {
				$results[] = array(
					'email'   => $row['email'],
					'role'    => $row['role'],
					'user_id' => 0,
					'error'   => $user_id->get_error_message(),
				);
				continue;
			}

			update_user_meta( $user_id, OnboardingService::INVITED_META, $inviter_id );
			wp_new_user_notification( $user_id, null, 'user' );

			$results[] = array(
				'email'   => $row['email'],
				'role'    => $row['role'],
				'user_id' => (int) $user_id,
				'error'   => null,
			);
		}

		return $results;
	}

	/**
	 * Roles the current person may give, by key (as Users › Add New offers them).
	 *
	 * @return array<string, string> Role => translated name.
	 */
	public static function roles(): array {
		if ( ! function_exists( 'get_editable_roles' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}

		$out = array();
		foreach ( get_editable_roles() as $role => $details ) {
			$out[ (string) $role ] = translate_user_role( (string) ( $details['name'] ?? $role ) );
		}

		return $out;
	}

	/**
	 * A free user name from an email address: the part before @, then -2, -3 and so on.
	 *
	 * @param string $email Email address.
	 */
	private static function login_for( string $email ): string {
		$base = sanitize_user( (string) strstr( $email, '@', true ), true );
		$base = '' === $base ? 'user' : substr( $base, 0, 50 );

		$login = $base;
		$n     = 2;
		while ( false !== username_exists( $login ) ) {
			$login = $base . '-' . $n;
			++$n;
		}

		return $login;
	}
}
