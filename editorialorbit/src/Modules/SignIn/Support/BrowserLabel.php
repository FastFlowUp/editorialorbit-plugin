<?php
/**
 * "Chrome on macOS" from a user agent (auth.md §4: no IP lookup service is called).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Browser family and operating system only; nothing more precise is read or stored.
 */
final class BrowserLabel {

	/**
	 * The label for a user agent, e.g. "Chrome on macOS"; "a browser" when unknown.
	 *
	 * @param string|null $agent User agent, or null for this request's.
	 */
	public static function from( ?string $agent = null ): string {
		if ( null === $agent ) {
			$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) && is_string( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		}

		$browser = self::browser( $agent );
		$system  = self::system( $agent );

		if ( '' === $browser && '' === $system ) {
			return __( 'a browser', 'editorialorbit' );
		}
		if ( '' === $system ) {
			return $browser;
		}
		if ( '' === $browser ) {
			/* translators: %s: operating system, e.g. "macOS". */
			return sprintf( __( 'a browser on %s', 'editorialorbit' ), $system );
		}

		/* translators: 1: browser, e.g. "Chrome", 2: operating system, e.g. "macOS". */
		return sprintf( __( '%1$s on %2$s', 'editorialorbit' ), $browser, $system );
	}

	/**
	 * Browser family.
	 *
	 * @param string $agent User agent.
	 */
	private static function browser( string $agent ): string {
		$checks = array(
			'Edg/'     => 'Edge',
			'OPR/'     => 'Opera',
			'Firefox/' => 'Firefox',
			'Chrome/'  => 'Chrome',
			'CriOS/'   => 'Chrome',
			'Safari/'  => 'Safari',
		);
		foreach ( $checks as $needle => $name ) {
			if ( str_contains( $agent, $needle ) ) {
				return $name;
			}
		}

		return '';
	}

	/**
	 * Operating system.
	 *
	 * @param string $agent User agent.
	 */
	private static function system( string $agent ): string {
		$checks = array(
			'iPhone'    => 'iPhone',
			'iPad'      => 'iPad',
			'Android'   => 'Android',
			'Mac OS X'  => 'macOS',
			'Macintosh' => 'macOS',
			'Windows'   => 'Windows',
			'CrOS'      => 'ChromeOS',
			'Linux'     => 'Linux',
		);
		foreach ( $checks as $needle => $name ) {
			if ( str_contains( $agent, $needle ) ) {
				return $name;
			}
		}

		return '';
	}
}
