<?php
/**
 * Refuses fetching files from private or local addresses (EO-HUB-002, TC-HUB-002i).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Http;

defined( 'ABSPATH' ) || exit;

/**
 * A media URL is fetched only when it is `http`/`https` on port 80, 443 or 8080 and every address
 * its host resolves to is public (no loopback, private, link-local such as the 169.254.169.254
 * metadata service, reserved, carrier-grade NAT, NAT64 or IPv4-mapped forms of those). The fetch
 * itself then goes through `wp_safe_remote_get`, one checked hop at a time and pinned to the
 * checked address (MediaSideloader::download(), R701). The filter
 * `eorb_hub_media_url_allowed` can only narrow this, except in tests (`EORB_TEST_MOCKS`).
 */
final class UrlGuard {

	/**
	 * Whether a URL may be fetched.
	 *
	 * @param string $url URL.
	 */
	public static function allows( string $url ): bool {
		$allowed = self::check( $url );

		/**
		 * Filters whether the connector may download a media URL.
		 *
		 * @param bool   $allowed The built-in verdict.
		 * @param string $url     URL.
		 */
		$filtered = apply_filters( 'eorb_hub_media_url_allowed', $allowed, $url );

		if ( ! $allowed && true === $filtered ) {
			return defined( 'EORB_TEST_MOCKS' ) && true === constant( 'EORB_TEST_MOCKS' );
		}

		return true === $filtered;
	}

	/**
	 * The built-in check.
	 *
	 * @param string $url URL.
	 */
	public static function check( string $url ): bool {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		if ( ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
			return false;
		}
		if ( isset( $parts['port'] ) && ! in_array( (int) $parts['port'], array( 80, 443, 8080 ), true ) ) {
			return false;
		}

		$host = strtolower( trim( $parts['host'], '[]' ) );
		if ( '' === $host || 'localhost' === $host || str_ends_with( $host, '.localhost' ) ) {
			return false;
		}

		$addresses = filter_var( $host, FILTER_VALIDATE_IP ) ? array( $host ) : self::resolve( $host );
		if ( array() === $addresses ) {
			return false;
		}
		foreach ( $addresses as $address ) {
			if ( ! self::is_public( $address ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Pin the next cURL connection to the address `check()` approved (`CURLOPT_RESOLVE` through
	 * `http_api_curl`, Host header and SNI kept), so a DNS answer that changes between the check
	 * and the request can't move it (R701). Returns the function that removes the pin. A
	 * literal IP, an address the check didn't approve (the test override) or a missing cURL
	 * needs no pin.
	 *
	 * @param string $url URL.
	 * @return callable(): void
	 */
	public static function pin( string $url ): callable {
		$parts = wp_parse_url( $url );
		$host  = is_array( $parts ) && isset( $parts['host'] ) ? strtolower( trim( $parts['host'], '[]' ) ) : '';
		if ( '' === $host || filter_var( $host, FILTER_VALIDATE_IP ) || ! self::check( $url ) || ! defined( 'CURLOPT_RESOLVE' ) ) {
			return static function (): void {};
		}
		$addresses = self::resolve( $host );
		$ip        = $addresses[0] ?? '';
		if ( '' === $ip || ! self::is_public( $ip ) ) {
			return static function (): void {};
		}
		$port  = (int) ( $parts['port'] ?? ( 'http' === strtolower( (string) ( $parts['scheme'] ?? '' ) ) ? 80 : 443 ) );
		$entry = $host . ':' . $port . ':' . ( str_contains( $ip, ':' ) ? '[' . $ip . ']' : $ip );
		$hook  = static function ( $handle ) use ( $entry ): void {
			curl_setopt( $handle, CURLOPT_RESOLVE, array( $entry ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- pinning needs the handle.
		};
		add_action( 'http_api_curl', $hook, 99, 1 );

		return static function () use ( $hook ): void {
			remove_action( 'http_api_curl', $hook, 99 );
		};
	}

	/**
	 * Whether an IP address is public.
	 *
	 * @param string $ip Address.
	 */
	public static function is_public( string $ip ): bool {
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}

		$packed = inet_pton( $ip );
		if ( false === $packed ) {
			return false;
		}

		if ( 16 === strlen( $packed ) ) {
			// IPv4-mapped (::ffff:a.b.c.d), IPv4-translated (::ffff:0:a.b.c.d) and NAT64 (64:ff9b::/96, 64:ff9b:1::/48) carry an IPv4 address.
			$hex = bin2hex( $packed );
			if ( str_starts_with( $hex, '00000000000000000000ffff' ) || str_starts_with( $hex, '0000000000000000ffff0000' ) || str_starts_with( $hex, '0064ff9b0000000000000000' ) ) {
				return self::is_public( (string) inet_ntop( substr( $packed, 12 ) ) );
			}
			if ( str_starts_with( $hex, '0064ff9b0001' ) ) {
				return false;
			}
		}

		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}

		if ( 4 === strlen( $packed ) ) {
			$long = (int) sprintf( '%u', ip2long( $ip ) );
			// 100.64.0.0/10 carrier-grade NAT, 192.0.0.0/24, 198.18.0.0/15 benchmarking.
			foreach ( array( array( '100.64.0.0', 10 ), array( '192.0.0.0', 24 ), array( '198.18.0.0', 15 ) ) as [ $net, $bits ] ) {
				$mask = ( 0xFFFFFFFF << ( 32 - $bits ) ) & 0xFFFFFFFF;
				if ( ( $long & $mask ) === ( (int) sprintf( '%u', ip2long( $net ) ) & $mask ) ) {
					return false;
				}
			}
		} else {
			$first = ord( $packed[0] );
			// fc00::/7 unique local, fe80::/10 link-local.
			if ( 0xfc === ( $first & 0xfe ) || ( 0xfe === $first && 0x80 === ( ord( $packed[1] ) & 0xc0 ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Every A and AAAA address of a host.
	 *
	 * @param string $host Host name.
	 * @return list<string>
	 */
	private static function resolve( string $host ): array {
		$addresses = array();
		$v4        = gethostbynamel( $host );
		if ( is_array( $v4 ) ) {
			$addresses = $v4;
		}
		if ( function_exists( 'dns_get_record' ) ) {
			$v6 = @dns_get_record( $host, DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a failed lookup returns false with a warning.
			foreach ( is_array( $v6 ) ? $v6 : array() as $record ) {
				if ( is_array( $record ) && is_string( $record['ipv6'] ?? null ) ) {
					$addresses[] = $record['ipv6'];
				}
			}
		}

		return array_values( array_unique( $addresses ) );
	}
}
