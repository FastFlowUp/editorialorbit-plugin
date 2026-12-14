<?php
/**
 * Ends a sign-in request after a redirect or a printed page.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Support;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are fixed codes or go out as JSON; the pages escape what they show.

/**
 * `exit` in a real request; tests return false from `eorb_auth_halt` and catch {@see Halted}.
 */
final class Halt {

	/**
	 * Redirect (same-site or allowed hosts only) and stop.
	 *
	 * @param string $url Where to.
	 * @throws Halted In tests.
	 */
	public static function redirect( string $url ): void {
		wp_safe_redirect( $url );
		self::now( $url );
	}

	/**
	 * Redirect to a provider (an address outside the site) and stop.
	 *
	 * @param string $url Where to.
	 * @throws Halted In tests.
	 */
	public static function redirect_external( string $url ): void {
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the provider's authorize address, built from its discovery document.
		self::now( $url );
	}

	/**
	 * Stop.
	 *
	 * @param string $where Redirect target, or '' after a page.
	 * @throws Halted In tests.
	 */
	public static function now( string $where = '' ): void {
		/**
		 * Whether to `exit` after a sign-in step (tests turn it off).
		 *
		 * @param bool $halt Exit.
		 */
		if ( apply_filters( 'eorb_auth_halt', true ) ) {
			exit;
		}

		throw new Halted( $where );
	}
}
