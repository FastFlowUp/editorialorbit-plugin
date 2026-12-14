<?php
/**
 * AWS Signature Version 4 for S3 (providers.md §2.3). No AWS SDK (ADR-002).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Storage\S3;

defined( 'ABSPATH' ) || exit;

/**
 * Signs header-authenticated requests and builds presigned URLs. The URL's path must already
 * be URI-encoded once (S3 is not double-encoded); query values are encoded here.
 */
final class SigV4Signer {

	public const ALGORITHM        = 'AWS4-HMAC-SHA256';
	public const UNSIGNED_PAYLOAD = 'UNSIGNED-PAYLOAD';
	public const EMPTY_SHA256     = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

	/**
	 * Build a signer.
	 *
	 * @param string $access_key Access key ID.
	 * @param string $secret     Secret access key.
	 * @param string $region     Region (`auto` for R2).
	 * @param string $service    Service, `s3`.
	 */
	public function __construct( private string $access_key, private string $secret, private string $region, private string $service = 's3' ) {}

	/**
	 * Sign a request.
	 *
	 * @param string                $method       HTTP method.
	 * @param string                $url          Full URL.
	 * @param array<string, string> $headers      Headers to sign (besides host and the x-amz ones).
	 * @param string                $payload_hash Hex sha256 of the body, or UNSIGNED-PAYLOAD.
	 * @param int|null              $time         Unix time (tests); now when null.
	 * @return array<string, string> Every header to send, Authorization included.
	 */
	public function sign( string $method, string $url, array $headers, string $payload_hash, ?int $time = null ): array {
		$time     = $time ?? time();
		$amz_date = gmdate( 'Ymd\THis\Z', $time );
		$date     = gmdate( 'Ymd', $time );
		$parts    = wp_parse_url( $url );
		$host     = (string) ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );

		$headers['host']                 = $host;
		$headers['x-amz-date']           = $amz_date;
		$headers['x-amz-content-sha256'] = $payload_hash;

		$canonical = self::canonical_headers( $headers );
		$request   = implode(
			"\n",
			array(
				strtoupper( $method ),
				self::canonical_uri( (string) ( $parts['path'] ?? '/' ) ),
				self::canonical_query( (string) ( $parts['query'] ?? '' ) ),
				$canonical['block'],
				$canonical['signed'],
				$payload_hash,
			)
		);

		$scope     = $date . '/' . $this->region . '/' . $this->service . '/aws4_request';
		$signature = $this->signature( $date, self::ALGORITHM . "\n" . $amz_date . "\n" . $scope . "\n" . hash( 'sha256', $request ) );

		$out = array();
		foreach ( $headers as $name => $value ) {
			$out[ strtolower( (string) $name ) ] = (string) $value;
		}
		unset( $out['host'] );
		$out['authorization'] = self::ALGORITHM . ' Credential=' . $this->access_key . '/' . $scope . ', SignedHeaders=' . $canonical['signed'] . ', Signature=' . $signature;

		return $out;
	}

	/**
	 * A presigned URL (query authentication, `X-Amz-SignedHeaders=host`, unsigned payload).
	 *
	 * @param string   $method  HTTP method.
	 * @param string   $url     URL without auth query.
	 * @param int      $expires Seconds, at most 604800.
	 * @param int|null $time    Unix time (tests).
	 */
	public function presign( string $method, string $url, int $expires, ?int $time = null ): string {
		$time     = $time ?? time();
		$amz_date = gmdate( 'Ymd\THis\Z', $time );
		$date     = gmdate( 'Ymd', $time );
		$scope    = $date . '/' . $this->region . '/' . $this->service . '/aws4_request';
		$parts    = wp_parse_url( $url );
		$host     = (string) ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );

		$query = array(
			'X-Amz-Algorithm'     => self::ALGORITHM,
			'X-Amz-Credential'    => $this->access_key . '/' . $scope,
			'X-Amz-Date'          => $amz_date,
			'X-Amz-Expires'       => (string) max( 1, min( 604800, $expires ) ),
			'X-Amz-SignedHeaders' => 'host',
		);
		$extra = (string) ( $parts['query'] ?? '' );
		$qs    = self::canonical_query( $extra . ( '' === $extra ? '' : '&' ) . self::build_query( $query ) );

		$request   = implode(
			"\n",
			array(
				strtoupper( $method ),
				self::canonical_uri( (string) ( $parts['path'] ?? '/' ) ),
				$qs,
				'host:' . $host . "\n",
				'host',
				self::UNSIGNED_PAYLOAD,
			)
		);
		$signature = $this->signature( $date, self::ALGORITHM . "\n" . $amz_date . "\n" . $scope . "\n" . hash( 'sha256', $request ) );

		$base = (string) ( $parts['scheme'] ?? 'https' ) . '://' . $host . (string) ( $parts['path'] ?? '/' );

		return $base . '?' . $qs . '&X-Amz-Signature=' . $signature;
	}

	/**
	 * Encode an object key for a URL path: each segment once (RFC 3986), `/` kept.
	 *
	 * @param string $key Object key.
	 */
	public static function encode_key( string $key ): string {
		return implode( '/', array_map( 'rawurlencode', explode( '/', $key ) ) );
	}

	/**
	 * Signature over a string to sign.
	 *
	 * @param string $date           Date stamp.
	 * @param string $string_to_sign String to sign.
	 */
	private function signature( string $date, string $string_to_sign ): string {
		$k_date    = hash_hmac( 'sha256', $date, 'AWS4' . $this->secret, true );
		$k_region  = hash_hmac( 'sha256', $this->region, $k_date, true );
		$k_service = hash_hmac( 'sha256', $this->service, $k_region, true );
		$k_signing = hash_hmac( 'sha256', 'aws4_request', $k_service, true );

		return hash_hmac( 'sha256', $string_to_sign, $k_signing );
	}

	/**
	 * Canonical URI: the path as sent (already encoded), `/` when empty.
	 *
	 * @param string $path Path.
	 */
	private static function canonical_uri( string $path ): string {
		return '' === $path ? '/' : $path;
	}

	/**
	 * Canonical query string: pairs sorted by key, each encoded once.
	 *
	 * @param string $query Raw query.
	 */
	private static function canonical_query( string $query ): string {
		if ( '' === $query ) {
			return '';
		}
		$pairs = array();
		foreach ( explode( '&', $query ) as $pair ) {
			if ( '' === $pair ) {
				continue;
			}
			$bits    = explode( '=', $pair, 2 );
			$pairs[] = array( rawurlencode( rawurldecode( $bits[0] ) ), rawurlencode( rawurldecode( $bits[1] ?? '' ) ) );
		}
		usort( $pairs, static fn( array $a, array $b ): int => strcmp( $a[0], $b[0] ) ?: strcmp( $a[1], $b[1] ) ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- tie-break.

		return implode( '&', array_map( static fn( array $p ): string => $p[0] . '=' . $p[1], $pairs ) );
	}

	/**
	 * `k=v&…` with values encoded.
	 *
	 * @param array<string, string> $query Pairs.
	 */
	private static function build_query( array $query ): string {
		$out = array();
		foreach ( $query as $key => $value ) {
			$out[] = rawurlencode( $key ) . '=' . rawurlencode( $value );
		}

		return implode( '&', $out );
	}

	/**
	 * Canonical headers block and signed header list.
	 *
	 * @param array<string, string> $headers Headers.
	 * @return array{block: string, signed: string}
	 */
	private static function canonical_headers( array $headers ): array {
		$clean = array();
		foreach ( $headers as $name => $value ) {
			$clean[ strtolower( trim( (string) $name ) ) ] = trim( (string) preg_replace( '/\s+/', ' ', (string) $value ) );
		}
		ksort( $clean, SORT_STRING );

		$block = '';
		foreach ( $clean as $name => $value ) {
			$block .= $name . ':' . $value . "\n";
		}

		return array(
			'block'  => $block,
			'signed' => implode( ';', array_keys( $clean ) ),
		);
	}
}
