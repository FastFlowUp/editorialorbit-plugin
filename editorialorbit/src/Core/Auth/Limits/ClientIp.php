<?php
/**
 * The address a sign-in request comes from (auth.md §6 "Client IP").
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Auth\Limits;

defined( 'ABSPATH' ) || exit;

/**
 * `REMOTE_ADDR`, unless it is a proxy listed in `EORB_TRUSTED_PROXIES`: then the right-most
 * `X-Forwarded-For` address that isn't a listed proxy. A spoofed header from an untrusted
 * address is ignored (EO-AUTH-007, TC-AUTH-007d).
 */
final class ClientIp {

	/**
	 * Used when no valid address can be read (CLI, broken server set-ups).
	 */
	public const UNKNOWN = '0.0.0.0';

	/**
	 * Server variables.
	 *
	 * @var array<string, mixed>
	 */
	private array $server;

	/**
	 * Trusted proxies: IP addresses or CIDR ranges.
	 *
	 * @var list<string>
	 */
	private array $trusted;

	/**
	 * Build the reader.
	 *
	 * @param array<string, mixed> $server  Server variables (`$_SERVER`).
	 * @param string               $trusted Comma-separated trusted proxies (`EORB_TRUSTED_PROXIES`).
	 */
	public function __construct( array $server, string $trusted = '' ) {
		$this->server  = $server;
		$this->trusted = array_values(
			array_filter(
				array_map( 'trim', explode( ',', $trusted ) ),
				static fn( string $entry ): bool => '' !== $entry
			)
		);
	}

	/**
	 * A reader for the current request.
	 */
	public static function from_globals(): self {
		$trusted = defined( 'EORB_TRUSTED_PROXIES' ) && is_string( EORB_TRUSTED_PROXIES ) ? EORB_TRUSTED_PROXIES : '';

		// Only the two values get() reads, which also validates each address with filter_var().
		$server = array();
		foreach ( array( 'REMOTE_ADDR', 'HTTP_X_FORWARDED_FOR' ) as $key ) {
			if ( isset( $_SERVER[ $key ] ) && is_string( $_SERVER[ $key ] ) ) {
				$server[ $key ] = sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) );
			}
		}

		return new self( $server, $trusted );
	}

	/**
	 * The client address.
	 */
	public function get(): string {
		$remote = self::valid( $this->server['REMOTE_ADDR'] ?? null );

		if ( null === $remote ) {
			return self::UNKNOWN;
		}

		if ( ! $this->is_trusted( $remote ) ) {
			return $remote;
		}

		$header = $this->server['HTTP_X_FORWARDED_FOR'] ?? '';
		if ( ! is_string( $header ) || '' === $header ) {
			return $remote;
		}

		$hops = array_reverse( array_map( 'trim', explode( ',', $header ) ) );
		foreach ( $hops as $hop ) {
			$address = self::valid( $hop );
			if ( null === $address ) {
				// A malformed hop ends the walk: anything left of it could be made up.
				return $remote;
			}
			if ( ! $this->is_trusted( $address ) ) {
				return $address;
			}
		}

		return $remote;
	}

	/**
	 * The address as counted for IP limits: IPv4 as is, IPv6 grouped by its /64 prefix.
	 *
	 * @param string $ip An address from get().
	 */
	public static function group( string $ip ): string {
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return $ip;
		}

		$packed = inet_pton( $ip );
		if ( false === $packed ) {
			return $ip;
		}

		$prefix = substr( $packed, 0, 8 ) . str_repeat( "\0", 8 );
		$text   = inet_ntop( $prefix );

		return false === $text ? $ip : $text . '/64';
	}

	/**
	 * A partly hidden address for lists people read: the last IPv4 block or the IPv6
	 * interface part replaced, so `wp_options` never holds a full address (TC-AUTH-007g).
	 *
	 * @param string $ip An address from get().
	 */
	public static function mask( string $ip ): string {
		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$parts    = explode( '.', $ip );
			$parts[3] = 'x';
			return implode( '.', $parts );
		}

		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return self::group( $ip );
		}

		return '';
	}

	/**
	 * Whether an address is a listed proxy.
	 *
	 * @param string $ip Address.
	 */
	public function is_trusted( string $ip ): bool {
		foreach ( $this->trusted as $entry ) {
			if ( self::in_range( $ip, $entry ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether an address equals an IP or falls in a CIDR range.
	 *
	 * @param string $ip    Address.
	 * @param string $range IP or CIDR.
	 */
	public static function in_range( string $ip, string $range ): bool {
		$bits = null;
		if ( str_contains( $range, '/' ) ) {
			list( $range, $mask ) = explode( '/', $range, 2 );
			if ( ! ctype_digit( $mask ) ) {
				return false;
			}
			$bits = (int) $mask;
		}

		$address = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid input is expected and handled.
		$subnet  = @inet_pton( $range ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- as above.

		if ( false === $address || false === $subnet || strlen( $address ) !== strlen( $subnet ) ) {
			return false;
		}

		$length = strlen( $address ) * 8;
		$bits   = null === $bits ? $length : $bits;
		if ( $bits < 0 || $bits > $length ) {
			return false;
		}

		$bytes     = intdiv( $bits, 8 );
		$remainder = $bits % 8;

		if ( 0 !== strncmp( $address, $subnet, $bytes ) ) {
			return false;
		}

		if ( 0 === $remainder ) {
			return true;
		}

		$mask = ( 0xFF << ( 8 - $remainder ) ) & 0xFF;

		return ( ord( $address[ $bytes ] ) & $mask ) === ( ord( $subnet[ $bytes ] ) & $mask );
	}

	/**
	 * A valid IP address, or null. An IPv4-mapped IPv6 address (`::ffff:a.b.c.d`, how dual-stack
	 * servers report IPv4 clients) becomes the IPv4 address: grouped by /64 every IPv4 client
	 * would share one counter (`::/64`), and IPv4 entries in `EORB_TRUSTED_PROXIES` wouldn't match.
	 *
	 * @param mixed $value Value to check.
	 */
	private static function valid( $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}

		$value = trim( $value );
		$ip    = filter_var( $value, FILTER_VALIDATE_IP );
		if ( false === $ip ) {
			return null;
		}

		$packed = inet_pton( $ip );
		if ( false !== $packed && 16 === strlen( $packed ) && str_repeat( "\0", 10 ) . "\xff\xff" === substr( $packed, 0, 12 ) ) {
			$v4 = inet_ntop( substr( $packed, 12 ) );
			return false === $v4 ? $ip : $v4;
		}

		return $ip;
	}
}
