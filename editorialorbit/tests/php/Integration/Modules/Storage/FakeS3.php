<?php
/**
 * An in-memory S3-compatible service behind `pre_http_request` (stands in for MinIO).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Storage;

/**
 * Path-style host `minio.eo.test` (bucket = first path segment) and CDN host `cdn.eo.test`.
 * Faults: `$fail_all` (an S3 error code for every request), `$fail_keys` (PUTs of these keys
 * are dropped with 500), `$cdn_status`. Records every request in `$log`.
 */
final class FakeS3 {

	public const ENDPOINT = 'https://minio.eo.test';
	public const CDN      = 'https://cdn.eo.test';

	/**
	 * Objects by `bucket/key`.
	 *
	 * @var array<string, string>
	 */
	public array $objects = array();

	/**
	 * Requests: `[method, url]`.
	 *
	 * @var list<array{0: string, 1: string}>
	 */
	public array $log = array();

	/**
	 * Error code for every API request, or null.
	 *
	 * @var string|null
	 */
	public ?string $fail_all = null;

	/**
	 * Keys whose PUT fails.
	 *
	 * @var list<string>
	 */
	public array $fail_keys = array();

	/**
	 * Status the CDN answers with.
	 *
	 * @var int
	 */
	public int $cdn_status = 200;

	/**
	 * The filter callback.
	 *
	 * @var \Closure|null
	 */
	private ?\Closure $callback = null;

	/**
	 * Start answering.
	 */
	public function install(): self {
		$this->callback = fn( $pre, $args, $url ) => $this->handle( $pre, (array) $args, (string) $url );
		add_filter( 'pre_http_request', $this->callback, 10, 3 );

		return $this;
	}

	/**
	 * Stop answering.
	 */
	public function uninstall(): void {
		if ( null !== $this->callback ) {
			remove_filter( 'pre_http_request', $this->callback, 10 );
		}
	}

	/**
	 * Requests with a method.
	 *
	 * @param string $method Method.
	 */
	public function count( string $method ): int {
		return count( array_filter( $this->log, static fn( array $entry ): bool => $entry[0] === $method ) );
	}

	/**
	 * Answer one request.
	 *
	 * @param mixed                $pre  Earlier answer.
	 * @param array<string, mixed> $args Args.
	 * @param string               $url  URL.
	 * @return mixed
	 */
	private function handle( $pre, array $args, string $url ) {
		$parts = wp_parse_url( $url );
		$host  = (string) ( $parts['host'] ?? '' );
		if ( ! in_array( $host, array( 'minio.eo.test', 'cdn.eo.test' ), true ) ) {
			return $pre;
		}
		$method      = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
		$this->log[] = array( $method, $url );
		$path        = rawurldecode( ltrim( (string) ( $parts['path'] ?? '' ), '/' ) );
		$query       = (string) ( $parts['query'] ?? '' );

		if ( 'cdn.eo.test' === $host ) {
			$exists = $this->find_key( $path );
			return self::answer( null !== $exists ? $this->cdn_status : 404, '' );
		}

		$headers = array_change_key_case( (array) ( $args['headers'] ?? array() ) );
		$signed  = isset( $headers['authorization'] );
		if ( null !== $this->fail_all && $signed ) {
			return self::answer( 403, '<Error><Code>' . $this->fail_all . '</Code><Message>Refused</Message></Error>' );
		}

		if ( 'POST' === $method && 'delete' === $query ) {
			$bucket = strtok( $path, '/' );
			preg_match_all( '#<Key>([^<]+)</Key>#', (string) $args['body'], $m );
			foreach ( $m[1] as $key ) {
				unset( $this->objects[ $bucket . '/' . html_entity_decode( $key, ENT_XML1 ) ] );
			}
			return self::answer( 200, '<DeleteResult/>' );
		}

		switch ( $method ) {
			case 'PUT':
				$key = substr( $path, strpos( $path, '/' ) + 1 );
				if ( in_array( $key, $this->fail_keys, true ) ) {
					return self::answer( 500, '<Error><Code>InternalError</Code></Error>' );
				}
				$this->objects[ $path ] = (string) $args['body'];
				return self::answer( 200, '', array( 'etag' => '"' . md5( (string) $args['body'] ) . '"' ) );
			case 'GET':
				if ( ! isset( $this->objects[ $path ] ) ) {
					return self::answer( 404, '<Error><Code>NoSuchKey</Code></Error>' );
				}
				if ( ! empty( $args['stream'] ) && is_string( $args['filename'] ?? null ) ) {
					file_put_contents( $args['filename'], $this->objects[ $path ] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test double for a streamed download.
					return self::answer( 200, '' );
				}
				return self::answer( 200, $this->objects[ $path ] );
			case 'HEAD':
				return isset( $this->objects[ $path ] ) ? self::answer( 200, '', array( 'content-length' => (string) strlen( $this->objects[ $path ] ) ) ) : self::answer( 404, '' );
			case 'DELETE':
				unset( $this->objects[ $path ] );
				return self::answer( 204, '' );
		}

		return self::answer( 400, '<Error><Code>BadRequest</Code></Error>' );
	}

	/**
	 * The stored path for a CDN path (any bucket).
	 *
	 * @param string $key Key without bucket.
	 */
	private function find_key( string $key ): ?string {
		foreach ( array_keys( $this->objects ) as $path ) {
			if ( substr( $path, strpos( $path, '/' ) + 1 ) === $key ) {
				return $path;
			}
		}

		return null;
	}

	/**
	 * A response array.
	 *
	 * @param int                   $status  Status.
	 * @param string                $body    Body.
	 * @param array<string, string> $headers Headers.
	 * @return array<string, mixed>
	 */
	private static function answer( int $status, string $body, array $headers = array() ): array {
		return array(
			'headers'  => $headers,
			'body'     => $body,
			'response' => array(
				'code'    => $status,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}
}
