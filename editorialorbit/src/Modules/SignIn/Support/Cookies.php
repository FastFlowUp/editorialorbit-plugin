<?php
/**
 * Small cookies for the sign-in steps (challenge, provider state binding, remembered device).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Support;

defined( 'ABSPATH' ) || exit;

/**
 * HttpOnly, Secure on HTTPS (also behind a proxy that ends TLS, R725), with a SameSite value. Also updates `$_COOKIE`, so the same request
 * (and tests) read what was set. `eorb_auth_send_cookies` returning false stops the header (tests).
 */
final class Cookies {

	/**
	 * Cookies set in this request: name => value ('' when cleared). For tests.
	 *
	 * @var array<string, string>
	 */
	public static array $sent = array();

	/**
	 * Set a cookie.
	 *
	 * @param string $name      Name.
	 * @param string $value     Value.
	 * @param int    $expires   Unix time, or 0 for a browser-session cookie.
	 * @param string $same_site `Lax` or `Strict`.
	 * @phpstan-param 'Lax'|'Strict' $same_site
	 */
	public static function set( string $name, string $value, int $expires, string $same_site = 'Lax' ): void {
		$_COOKIE[ $name ]    = $value;
		self::$sent[ $name ] = $value;

		/**
		 * Whether to send EditorialOrbit's sign-in cookies (tests turn it off).
		 *
		 * @param bool $send Send.
		 */
		if ( ! apply_filters( 'eorb_auth_send_cookies', true ) || headers_sent() ) {
			return;
		}

		setcookie(
			$name,
			$value,
			array(
				'expires'  => $expires,
				'path'     => self::path( 'COOKIEPATH' ),
				'domain'   => defined( 'COOKIE_DOMAIN' ) && is_string( COOKIE_DOMAIN ) ? COOKIE_DOMAIN : '',
				'secure'   => self::secure(),
				'httponly' => true,
				'samesite' => $same_site,
			)
		);
		if ( self::path( 'SITECOOKIEPATH' ) !== self::path( 'COOKIEPATH' ) ) {
			setcookie(
				$name,
				$value,
				array(
					'expires'  => $expires,
					'path'     => self::path( 'SITECOOKIEPATH' ),
					'domain'   => defined( 'COOKIE_DOMAIN' ) && is_string( COOKIE_DOMAIN ) ? COOKIE_DOMAIN : '',
					'secure'   => self::secure(),
					'httponly' => true,
					'samesite' => $same_site,
				)
			);
		}
	}

	/**
	 * Secure when this request is HTTPS or the site's address is: behind a proxy that ends TLS,
	 * `is_ssl()` can be false although the browser is on HTTPS (R725).
	 */
	public static function secure(): bool {
		return is_ssl() || 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME );
	}

	/**
	 * A cookie path constant, or `/`.
	 *
	 * @param string $name Constant name.
	 */
	private static function path( string $name ): string {
		$value = defined( $name ) ? constant( $name ) : '';

		return is_string( $value ) && '' !== $value ? $value : '/';
	}

	/**
	 * Remove a cookie.
	 *
	 * @param string $name Name.
	 */
	public static function clear( string $name ): void {
		self::set( $name, '', time() - YEAR_IN_SECONDS );
		unset( $_COOKIE[ $name ] );
	}

	/**
	 * A cookie's value, or ''.
	 *
	 * @param string $name Name.
	 */
	public static function get( string $name ): string {
		return isset( $_COOKIE[ $name ] ) && is_string( $_COOKIE[ $name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) : '';
	}
}
