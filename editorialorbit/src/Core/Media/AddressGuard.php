<?php
/**
 * The address rules for fetching an image from a link (security.md §5b, R66, EO-WF-044).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Media;

use Closure;
use EditorialOrbit\Core\Rest\RestError;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

/**
 * Checks an address (scheme, credentials, port, length, host), resolves the host once and
 * refuses it when **any** address is private, loopback, link-local (with the metadata address),
 * unspecified, carrier-grade NAT, multicast, reserved, documentation or broadcast, or an IPv4
 * form of these inside IPv6 (mapped, compatible, NAT64, 6to4). Literal IPv4 hosts in decimal,
 * octal, hex or short form are normalised first. The checked address is returned so the
 * download can be pinned to it (no DNS rebinding).
 */
final class AddressGuard {

	/**
	 * Longest address accepted.
	 */
	public const MAX_LENGTH = 2048;

	/**
	 * Blocked IPv4 ranges: CIDR.
	 *
	 * @var list<string>
	 */
	private const BLOCKED_V4 = array(
		'0.0.0.0/8',       // Unspecified, "this network".
		'10.0.0.0/8',      // Private.
		'100.64.0.0/10',   // Carrier-grade NAT.
		'127.0.0.0/8',     // Loopback.
		'169.254.0.0/16',  // Link-local, including the cloud metadata address 169.254.169.254.
		'172.16.0.0/12',   // Private.
		'192.0.0.0/24',    // IETF protocol assignments.
		'192.0.2.0/24',    // Documentation (TEST-NET-1).
		'192.88.99.0/24',  // 6to4 relay anycast.
		'192.168.0.0/16',  // Private.
		'198.18.0.0/15',   // Benchmarking.
		'198.51.100.0/24', // Documentation (TEST-NET-2).
		'203.0.113.0/24',  // Documentation (TEST-NET-3).
		'224.0.0.0/4',     // Multicast.
		'240.0.0.0/4',     // Reserved, with the broadcast address.
	);

	/**
	 * Blocked IPv6 ranges: CIDR. IPv4 forms inside IPv6 are checked separately (embedded_v4()).
	 *
	 * @var list<string>
	 */
	private const BLOCKED_V6 = array(
		'::/128',          // Unspecified.
		'::1/128',         // Loopback.
		'100::/64',        // Discard.
		'2001::/23',       // IETF protocol assignments (Teredo, benchmarking, ORCHID).
		'2001:db8::/32',   // Documentation.
		'64:ff9b:1::/48',  // Local-use NAT64 (RFC 8215): any IPv4 address, private ones included.
		'fc00::/7',        // Unique local (private).
		'fe80::/10',       // Link-local.
		'fec0::/10',       // Site-local (deprecated).
		'ff00::/8',        // Multicast.
	);

	/**
	 * Resolves a host: `fn( string $host ): list<string>` (tests stub it).
	 *
	 * @var Closure
	 */
	private Closure $resolver;

	/**
	 * Build the guard.
	 *
	 * @param Closure|null $resolver `fn( string $host ): list<string>` returning A and AAAA addresses.
	 */
	public function __construct( ?Closure $resolver = null ) {
		$this->resolver = $resolver ?? static fn( string $host ): array => self::resolve_with_dns( $host );
	}

	/**
	 * Check an address and resolve its host.
	 *
	 * @param string $url Address as typed or from a `Location` header.
	 * @return array{url: string, scheme: string, host: string, port: int, ips: list<string>, pin: string}
	 *         `pin` is the checked address the connection must use.
	 * @throws RestError `400 eorb_url_invalid`, `403 eorb_url_blocked`, `502 eorb_remote_failed` (host not found).
	 */
	public function check( string $url ): array {
		$parts = self::parse( $url );
		$host  = $parts['host'];

		$literal = self::literal_ip( $host );
		if ( null !== $literal ) {
			$ips = array( $literal );
		} else {
			if ( self::is_local_name( $host ) || self::is_own_host( $host ) ) {
				throw self::blocked();
			}
			$ips = $this->resolve( $host );
		}

		foreach ( $ips as $ip ) {
			if ( self::is_blocked_ip( $ip ) ) {
				throw self::blocked();
			}
		}

		if ( null !== $literal && self::is_own_host( $literal ) ) {
			throw self::blocked();
		}

		/**
		 * Filters whether an address may be fetched for "Add an image from a link" (EO-WF-044).
		 * A filter can only refuse more: blocked ranges stay blocked (security.md §5b).
		 *
		 * @param bool         $allowed      Whether it may be fetched.
		 * @param string       $url          The address.
		 * @param list<string> $resolved_ips The checked addresses of its host.
		 */
		if ( true !== apply_filters( 'eorb_remote_media_allowed_url', true, $parts['url'], $ips ) ) {
			throw self::blocked();
		}

		return $parts + array(
			'ips' => $ips,
			'pin' => self::pick_pin( $ips ),
		);
	}

	/**
	 * Scheme, credentials, port, length and host checks, without DNS.
	 *
	 * @param string $url Address.
	 * @return array{url: string, scheme: string, host: string, port: int}
	 * @throws RestError `400 eorb_url_invalid`.
	 */
	public static function parse( string $url ): array {
		$url = trim( $url );
		if ( '' === $url || strlen( $url ) > self::MAX_LENGTH || 1 === preg_match( '/[\x00-\x20\x7f]/', $url ) ) {
			throw self::invalid();
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			throw self::invalid();
		}

		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		if ( 'http' !== $scheme && 'https' !== $scheme ) {
			throw self::invalid();
		}

		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || 1 === preg_match( '#^[a-z][a-z0-9+.-]*://[^/?\#]*@#i', $url ) ) {
			throw self::invalid( __( 'Addresses with a user name or password can\'t be used.', 'editorialorbit' ) );
		}

		$default = 'https' === $scheme ? 443 : 80;
		$port    = isset( $parts['port'] ) ? (int) $parts['port'] : $default;
		if ( 80 !== $port && 443 !== $port ) {
			throw self::invalid( __( 'Use an address without a port number (only 80 and 443 work).', 'editorialorbit' ) );
		}

		$host = strtolower( rtrim( (string) ( $parts['host'] ?? '' ), '.' ) );
		if ( str_starts_with( $host, '[' ) && str_ends_with( $host, ']' ) ) {
			$inner = substr( $host, 1, -1 );
			if ( false === filter_var( $inner, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
				throw self::invalid();
			}
			$host = $inner;
		} elseif ( 1 === preg_match( '/[^\x21-\x7e]/', $host ) ) {
			$ascii = function_exists( 'idn_to_ascii' ) ? idn_to_ascii( $host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 ) : false;
			if ( ! is_string( $ascii ) || '' === $ascii ) {
				throw self::invalid();
			}
			$host = strtolower( $ascii );
		}

		if ( '' === $host || ( false === filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) && 1 !== preg_match( '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/', $host ) ) ) {
			throw self::invalid();
		}

		return array(
			'url'    => $url,
			'scheme' => $scheme,
			'host'   => $host,
			'port'   => $port,
		);
	}

	/**
	 * A host written as an IP address, normalised: IPv6 as given, IPv4 also in decimal
	 * (`2130706433`), octal (`0177.0.0.1`), hex (`0x7f.1`) and short (`127.1`) forms, as
	 * `inet_aton()` reads them. Null for a name.
	 *
	 * @param string $host Host, without brackets.
	 */
	public static function literal_ip( string $host ): ?string {
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return $host;
		}

		if ( 1 !== preg_match( '/^(0x[0-9a-f]*|[0-9]+)(\.(0x[0-9a-f]*|[0-9]+)){0,3}$/i', $host ) ) {
			return null;
		}

		$numbers = array();
		foreach ( explode( '.', $host ) as $part ) {
			if ( 1 === preg_match( '/^0x/i', $part ) ) {
				$value = '' === substr( $part, 2 ) ? 0 : hexdec( substr( $part, 2 ) );
			} elseif ( strlen( $part ) > 1 && str_starts_with( $part, '0' ) ) {
				if ( 1 !== preg_match( '/^[0-7]+$/', $part ) ) {
					return '0.0.0.0'; // Not a valid octal number: treat as unusable, which is blocked.
				}
				$value = octdec( $part );
			} else {
				$value = (float) $part;
			}
			$numbers[] = (float) $value;
		}

		$last  = array_pop( $numbers );
		$count = count( $numbers );
		$max   = array( 4294967295.0, 16777215.0, 65535.0, 255.0 );
		if ( $last > $max[ $count ] ) {
			return '0.0.0.0';
		}

		$value = 0.0;
		foreach ( $numbers as $index => $number ) {
			if ( $number > 255 ) {
				return '0.0.0.0';
			}
			$value += $number * ( 256 ** ( 3 - $index ) );
		}
		$value += $last;

		return (string) long2ip( (int) $value );
	}

	/**
	 * Whether an address is in a blocked range (IPv4 or IPv6, IPv4 forms inside IPv6 included).
	 * Anything that isn't a valid address counts as blocked.
	 *
	 * @param string $ip Address.
	 */
	public static function is_blocked_ip( string $ip ): bool {
		$packed = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- an invalid address is answered below.
		if ( false === $packed ) {
			return true;
		}

		if ( 4 === strlen( $packed ) ) {
			foreach ( self::BLOCKED_V4 as $range ) {
				if ( self::in_range( $packed, $range ) ) {
					return true;
				}
			}
			return false;
		}

		foreach ( self::BLOCKED_V6 as $range ) {
			if ( self::in_range( $packed, $range ) ) {
				return true;
			}
		}

		$embedded = self::embedded_v4( $packed );

		return null !== $embedded && self::is_blocked_ip( $embedded );
	}

	/**
	 * The IPv4 address inside an IPv4-mapped (`::ffff:a.b.c.d`), IPv4-translated (SIIT,
	 * `::ffff:0:a.b.c.d`), IPv4-compatible (`::a.b.c.d`), NAT64 (`64:ff9b::/96`) or 6to4
	 * (`2002::/16`) IPv6 address, or null.
	 *
	 * @param string $packed 16-byte packed address.
	 */
	private static function embedded_v4( string $packed ): ?string {
		$prefix96 = substr( $packed, 0, 12 );
		$known    = array(
			str_repeat( "\0", 10 ) . "\xff\xff",                // IPv4-mapped.
			str_repeat( "\0", 8 ) . "\xff\xff\0\0",            // IPv4-translated (SIIT).
			str_repeat( "\0", 12 ),                             // IPv4-compatible.
			"\x00\x64\xff\x9b" . str_repeat( "\0", 8 ),        // NAT64.
		);
		if ( in_array( $prefix96, $known, true ) ) {
			return (string) inet_ntop( substr( $packed, 12, 4 ) );
		}

		if ( "\x20\x02" === substr( $packed, 0, 2 ) ) {
			return (string) inet_ntop( substr( $packed, 2, 4 ) );
		}

		return null;
	}

	/**
	 * Whether a packed address is inside a CIDR range of the same family.
	 *
	 * @param string $packed Packed address.
	 * @param string $cidr   Range, e.g. `10.0.0.0/8`.
	 */
	private static function in_range( string $packed, string $cidr ): bool {
		[ $base, $bits ] = explode( '/', $cidr );
		$base            = (string) inet_pton( $base );
		if ( strlen( $base ) !== strlen( $packed ) ) {
			return false;
		}

		$bits  = (int) $bits;
		$bytes = intdiv( $bits, 8 );
		if ( substr( $packed, 0, $bytes ) !== substr( $base, 0, $bytes ) ) {
			return false;
		}

		$rest = $bits % 8;
		if ( 0 === $rest ) {
			return true;
		}

		$mask = ( 0xff << ( 8 - $rest ) ) & 0xff;

		return ( ord( $packed[ $bytes ] ) & $mask ) === ( ord( $base[ $bytes ] ) & $mask );
	}

	/**
	 * `localhost` and `*.localhost` never leave the machine (RFC 6761), whatever DNS says.
	 *
	 * @param string $host Host.
	 */
	private static function is_local_name( string $host ): bool {
		return 'localhost' === $host || str_ends_with( $host, '.localhost' ) || 'localhost.localdomain' === $host;
	}

	/**
	 * The site's own host (home and site address).
	 *
	 * @param string $host Host or literal address.
	 */
	private static function is_own_host( string $host ): bool {
		foreach ( array( home_url(), site_url() ) as $own ) {
			$own_host = strtolower( trim( (string) wp_parse_url( $own, PHP_URL_HOST ), '[]' ) );
			if ( '' !== $own_host && $own_host === $host ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Resolve with the stub or the system resolver; every answer is a valid address.
	 *
	 * @param string $host Host name.
	 * @return list<string>
	 * @throws RestError `502 eorb_remote_failed` when the host has no address.
	 */
	private function resolve( string $host ): array {
		$ips = array();
		foreach ( (array) ( $this->resolver )( $host ) as $ip ) {
			if ( is_string( $ip ) && '' !== $ip ) {
				$ips[] = $ip;
			}
		}
		$ips = array_values( array_unique( $ips ) );

		if ( array() === $ips ) {
			throw new RestError( 'eorb_remote_failed', __( 'We couldn\'t find that site. Check the address.', 'editorialorbit' ), 502 );
		}

		return $ips;
	}

	/**
	 * A and AAAA records, plus the system resolver's IPv4 answers (it reads the hosts file).
	 *
	 * @param string $host Host name.
	 * @return list<string>
	 */
	private static function resolve_with_dns( string $host ): array {
		$ips = array();

		if ( function_exists( 'dns_get_record' ) ) {
			$records = @dns_get_record( $host . '.', DNS_A | DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a failed lookup returns false.
			foreach ( is_array( $records ) ? $records : array() as $record ) {
				if ( isset( $record['ip'] ) && is_string( $record['ip'] ) ) {
					$ips[] = $record['ip'];
				} elseif ( isset( $record['ipv6'] ) && is_string( $record['ipv6'] ) ) {
					$ips[] = $record['ipv6'];
				}
			}
		}

		$system = gethostbynamel( $host );
		if ( is_array( $system ) ) {
			$ips = array_merge( $ips, $system );
		}

		return array_values( array_unique( $ips ) );
	}

	/**
	 * The address to connect to: the first IPv4 address, else the first IPv6 address.
	 *
	 * @param array<int, string> $ips Checked addresses.
	 */
	private static function pick_pin( array $ips ): string {
		foreach ( $ips as $ip ) {
			if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
				return $ip;
			}
		}

		return $ips[0];
	}

	/**
	 * `400 eorb_url_invalid`.
	 *
	 * @param string|null $message Message.
	 */
	private static function invalid( ?string $message = null ): RestError {
		return new RestError( 'eorb_url_invalid', $message ?? __( 'Use a web address that starts with https:// or http://.', 'editorialorbit' ), 400 );
	}

	/**
	 * `403 eorb_url_blocked`.
	 */
	private static function blocked(): RestError {
		return new RestError( 'eorb_url_blocked', __( 'This address points to a private network, so it can\'t be used.', 'editorialorbit' ), 403 );
	}
}
