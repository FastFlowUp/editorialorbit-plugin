<?php
/**
 * Tells php-saml which address a message arrived at.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Saml;

use EditorialOrbit\Vendor\OneLogin\Saml2\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * The php-saml library reads the current URL from `$_SERVER` for its Destination and Recipient checks. Behind
 * proxies or in tests that address isn't reliable, so each check runs with the library pointed
 * at the endpoint's own address (from `Endpoints`). Our own checks then compare Destination and
 * Recipient with the full address exactly.
 */
final class UrlContext {

	/**
	 * Run work with php-saml's current URL set to an address.
	 *
	 * @template T
	 * @param string        $url  The endpoint's address.
	 * @param callable(): T $work Work.
	 * @return T
	 */
	public static function run( string $url, callable $work ) {
		$parts = wp_parse_url( $url );
		$keys  = array( 'REQUEST_URI', 'QUERY_STRING', 'SCRIPT_NAME', 'PATH_INFO' );
		$saved = array();
		foreach ( $keys as $key ) {
			$saved[ $key ] = $_SERVER[ $key ] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- saved and restored as is.
		}

		$scheme = is_array( $parts ) && isset( $parts['scheme'] ) ? $parts['scheme'] : 'https';
		$host   = is_array( $parts ) && isset( $parts['host'] ) ? $parts['host'] : 'localhost';
		$port   = is_array( $parts ) && isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		$path   = is_array( $parts ) && isset( $parts['path'] ) ? $parts['path'] : '/';
		$query  = is_array( $parts ) && isset( $parts['query'] ) ? $parts['query'] : '';

		Utils::setBaseURL( $scheme . '://' . $host . $port . '/' );
		$_SERVER['REQUEST_URI']  = $path . ( '' !== $query ? '?' . $query : '' );
		$_SERVER['QUERY_STRING'] = $query;
		$_SERVER['SCRIPT_NAME']  = $path;
		unset( $_SERVER['PATH_INFO'] );

		try {
			return $work();
		} finally {
			Utils::setBaseURL( '' );
			foreach ( $saved as $key => $value ) {
				if ( null === $value ) {
					unset( $_SERVER[ $key ] );
				} else {
					$_SERVER[ $key ] = $value;
				}
			}
		}
	}
}
