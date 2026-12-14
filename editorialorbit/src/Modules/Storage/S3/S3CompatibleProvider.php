<?php
/**
 * The S3-compatible storage provider, id `s3` (providers.md §2, EO-STO-001, EO-STO-004).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Storage\S3;

use EditorialOrbit\Core\Security\ExternalRequests;
use EditorialOrbit\Modules\Storage\StorageConfig;
use EditorialOrbit\Providers\Contracts\ProviderException;
use EditorialOrbit\Providers\Contracts\StorageObject;
use EditorialOrbit\Providers\Contracts\StorageProvider;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- provider messages, never printed as HTML.

/**
 * AWS S3, Cloudflare R2, Wasabi, Backblaze B2, DigitalOcean Spaces, MinIO and others.
 */
class S3CompatibleProvider implements StorageProvider {

	public const ID = 's3';

	/**
	 * Files above this go up in parts.
	 */
	public const MULTIPART_THRESHOLD = 104857600;

	/**
	 * Part size.
	 */
	public const PART_SIZE = 16777216;

	/**
	 * HTTP client.
	 *
	 * @var S3Client
	 */
	private S3Client $client;

	/**
	 * Build it.
	 *
	 * @param StorageConfig $config Settings.
	 * @param S3Client|null $client Client (tests).
	 */
	public function __construct( private StorageConfig $config, ?S3Client $client = null ) {
		$this->client = $client ?? new S3Client( $config );
	}

	/**
	 * `s3`.
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * The settings.
	 */
	public function config(): StorageConfig {
		return $this->config;
	}

	/**
	 * Every required value present and decryptable.
	 */
	public function is_configured(): bool {
		return $this->config->is_complete();
	}

	/**
	 * Upload a file or a body.
	 *
	 * @param string               $key     Key.
	 * @param string               $body    Path or contents.
	 * @param array<string, mixed> $options Options.
	 * @param bool                 $is_path Whether `$body` is a path.
	 * @throws ProviderException On failure.
	 */
	public function put( string $key, string $body, array $options = array(), bool $is_path = true ): StorageObject {
		$this->guard();
		if ( $is_path ) {
			if ( ! is_file( $body ) || ! is_readable( $body ) ) {
				throw new ProviderException( 'The local file is missing.', 'local_missing' );
			}
			if ( (int) filesize( $body ) > self::MULTIPART_THRESHOLD ) {
				return $this->put_multipart( $key, $body, $options );
			}
			$contents = (string) file_get_contents( $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local upload.
		} else {
			$contents = $body;
		}

		$response = $this->client->request( 'PUT', $key, '', $this->put_headers( $key, $options, $is_path ? $body : null ), $contents, array( 'timeout' => S3Client::UPLOAD_TIMEOUT ) );

		return new StorageObject( $key, strlen( $contents ), isset( $response['headers']['etag'] ) ? trim( $response['headers']['etag'], '"' ) : null, hash( 'sha256', $contents ) );
	}

	/**
	 * Download.
	 *
	 * @param string      $key     Key.
	 * @param string|null $to_path Local path.
	 * @throws ProviderException On failure.
	 */
	public function get( string $key, ?string $to_path = null ): ?string {
		$this->guard();
		if ( null !== $to_path ) {
			wp_mkdir_p( dirname( $to_path ) );
			$this->client->request(
				'GET',
				$key,
				'',
				array(),
				null,
				array(
					'stream'   => true,
					'filename' => $to_path,
					'timeout'  => S3Client::UPLOAD_TIMEOUT,
				)
			);

			return null;
		}

		return $this->client->request( 'GET', $key )['body'];
	}

	/**
	 * Delete one object; a missing key is fine.
	 *
	 * @param string $key Key.
	 * @throws ProviderException On failure.
	 */
	public function delete( string $key ): void {
		$this->guard();
		try {
			$this->client->request( 'DELETE', $key );
		} catch ( ProviderException $e ) {
			if ( 'NoSuchKey' !== $e->provider_code ) {
				throw $e;
			}
		}
	}

	/**
	 * Delete up to 1,000 objects in one request.
	 *
	 * @param array<int, string> $keys Keys.
	 * @throws ProviderException On failure.
	 */
	public function delete_many( array $keys ): void {
		$this->guard();
		foreach ( array_chunk( array_values( array_unique( $keys ) ), 1000 ) as $chunk ) {
			$xml = '<?xml version="1.0" encoding="UTF-8"?><Delete><Quiet>true</Quiet>';
			foreach ( $chunk as $key ) {
				$xml .= '<Object><Key>' . htmlspecialchars( $key, ENT_XML1 | ENT_QUOTES, 'UTF-8' ) . '</Key></Object>';
			}
			$xml .= '</Delete>';
			$this->client->request(
				'POST',
				'',
				'delete',
				array(
					'content-md5'  => base64_encode( md5( $xml, true ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- required by the S3 API.
					'content-type' => 'application/xml',
				),
				$xml
			);
		}
	}

	/**
	 * `HEAD` the object.
	 *
	 * @param string $key Key.
	 * @throws ProviderException On failure other than 404.
	 */
	public function exists( string $key ): bool {
		$this->guard();

		return 200 === $this->client->request( 'HEAD', $key )['status'];
	}

	/**
	 * Size of an object in bytes, or null when it doesn't exist.
	 *
	 * @param string $key Key.
	 * @throws ProviderException On failure other than 404.
	 */
	public function object_size( string $key ): ?int {
		$this->guard();
		$response = $this->client->request( 'HEAD', $key );

		return 200 === $response['status'] && isset( $response['headers']['content-length'] ) ? (int) $response['headers']['content-length'] : null;
	}

	/**
	 * Presigned GET.
	 *
	 * @param string $key         Key.
	 * @param int    $ttl_seconds Seconds.
	 */
	public function signed_url( string $key, int $ttl_seconds = 900 ): string {
		return $this->client->presign( $key, $ttl_seconds );
	}

	/**
	 * Public bucket URL.
	 *
	 * @param string $key Key.
	 */
	public function public_url( string $key ): string {
		return $this->client->url( $key );
	}

	/**
	 * Test connection: put, read, public URL, CDN (when set), delete.
	 *
	 * @param string|null $cdn_base_url CDN URL.
	 * @return list<array{step: string, passed: bool|null, http_status: int|null, code: string|null, message: string, hint: string|null}>
	 */
	public function test( ?string $cdn_base_url = null ): array {
		$steps = array();
		if ( ! $this->config->is_complete() ) {
			$code    = $this->config->secret_unavailable ? 'secret_unavailable' : 'incomplete';
			$steps[] = self::step( 'put', false, null, $code, __( 'The settings aren\'t complete.', 'editorialorbit' ) );
			foreach ( array( 'get', 'public_url', 'delete' ) as $name ) {
				$steps[] = self::skipped( $name );
			}
			return $steps;
		}

		$key  = $this->config->path_prefix . 'eorb-connection-test/' . wp_generate_password( 12, false ) . '.txt';
		$body = 'EditorialOrbit connection test ' . gmdate( 'c' );

		try {
			$this->put(
				$key,
				$body,
				array(
					'content_type'  => 'text/plain',
					'cache_control' => 'no-store',
				),
				false
			);
			$steps[] = self::step( 'put', true, 200, null, __( 'Uploaded a test file.', 'editorialorbit' ) );
		} catch ( ProviderException $e ) {
			$steps[] = self::failed( 'put', $e );
			foreach ( array( 'get', 'public_url', 'delete' ) as $name ) {
				$steps[] = self::skipped( $name );
			}
			return $steps;
		}

		try {
			$read    = $this->get( $key );
			$steps[] = $read === $body
				? self::step( 'get', true, 200, null, __( 'Read the test file back.', 'editorialorbit' ) )
				: self::step( 'get', false, 200, 'content_mismatch', __( 'The file read back is different.', 'editorialorbit' ) );
		} catch ( ProviderException $e ) {
			$steps[] = self::failed( 'get', $e );
		}

		$steps[] = self::url_step( 'public_url', $this->public_url( $key ) );
		if ( null !== $cdn_base_url && '' !== $cdn_base_url ) {
			$steps[] = self::url_step( 'cdn', rtrim( $cdn_base_url, '/' ) . '/' . SigV4Signer::encode_key( $key ) );
		}

		try {
			$this->delete( $key );
			$steps[] = self::step( 'delete', true, 204, null, __( 'Deleted the test file.', 'editorialorbit' ) );
		} catch ( ProviderException $e ) {
			$steps[] = self::failed( 'delete', $e );
		}

		return $steps;
	}

	/**
	 * Whether a test passed: put, get and delete, plus the CDN when there is one, else the public URL.
	 *
	 * @param array<int, array<string, mixed>> $steps Steps.
	 */
	public static function passed( array $steps ): bool {
		$by = array();
		foreach ( $steps as $step ) {
			$by[ $step['step'] ] = true === $step['passed'];
		}
		$serve = isset( $by['cdn'] ) ? $by['cdn'] : ( $by['public_url'] ?? false );

		return ( $by['put'] ?? false ) && ( $by['get'] ?? false ) && ( $by['delete'] ?? false ) && $serve;
	}

	/**
	 * A fix hint for an error code.
	 *
	 * @param string|null $code Code.
	 */
	public static function hint( ?string $code ): ?string {
		$hints = array(
			'AccessDenied'          => __( 'Check the key has s3:PutObject, GetObject and DeleteObject on this bucket.', 'editorialorbit' ),
			'NoSuchBucket'          => __( 'Check the bucket name and region.', 'editorialorbit' ),
			'SignatureDoesNotMatch' => __( 'Check the secret and region; for Cloudflare R2 use region auto.', 'editorialorbit' ),
			'InvalidAccessKeyId'    => __( 'Check the access key.', 'editorialorbit' ),
			'RequestTimeTooSkewed'  => __( 'This server\'s clock is wrong. Ask your host to fix it.', 'editorialorbit' ),
			'dns_failure'           => __( 'Check the endpoint address. This server can\'t find it.', 'editorialorbit' ),
			'tls_failure'           => __( 'The endpoint\'s HTTPS certificate isn\'t valid.', 'editorialorbit' ),
			'timeout'               => __( 'The storage service didn\'t answer in time. Try again.', 'editorialorbit' ),
			'public_url'            => __( 'Make the bucket public, or set a CDN URL that can read it.', 'editorialorbit' ),
			'cdn'                   => __( 'Check the CDN URL and that the CDN can read the bucket.', 'editorialorbit' ),
			'incomplete'            => __( 'Fill in the access key, secret, bucket, endpoint and region.', 'editorialorbit' ),
			'secret_unavailable'    => __( 'Re-enter your keys.', 'editorialorbit' ),
		);

		return null === $code ? null : ( $hints[ $code ] ?? null );
	}

	/**
	 * Headers of an upload.
	 *
	 * @param string               $key     Key.
	 * @param array<string, mixed> $options Options.
	 * @param string|null          $path    Local path.
	 * @return array<string, string>
	 */
	private function put_headers( string $key, array $options, ?string $path ): array {
		$type = is_string( $options['content_type'] ?? null ) ? $options['content_type'] : '';
		if ( '' === $type ) {
			$check = wp_check_filetype( null === $path ? $key : $path );
			$type  = is_string( $check['type'] ) && '' !== $check['type'] ? $check['type'] : 'application/octet-stream';
		}

		$headers = array(
			'content-type'  => $type,
			'cache-control' => is_string( $options['cache_control'] ?? null ) ? $options['cache_control'] : $this->config->cache_control,
		);
		if ( $this->config->send_acl ) {
			$headers['x-amz-acl'] = 'private' === ( $options['acl'] ?? '' ) ? 'private' : 'public-read';
		}

		return $headers;
	}

	/**
	 * Upload a big file in 16 MB parts; abort on failure.
	 *
	 * @param string               $key     Key.
	 * @param string               $path    Path.
	 * @param array<string, mixed> $options Options.
	 * @throws ProviderException On failure.
	 */
	private function put_multipart( string $key, string $path, array $options ): StorageObject {
		$start = $this->client->request( 'POST', $key, 'uploads', $this->put_headers( $key, $options, $path ), '' );
		if ( 1 !== preg_match( '#<UploadId>([^<]+)</UploadId>#', $start['body'], $m ) ) {
			throw new ProviderException( 'The multipart upload didn\'t start.', 'multipart_failed' );
		}
		$upload = $m[1];

		$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming a local upload in parts.
		if ( false === $handle ) {
			throw new ProviderException( 'The local file can\'t be read.', 'local_missing' );
		}

		$parts = array();
		try {
			for ( $number = 1; ! feof( $handle ); $number++ ) { // phpcs:ignore Generic.CodeAnalysis.ForLoopWithTestFunctionCall.NotAllowed -- feof must be re-checked each part.
				$chunk = (string) fread( $handle, self::PART_SIZE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- see above.
				if ( '' === $chunk ) {
					break;
				}
				$part             = $this->client->request( 'PUT', $key, 'partNumber=' . $number . '&uploadId=' . rawurlencode( $upload ), array(), $chunk, array( 'timeout' => S3Client::UPLOAD_TIMEOUT ) );
				$parts[ $number ] = (string) ( $part['headers']['etag'] ?? '' );
			}

			$xml = '<CompleteMultipartUpload>';
			foreach ( $parts as $number => $etag ) {
				$xml .= '<Part><PartNumber>' . $number . '</PartNumber><ETag>' . htmlspecialchars( $etag, ENT_XML1, 'UTF-8' ) . '</ETag></Part>';
			}
			$xml .= '</CompleteMultipartUpload>';
			$this->client->request( 'POST', $key, 'uploadId=' . rawurlencode( $upload ), array( 'content-type' => 'application/xml' ), $xml );
		} catch ( ProviderException $e ) {
			try {
				$this->client->request( 'DELETE', $key, 'uploadId=' . rawurlencode( $upload ) );
			} catch ( ProviderException $ignored ) {
				unset( $ignored );
			}
			throw $e;
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- see above.
		}

		return new StorageObject( $key, (int) filesize( $path ), null, (string) hash_file( 'sha256', $path ) );
	}

	/**
	 * Refuse to call out without complete settings.
	 *
	 * @throws ProviderException `secret_unavailable` or `incomplete`.
	 */
	private function guard(): void {
		if ( $this->config->secret_unavailable ) {
			throw new ProviderException( 'Saved keys can\'t be read. Re-enter your keys.', 'secret_unavailable' );
		}
		if ( ! $this->config->is_complete() ) {
			throw new ProviderException( 'Storage settings aren\'t complete.', 'incomplete' );
		}
	}

	/**
	 * Check a URL answers 200.
	 *
	 * @param string $name Step.
	 * @param string $url  URL.
	 * @return array{step: string, passed: bool|null, http_status: int|null, code: string|null, message: string, hint: string|null}
	 */
	private static function url_step( string $name, string $url ): array {
		if ( ! str_starts_with( strtolower( $url ), 'https://' ) || StorageAddress::refused( $url ) ) {
			return self::step( $name, false, null, 'address_refused', __( 'This address points into a private or reserved network, or isn\'t https://, so it wasn\'t checked.', 'editorialorbit' ) );
		}
		$response = wp_safe_remote_head(
			$url,
			array(
				'timeout'     => S3Client::TIMEOUT,
				'sslverify'   => true,
				'redirection' => 0,
				'user-agent'  => ExternalRequests::USER_AGENT . '/' . EORB_VERSION,
			)
		);
		if ( is_wp_error( $response ) ) {
			return self::step( $name, false, null, $name, $response->get_error_message() );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 === $status ) {
			/* translators: %d: HTTP status. */
			return self::step( $name, true, $status, null, sprintf( __( 'The file is reachable (HTTP %d).', 'editorialorbit' ), $status ) );
		}

		/* translators: %d: HTTP status. */
		return self::step( $name, false, $status, $name, sprintf( __( 'The file answered HTTP %d.', 'editorialorbit' ), $status ) );
	}

	/**
	 * A failed step from an exception.
	 *
	 * @param string            $name Step.
	 * @param ProviderException $e    Error.
	 * @return array{step: string, passed: bool|null, http_status: int|null, code: string|null, message: string, hint: string|null}
	 */
	private static function failed( string $name, ProviderException $e ): array {
		return self::step( $name, false, $e->http_status, $e->provider_code, $e->getMessage() );
	}

	/**
	 * A skipped step.
	 *
	 * @param string $name Step.
	 * @return array{step: string, passed: bool|null, http_status: int|null, code: string|null, message: string, hint: string|null}
	 */
	private static function skipped( string $name ): array {
		return array(
			'step'        => $name,
			'passed'      => null,
			'http_status' => null,
			'code'        => 'skipped',
			'message'     => __( 'Skipped', 'editorialorbit' ),
			'hint'        => null,
		);
	}

	/**
	 * One step.
	 *
	 * @param string      $name    Step.
	 * @param bool        $passed  Passed.
	 * @param int|null    $status  HTTP status.
	 * @param string|null $code    Code.
	 * @param string      $message Message.
	 * @return array{step: string, passed: bool|null, http_status: int|null, code: string|null, message: string, hint: string|null}
	 */
	private static function step( string $name, bool $passed, ?int $status, ?string $code, string $message ): array {
		return array(
			'step'        => $name,
			'passed'      => $passed,
			'http_status' => $status,
			'code'        => $code,
			'message'     => $message,
			'hint'        => $passed ? null : self::hint( $code ),
		);
	}
}
// phpcs:enable
