<?php
/**
 * How long a "Keep me signed in" session lasts (auth.md §2, EO-AUTH-002).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Login;

use EditorialOrbit\Core\Auth\AuthSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Ticked: `keep_signed_in_days` × one day (1–90, default 14). Unticked: core's session cookie,
 * which ends with the browser and lasts at most 2 days.
 */
final class KeepSignedIn {

	/**
	 * Settings.
	 *
	 * @var AuthSettings
	 */
	private AuthSettings $settings;

	/**
	 * Build it.
	 *
	 * @param AuthSettings $settings Settings.
	 */
	public function __construct( AuthSettings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Hook the cookie length.
	 */
	public function register(): void {
		add_filter( 'auth_cookie_expiration', array( $this, 'expiration' ), 10, 3 );
	}

	/**
	 * `auth_cookie_expiration`.
	 *
	 * @param mixed $length   Core's length in seconds.
	 * @param mixed $user_id  The user.
	 * @param mixed $remember Whether Keep me signed in was ticked.
	 * @return mixed
	 */
	public function expiration( $length, $user_id = 0, $remember = false ) {
		unset( $user_id );

		if ( ! $remember ) {
			return $length;
		}

		return $this->settings->keep_signed_in_days() * DAY_IN_SECONDS;
	}
}
