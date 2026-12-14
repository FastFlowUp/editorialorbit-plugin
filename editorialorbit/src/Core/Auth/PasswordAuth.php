<?php
/**
 * `authenticate` checks around core's password check (auth.md §2 and §15, EO-AUTH-002).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Auth;

use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * - Priority 25: when no account matches, check the password against a stored dummy hash, so
 *   "unknown user" takes as long as "wrong password" (no timing oracle, TC-AUTH-002d).
 * - Priority 30: the `eorb_auth_allow_sign_in` filter may refuse a right password with a reason.
 *   (`PasswordPolicy` joins this slot when Email and password can be turned off, M5.)
 */
final class PasswordAuth {

	/**
	 * Transient holding the dummy hash, made with this site's hashing.
	 */
	private const DUMMY_HASH_KEY = 'eorb_auth_dummy_hash';

	/**
	 * Hook `authenticate`.
	 */
	public function register(): void {
		add_filter( 'authenticate', array( $this, 'equalise_timing' ), 25, 3 );
		add_filter( 'authenticate', array( $this, 'allow_sign_in' ), 30, 3 );
	}

	/**
	 * Run one password hash check when the account doesn't exist.
	 *
	 * @param mixed $user     Result so far.
	 * @param mixed $username What was typed.
	 * @param mixed $password Password typed.
	 * @return mixed
	 */
	public function equalise_timing( $user, $username = '', $password = '' ) {
		if ( ! $user instanceof WP_Error || ! is_string( $password ) || '' === $password ) {
			return $user;
		}

		if ( ! in_array( $user->get_error_code(), array( 'invalid_username', 'invalid_email' ), true ) ) {
			return $user;
		}

		wp_check_password( $password, self::dummy_hash() );

		return $user;
	}

	/**
	 * Extra checks before the session is created (`eorb_auth_allow_sign_in`, auth.md §14).
	 *
	 * @param mixed $user     Result so far.
	 * @param mixed $username What was typed.
	 * @param mixed $password Password typed.
	 * @return mixed
	 */
	public function allow_sign_in( $user, $username = '', $password = '' ) {
		unset( $username, $password );

		if ( ! $user instanceof WP_User ) {
			return $user;
		}

		/**
		 * Filters whether a person may sign in (auth.md §14).
		 *
		 * @param true|WP_Error $allow  `true`, or an error with a reason code to refuse.
		 * @param WP_User       $user   Who is signing in.
		 * @param string        $method `password`, `google`, `microsoft`, `link`, `sso` or `emergency`.
		 */
		$allow = apply_filters( 'eorb_auth_allow_sign_in', true, $user, 'password' );

		return $allow instanceof WP_Error ? $allow : $user;
	}

	/**
	 * A hash of a random value in this site's format, made once and kept for a week.
	 */
	private static function dummy_hash(): string {
		$hash = get_transient( self::DUMMY_HASH_KEY );

		if ( ! is_string( $hash ) || '' === $hash ) {
			$hash = wp_hash_password( wp_generate_password( 32, true, true ) );
			set_transient( self::DUMMY_HASH_KEY, $hash, WEEK_IN_SECONDS );
		}

		return $hash;
	}
}
