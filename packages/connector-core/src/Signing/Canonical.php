<?php
/**
 * Canonical strings that get signed (connector-protocol.md §4).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Signing;

defined( 'ABSPATH' ) || exit;

/**
 * Request (lines joined with `\n`, no trailing newline):
 *
 *     EO1
 *     {METHOD}                upper case
 *     {path}                  the REST route, e.g. /editorialorbit/v1/connector/publications/pt_1
 *     {query}                 canonical query (below), empty line when there is none
 *     {timestamp}             X-EO-Timestamp
 *     {nonce}                 X-EO-Nonce
 *     {content sha256}        X-EO-Content-SHA256 (hex SHA-256 of the raw body; of "" without one)
 *
 * Response (signed by the side that answers, so the caller can trust health and structure):
 *
 *     EO1R
 *     {status}                HTTP status code
 *     {path}                  the request's REST route
 *     {request nonce}         binds the answer to the request
 *     {timestamp}
 *     {nonce}
 *     {content sha256}
 *
 * Canonical query: the parsed parameters (without `rest_route`) flattened to `name=value` pairs,
 * where a list becomes `name[]` and a map `name[key]`; names and values RFC 3986 encoded
 * (`rawurlencode`), booleans `1`/`0`, nulls left out; pairs sorted by encoded name, then encoded
 * value (byte order), joined with `&`. So `?b=2&a[]=y&a[]=x` and `?a[0]=x&a[1]=y&b=2` both sign as
 * `a%5B%5D=x&a%5B%5D=y&b=2`, while a changed value doesn't verify.
 */
final class Canonical {

	public const REQUEST_TAG  = 'EO1';
	public const RESPONSE_TAG = 'EO1R';

	/**
	 * The canonical request string.
	 *
	 * @param string      $method      HTTP method.
	 * @param string      $path        REST route.
	 * @param string      $query       Canonical query (see query()).
	 * @param string      $timestamp   Unix seconds.
	 * @param string      $nonce       Nonce.
	 * @param string      $body_sha256 Hex SHA-256 of the body.
	 * @param string|null $environment The signed `X-EO-Environment`, appended as an `env:` line (connector-core 1.1, instances.md §5); null for none.
	 */
	public static function request( string $method, string $path, string $query, string $timestamp, string $nonce, string $body_sha256, ?string $environment = null ): string {
		$lines = array( self::REQUEST_TAG, strtoupper( $method ), $path, $query, $timestamp, $nonce, $body_sha256 );
		if ( null !== $environment ) {
			$lines[] = 'env:' . $environment;
		}

		return implode( "\n", $lines );
	}

	/**
	 * The canonical response string.
	 *
	 * @param int    $status        HTTP status.
	 * @param string $path          The request's REST route.
	 * @param string $request_nonce The request's nonce.
	 * @param string $timestamp     Unix seconds.
	 * @param string $nonce         The response's own nonce.
	 * @param string $body_sha256   Hex SHA-256 of the body.
	 */
	public static function response( int $status, string $path, string $request_nonce, string $timestamp, string $nonce, string $body_sha256 ): string {
		return implode( "\n", array( self::RESPONSE_TAG, (string) $status, $path, $request_nonce, $timestamp, $nonce, $body_sha256 ) );
	}

	/**
	 * Hex SHA-256 of a body.
	 *
	 * @param string $body Raw body.
	 */
	public static function body_hash( string $body ): string {
		return hash( 'sha256', $body );
	}

	/**
	 * The canonical query of parsed parameters.
	 *
	 * @param array<mixed> $params Parameters as PHP parses a query string.
	 */
	public static function query( array $params ): string {
		unset( $params['rest_route'] );

		$pairs = array();
		self::flatten( $params, '', $pairs );
		usort(
			$pairs,
			static function ( array $a, array $b ): int {
				$by_name = strcmp( $a[0], $b[0] );
				return 0 !== $by_name ? $by_name : strcmp( $a[1], $b[1] );
			}
		);

		return implode(
			'&',
			array_map( static fn( array $pair ): string => $pair[0] . '=' . $pair[1], $pairs )
		);
	}

	/**
	 * Flatten parameters into encoded pairs.
	 *
	 * @param array<mixed>                $params Parameters.
	 * @param string                      $prefix Name so far.
	 * @param list<array{string, string}> $pairs  Collected pairs.
	 */
	private static function flatten( array $params, string $prefix, array &$pairs ): void {
		$is_list = array_is_list( $params );
		foreach ( $params as $key => $value ) {
			if ( '' === $prefix ) {
				$name = (string) $key;
			} else {
				$name = $prefix . ( $is_list ? '[]' : '[' . $key . ']' );
			}

			if ( is_array( $value ) ) {
				self::flatten( $value, $name, $pairs );
				continue;
			}
			if ( null === $value || is_object( $value ) ) {
				continue;
			}
			if ( is_bool( $value ) ) {
				$value = $value ? '1' : '0';
			}

			$pairs[] = array( rawurlencode( $name ), rawurlencode( (string) $value ) );
		}
	}
}
