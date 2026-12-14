<?php
/**
 * Fixed failure reasons and their plain-language messages (SCR-SSO-03, EO-SSO-014).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Login;

defined( 'ABSPATH' ) || exit;

/**
 * The login page receives only `eorb_sso_error={ref}`; the reason sits in a 10-minute
 * transient keyed by the reference, so nobody can make the page show an arbitrary message.
 */
final class LoginErrors {

	/**
	 * Every reason code.
	 */
	public const REASONS = array(
		'signature_invalid',
		'certificate_expired',
		'response_expired',
		'replayed',
		'audience_mismatch',
		'no_account',
		'account_turned_off',
		'domain_not_allowed',
		'email_not_verified',
		'email_in_use',
		'state_mismatch',
		'idp_error',
		'password_blocked',
	);

	private const TRANSIENT = 'eorb_sso_err_';

	/**
	 * The message for a reason.
	 *
	 * @param string $reason       Reason code.
	 * @param string $button_label Button words for `password_blocked`.
	 */
	public static function message( string $reason, string $button_label = '' ): string {
		switch ( $reason ) {
			case 'no_account':
				return __( 'Your account isn\'t set up for this site yet. Ask your IT team to give you access.', 'editorialorbit' );
			case 'account_turned_off':
				return __( 'Your account has been turned off. Ask your IT team if you think this is wrong.', 'editorialorbit' );
			case 'domain_not_allowed':
				return __( 'This site doesn\'t accept sign-ins from your email address. Ask your IT team.', 'editorialorbit' );
			case 'email_not_verified':
				return __( 'Your email address isn\'t verified with your sign-in provider.', 'editorialorbit' );
			case 'email_in_use':
				return __( 'There\'s already an account with this email. Ask an administrator to link it.', 'editorialorbit' );
			case 'password_blocked':
				if ( '' === $button_label ) {
					return __( 'This site uses single sign-on. Use the single sign-on button.', 'editorialorbit' );
				}
				/* translators: %s: button words, e.g. "Sign in with Lumen SSO". */
				return sprintf( __( 'This site uses single sign-on. Use the %s button.', 'editorialorbit' ), $button_label );
			default:
				return __( 'We couldn\'t sign you in. Try again, and if it keeps happening, send your IT team the code below.', 'editorialorbit' );
		}
	}

	/**
	 * Remember a failure for the login page and return its URL.
	 *
	 * @param string $reason Reason code.
	 * @param string $ref    Reference code.
	 */
	public static function login_url( string $reason, string $ref ): string {
		set_transient( self::TRANSIENT . $ref, in_array( $reason, self::REASONS, true ) ? $reason : 'idp_error', 10 * MINUTE_IN_SECONDS );

		return add_query_arg( 'eorb_sso_error', rawurlencode( $ref ), wp_login_url() );
	}

	/**
	 * The reason stored for a reference, or null.
	 *
	 * @param string $ref Reference code.
	 */
	public static function reason_for( string $ref ): ?string {
		if ( 1 !== preg_match( '/^SSO-[A-F0-9]{8}$/', $ref ) ) {
			return null;
		}
		$reason = get_transient( self::TRANSIENT . $ref );

		return is_string( $reason ) ? $reason : null;
	}
}
