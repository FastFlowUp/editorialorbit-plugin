<?php
/**
 * Ends every EditorialOrbit way to sign in in core's session (ADR-023).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Login;

use EditorialOrbit\Core\Auth\AuthEvents;
use EditorialOrbit\Modules\SignIn\Support\Halt;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * `wp_set_auth_cookie()`, `wp_login` (so other plugins and `auth.login` see every sign-in, with
 * `meta.method`), then `login_redirect` to `redirect_to` or Home.
 */
class SessionStarter {

	/**
	 * Activity log events.
	 *
	 * @var AuthEvents
	 */
	private AuthEvents $events;

	/**
	 * Build it.
	 *
	 * @param AuthEvents $events Activity log events.
	 */
	public function __construct( AuthEvents $events ) {
		$this->events = $events;
	}

	/**
	 * Sign in and redirect.
	 *
	 * @param WP_User $user        The person.
	 * @param string  $method      `password`, `google`, `microsoft`, `link`, `emergency`.
	 * @param bool    $remember    Keep me signed in.
	 * @param string  $redirect_to Requested address.
	 */
	public function start( WP_User $user, string $method, bool $remember, string $redirect_to ): void {
		wp_set_auth_cookie( $user->ID, $remember, is_ssl() );
		wp_set_current_user( $user->ID );

		$this->events->use_method( $method );
		do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.

		Halt::redirect( self::destination( $user, $redirect_to ) );
	}

	/**
	 * Where to go after sign-in: `login_redirect` over a checked `redirect_to`, else wp-admin.
	 *
	 * @param WP_User $user        The person.
	 * @param string  $redirect_to Requested address.
	 */
	public static function destination( WP_User $user, string $redirect_to ): string {
		$requested = '' === $redirect_to ? '' : wp_validate_redirect( $redirect_to, '' );
		$to        = apply_filters( 'login_redirect', '' === $requested ? admin_url() : $requested, $requested, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.

		return is_string( $to ) && '' !== $to ? $to : admin_url();
	}

	/**
	 * The sign-in page with a fixed message code (`?eorb_auth_msg=…`, LoginMessages).
	 *
	 * @param string $code      Message code.
	 * @param string $reference Reference code, or ''.
	 * @param string $provider  `google`, `microsoft` or ''.
	 * @param array  $extra     More query arguments.
	 * @phpstan-param array<string, string> $extra
	 */
	public static function login_url_with( string $code, string $reference = '', string $provider = '', array $extra = array() ): string {
		$args = array_merge( array( 'eorb_auth_msg' => $code ), $extra );
		if ( '' !== $reference ) {
			$args['ref'] = $reference;
		}
		if ( '' !== $provider ) {
			$args['provider'] = $provider;
		}

		return add_query_arg( array_map( 'rawurlencode', $args ), wp_login_url() );
	}
}
