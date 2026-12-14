<?php
/**
 * Creates WordPress accounts on first sign-in or from SCIM, and keeps profiles up to date.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Identity;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Logins come from the email's local part with a number added on a clash (`maya.chen2`), never
 * the full email (EO-SSO-005). Passwords are random and never shown: the account signs in
 * through the provider.
 */
class UserProvisioner {

	/**
	 * A free login for an email.
	 *
	 * @param string $email Email.
	 */
	public function login_for( string $email ): string {
		$local = strtolower( (string) strstr( $email, '@', true ) );
		$base  = sanitize_user( '' !== $local ? $local : 'user', true );
		$base  = '' !== $base ? substr( $base, 0, 50 ) : 'user';
		$login = $base;
		$n     = 1;
		while ( false !== username_exists( $login ) ) {
			$login = $base . $n;
			++$n;
		}

		return $login;
	}

	/**
	 * Create a user.
	 *
	 * @param Attributes $attributes Attributes (email required).
	 * @param string     $role       Role ('' = none).
	 * @throws RuntimeException When WordPress refuses the user.
	 */
	public function create( Attributes $attributes, string $role ): int {
		$id = wp_insert_user(
			array(
				'user_login'   => $this->login_for( $attributes->email ),
				'user_email'   => $attributes->email,
				'user_pass'    => wp_generate_password( 64, true, true ),
				'first_name'   => $attributes->first_name,
				'last_name'    => $attributes->last_name,
				'display_name' => $attributes->name(),
				'nickname'     => $attributes->name(),
				'role'         => $role,
			)
		);
		if ( is_wp_error( $id ) ) {
			throw new RuntimeException( esc_html( (string) $id->get_error_code() ) );
		}

		return (int) $id;
	}

	/**
	 * Bring a profile in line with the provider. An email that belongs to another user is
	 * skipped and reported in `clash`.
	 *
	 * @param int        $user_id    User.
	 * @param Attributes $attributes Attributes.
	 * @return array{changed: list<string>, clash: bool}
	 */
	public function update_profile( int $user_id, Attributes $attributes ): array {
		$user = get_userdata( $user_id );
		if ( false === $user ) {
			return array(
				'changed' => array(),
				'clash'   => false,
			);
		}

		$data    = array( 'ID' => $user_id );
		$changed = array();
		$clash   = false;
		foreach ( array(
			'first_name'   => $attributes->first_name,
			'last_name'    => $attributes->last_name,
			'display_name' => '' !== $attributes->display_name ? $attributes->display_name : '',
		) as $field => $value ) {
			if ( '' !== $value && (string) $user->get( $field ) !== $value ) {
				$data[ $field ] = $value;
				$changed[]      = $field;
			}
		}

		if ( '' !== $attributes->email && strtolower( (string) $user->user_email ) !== $attributes->email ) {
			$owner = email_exists( $attributes->email );
			if ( false !== $owner && (int) $owner !== $user_id ) {
				$clash = true;
			} else {
				$data['user_email'] = $attributes->email;
				$changed[]          = 'email';
			}
		}

		if ( array() !== $changed ) {
			// Profile updates from the provider don't send "your email changed" mails.
			add_filter( 'send_email_change_email', '__return_false', 99 );
			wp_update_user( $data );
			remove_filter( 'send_email_change_email', '__return_false', 99 );
		}

		return array(
			'changed' => $changed,
			'clash'   => $clash,
		);
	}
}
