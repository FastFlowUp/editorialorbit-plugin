<?php
/**
 * When Email and password is off (auth.md §2 rows `login_form` 30 and `authenticate` 30).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Password;

use EditorialOrbit\Core\Auth\AuthSettings;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * - `eorb_auth_allow_sign_in` (from `authenticate` 30): password sign-in is refused with
 *   `eorb_method_off` for everyone except the emergency admin (EO-AUTH-002, EO-AUTH-009).
 * - The card hides the password fields (`eo-login--no-password`) unless `?eorb_emergency=1`, which
 *   shows the emergency form with its warning.
 */
class PasswordPolicy {

	/**
	 * Query argument of the emergency form.
	 */
	public const EMERGENCY_PARAM = 'eorb_emergency';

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
	 * Hook WordPress.
	 */
	public function register(): void {
		add_filter( 'eorb_auth_allow_sign_in', array( $this, 'allow' ), 10, 3 );
		add_filter( 'login_body_class', array( $this, 'body_class' ), 20 );
		add_action( 'login_form', array( $this, 'emergency_fields' ), 30 );
		add_filter( 'eorb_auth_methods', array( $this, 'methods' ), 30 );
	}

	/**
	 * Whether this request asked for the emergency form.
	 */
	public static function emergency_requested(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification -- display switch; the password check is core's.
		return isset( $_REQUEST[ self::EMERGENCY_PARAM ] ) && '1' === $_REQUEST[ self::EMERGENCY_PARAM ];
	}

	/**
	 * `eorb_auth_allow_sign_in`: password only for the emergency admin while the method is off.
	 *
	 * @param mixed $allow  Earlier answer.
	 * @param mixed $user   The person.
	 * @param mixed $method Method.
	 * @return mixed
	 */
	public function allow( $allow, $user = null, $method = 'password' ) {
		if ( true !== $allow || 'password' !== $method || ! $user instanceof WP_User || $this->settings->password_on() ) {
			return $allow;
		}
		if ( $this->settings->emergency_admin_id() === $user->ID ) {
			return $allow;
		}

		return new WP_Error( 'eorb_method_off', __( 'This site doesn\'t use passwords. Choose another way to sign in.', 'editorialorbit' ) );
	}

	/**
	 * `login_body_class`: hide the password fields when the method is off.
	 *
	 * @param mixed $classes Classes.
	 * @return mixed
	 */
	public function body_class( $classes ) {
		if ( ! is_array( $classes ) || $this->settings->password_on() ) {
			return $classes;
		}
		$classes[] = self::emergency_requested() ? 'eo-login--emergency' : 'eo-login--no-password';

		return $classes;
	}

	/**
	 * `login_form` (30): keep `eorb_emergency=1` through a failed attempt.
	 */
	public function emergency_fields(): void {
		if ( ! $this->settings->password_on() && self::emergency_requested() ) {
			echo '<input type="hidden" name="' . esc_attr( self::EMERGENCY_PARAM ) . '" value="1" />';
		}
	}

	/**
	 * `eorb_auth_methods`: no `password` on the card while it's off (except the emergency form).
	 *
	 * @param mixed $methods Methods.
	 * @return mixed
	 */
	public function methods( $methods ) {
		if ( ! is_array( $methods ) || $this->settings->password_on() || self::emergency_requested() ) {
			return $methods;
		}

		return array_values( array_diff( $methods, array( 'password' ) ) );
	}
}
