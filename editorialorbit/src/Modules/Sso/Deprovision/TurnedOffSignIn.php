<?php
/**
 * Refuses password sign-in for people whose access is turned off (EO-SSO-013).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Deprovision;

use EditorialOrbit\Modules\Sso\Login\LoginErrors;
use EditorialOrbit\Modules\Sso\Login\SignInFinisher;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * `authenticate` at priority 40 (after core checked the password): a turned-off person gets
 * "Your account has been turned off." on wp-login.php, XML-RPC and REST Basic alike.
 */
final class TurnedOffSignIn {

	/**
	 * Hook.
	 */
	public static function register(): void {
		add_filter( 'authenticate', array( self::class, 'authenticate' ), 40, 1 );
	}

	/**
	 * `authenticate`.
	 *
	 * @param mixed $user User, WP_Error or null.
	 * @return mixed
	 */
	public static function authenticate( $user ) {
		if ( $user instanceof WP_User && SignInFinisher::is_turned_off( $user->ID ) ) {
			return new WP_Error( 'eorb_sso_account_turned_off', LoginErrors::message( 'account_turned_off' ) );
		}

		return $user;
	}
}
