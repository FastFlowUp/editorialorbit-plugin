<?php
/**
 * The address rule for storage endpoints and the CDN address (security.md §5b3, R976).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Storage\S3;

use EditorialOrbit\Core\Media\AddressGuard;

defined( 'ABSPATH' ) || exit;

/**
 * An administrator types the storage endpoint and the CDN address, so the site calls them with
 * `wp_safe_remote_*`. Core's check there refuses only loopback and the RFC 1918 ranges, not
 * link-local (the cloud metadata address), carrier-grade NAT, IPv6 or the other reserved ranges.
 * This refuses a host that is, or resolves to, any address `AddressGuard` blocks, unless core's
 * own `http_request_host_is_external` filter lets that host through (a private MinIO).
 */
final class StorageAddress {

	/**
	 * Answers per host for this request.
	 *
	 * @var array<string, bool>
	 */
	private static array $cache = array();

	/**
	 * Whether the site must not call this address.
	 *
	 * @param string $url Address.
	 */
	public static function refused( string $url ): bool {
		$host = strtolower( trim( (string) wp_parse_url( $url, PHP_URL_HOST ), '[]' ) );
		if ( '' === $host ) {
			return true;
		}
		if ( isset( self::$cache[ $host ] ) ) {
			return self::$cache[ $host ];
		}

		$literal = AddressGuard::literal_ip( $host );
		$ips     = null !== $literal ? array( $literal ) : array_filter( (array) gethostbynamel( $host ) );
		$refused = false;
		foreach ( $ips as $ip ) {
			if ( AddressGuard::is_blocked_ip( (string) $ip ) ) {
				$refused = true;
				break;
			}
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter.
		if ( $refused && true === apply_filters( 'http_request_host_is_external', false, $host, $url ) ) {
			$refused = false;
		}

		self::$cache[ $host ] = $refused;

		return $refused;
	}

	/**
	 * Forget the answers (tests).
	 */
	public static function flush(): void {
		self::$cache = array();
	}
}
