<?php
/**
 * How redirect sources and request addresses are compared (EO-CORE-022, data-model.md "Redirects table").
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Redirects;

defined( 'ABSPATH' ) || exit;

/**
 * Pure string rules, no WordPress state, so they are unit tested on their own.
 *
 * A source is the part of an address after the host: `/old-post/?ref=mail`. It is compared
 * without case and percent-decoded; the query string's parameters are sorted. A redirect's
 * match key depends on its two switches: "ignore the query string" drops the query, and
 * "treat /a and /a/ the same" drops one trailing slash. The table stores the md5 of the
 * match key (`source_hash`), so a lookup is one indexed read of at most four hashes.
 */
final class SourcePath {

	/**
	 * Paths that never redirect and can't be a source (security.md §2; R906).
	 *
	 * @var list<string>
	 */
	public const BLOCKED_PREFIXES = array( '/wp-admin', '/wp-login.php', '/wp-json', '/xmlrpc.php', '/wp-cron.php', '/wp-includes', '/wp-content' );

	/**
	 * The longest source or target we keep, in characters.
	 */
	public const MAX_LENGTH = 2000;

	/**
	 * Split an address into its path and its query (without `?`); a full URL loses its scheme
	 * and host, a fragment is dropped, and a missing leading slash is added.
	 *
	 * @param string $address `/a/b?x=1`, `a/b`, or `https://host/a/b?x=1`.
	 * @return array{0: string, 1: string} Path and query.
	 */
	public static function split( string $address ): array {
		$address = trim( $address );
		if ( preg_match( '#^[a-z][a-z0-9+.-]*://[^/?\#]*#i', $address, $match ) ) {
			$address = (string) substr( $address, strlen( $match[0] ) );
		} elseif ( str_starts_with( $address, '//' ) ) {
			$address = (string) preg_replace( '#^//[^/?\#]*#', '', $address );
		}

		$hash = strpos( $address, '#' );
		if ( false !== $hash ) {
			$address = substr( $address, 0, $hash );
		}

		$query = '';
		$mark  = strpos( $address, '?' );
		if ( false !== $mark ) {
			$query   = substr( $address, $mark + 1 );
			$address = substr( $address, 0, $mark );
		}

		$path = '/' . ltrim( $address, '/' );
		$path = (string) preg_replace( '#/{2,}#', '/', $path );

		return array( $path, $query );
	}

	/**
	 * A path for comparing: percent-decoded, lower case, `/` first.
	 *
	 * @param string $path Path.
	 */
	public static function normalize_path( string $path ): string {
		$path = rawurldecode( $path );

		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $path, 'UTF-8' ) : strtolower( $path );
	}

	/**
	 * A query string for comparing: parameters sorted by name, encoded the same way.
	 *
	 * @param string $query Query, without `?`.
	 */
	public static function normalize_query( string $query ): string {
		if ( '' === trim( $query ) ) {
			return '';
		}
		$pairs = array();
		foreach ( explode( '&', $query ) as $pair ) {
			if ( '' === $pair ) {
				continue;
			}
			$parts   = explode( '=', $pair, 2 );
			$name    = rawurlencode( rawurldecode( str_replace( '+', ' ', $parts[0] ) ) );
			$value   = isset( $parts[1] ) ? rawurlencode( rawurldecode( str_replace( '+', ' ', $parts[1] ) ) ) : null;
			$pairs[] = null === $value ? $name : $name . '=' . $value;
		}
		sort( $pairs, SORT_STRING );

		return implode( '&', $pairs );
	}

	/**
	 * Drop one trailing slash (never from `/` itself).
	 *
	 * @param string $path Path.
	 */
	public static function strip_slash( string $path ): string {
		return '/' !== $path && str_ends_with( $path, '/' ) ? substr( $path, 0, -1 ) : $path;
	}

	/**
	 * The match key of a source with its two switches.
	 *
	 * @param string $address      Source as entered.
	 * @param bool   $ignore_query Ignore the query string.
	 * @param bool   $ignore_slash Treat `/a` and `/a/` the same.
	 */
	public static function key( string $address, bool $ignore_query, bool $ignore_slash ): string {
		list( $path, $query ) = self::split( $address );

		$path = self::normalize_path( $path );
		if ( $ignore_slash ) {
			$path = self::strip_slash( $path );
		}
		$query = $ignore_query ? '' : self::normalize_query( $query );

		return '' === $query ? $path : $path . '?' . $query;
	}

	/**
	 * The hash stored in `source_hash`.
	 *
	 * @param string $key A match key from key().
	 */
	public static function hash( string $key ): string {
		return md5( $key );
	}

	/**
	 * The four keys a request can match, by the two switches:
	 * `[ignore_query][ignore_slash] => key`.
	 *
	 * @param string $request_uri The request's path and query.
	 * @return array<int, array<int, string>>
	 */
	public static function candidates( string $request_uri ): array {
		$keys = array();
		foreach ( array( 0, 1 ) as $ignore_query ) {
			foreach ( array( 0, 1 ) as $ignore_slash ) {
				$keys[ $ignore_query ][ $ignore_slash ] = self::key( $request_uri, (bool) $ignore_query, (bool) $ignore_slash );
			}
		}

		return $keys;
	}

	/**
	 * A source as we store and show it: `/path` plus `?query` when there is one, as entered
	 * (not lower-cased), without host or fragment.
	 *
	 * @param string $address Address.
	 */
	public static function clean( string $address ): string {
		list( $path, $query ) = self::split( $address );

		return '' === $query ? $path : $path . '?' . $query;
	}

	/**
	 * Whether a path is one we never redirect: wp-admin, sign-in, REST, XML-RPC, cron and the
	 * core folders, also below a sub-folder install (`/blog/wp-admin`).
	 *
	 * @param string $path        Path (any case).
	 * @param string $home_path   The site's own path (`/` or `/blog`).
	 * @param string $rest_prefix The REST prefix, normally `wp-json`.
	 */
	public static function is_blocked( string $path, string $home_path = '/', string $rest_prefix = 'wp-json' ): bool {
		$path  = self::normalize_path( $path );
		$roots = array_unique( array( '', rtrim( self::normalize_path( $home_path ), '/' ) ) );

		$prefixes = self::BLOCKED_PREFIXES;
		if ( '' !== $rest_prefix ) {
			$prefixes[] = '/' . trim( strtolower( $rest_prefix ), '/' );
		}

		foreach ( $roots as $root ) {
			foreach ( $prefixes as $prefix ) {
				$full = $root . $prefix;
				if ( $path === $full || str_starts_with( $path, $full . '/' ) || str_starts_with( $path, $full . '?' ) ) {
					return true;
				}
			}
		}

		return false;
	}
}
