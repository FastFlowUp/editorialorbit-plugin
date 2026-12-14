<?php
/**
 * Building a peer's REST URL from its REST root and a route.
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Each side tells the other its REST root (`rest_url()`): `https://lumen.com/wp-json/`, or
 * `https://lumen.com/?rest_route=/` on a site with plain permalinks. Signing uses the route
 * (`/editorialorbit/v1/connector/health`), never the URL, so both forms sign the same.
 */
final class Endpoint {

	public const NAMESPACE_V1 = '/editorialorbit/v1';

	/**
	 * Routes on the main site (connector-protocol.md §5, "Master-side receiving routes").
	 */
	public const MASTER_PAIR_COMPLETE = '/editorialorbit/v1/connector/v1/pair/complete';
	public const MASTER_REVOKE        = '/editorialorbit/v1/connector/v1/revoke';
	public const MASTER_WEBHOOKS      = '/editorialorbit/v1/connector/v1/webhooks';

	/**
	 * Full URL of a route.
	 *
	 * @param string       $api_root REST root.
	 * @param string       $route    Route starting with `/`.
	 * @param array<mixed> $query    Query parameters.
	 */
	public static function url( string $api_root, string $route, array $query = array() ): string {
		if ( str_contains( $api_root, 'rest_route=' ) ) {
			$base  = (string) preg_replace( '/([?&])rest_route=[^&]*/', '$1', $api_root );
			$base  = rtrim( $base, '?&' );
			$query = array( 'rest_route' => $route ) + $query;

			return $base . ( str_contains( $base, '?' ) ? '&' : '?' ) . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		}

		$url = rtrim( $api_root, '/' ) . $route;

		return array() === $query ? $url : $url . '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
	}
}
