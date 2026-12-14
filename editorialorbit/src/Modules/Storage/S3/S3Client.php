<?php
/**
 * Signed HTTPS requests to an S3-compatible API (providers.md §2.4).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Storage\S3;

use EditorialOrbit\Core\Security\ExternalRequests;
use EditorialOrbit\Modules\Storage\StorageConfig;
use EditorialOrbit\Providers\Contracts\ProviderException;
use WP_Error;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- provider messages, never printed as HTML.

/**
 * Every request is SigV4-signed and sent with `wp_safe_remote_request()` over HTTPS with
 * `sslverify` on (STO rule 6). Errors become ProviderException with the S3 `<Code>`, or
 * `dns_failure`, `tls_failure`, `timeout`, `http_error` for transport errors.
 */
class S3Client {

	public const TIMEOUT        = 30;
	public const UPLOAD_TIMEOUT = 120;

	/**
	 * Signer.
	 *
	 * @var SigV4Signer
	 */
	private SigV4Signer $signer;

	/**
	 * Seconds to add to the clock after a `RequestTimeTooSkewed`.
	 *
	 * @var int
	 */
	private int $skew = 0;

	/**
	 * Build a client.
	 *
	 * @param StorageConfig $config Settings.
	 */
	public function __construct( private StorageConfig $config ) {
		$this->signer = new SigV4Signer( $config->access_key, $config->secret, $config->region );
	}

	/**
	 * The settings.
	 */
	public function config(): StorageConfig {
		return $this->config;
	}

	/**
	 * URL of an object (or the bucket when `$key` is empty).
	 *
	 * @param string $key   Object key.
	 * @param string $query Query string without `?`.
	 */
	public function url( string $key, string $query = '' ): string {
		return $this->config->bucket_url() . '/' . SigV4Signer::encode_key( $key ) . ( '' === $query ? '' : '?' . $query );
	}

	/**
	 * Presigned URL.
	 *
	 * @param string $key Object key.
	 * @param int    $ttl Seconds.
	 */
	public function presign( string $key, int $ttl ): string {
		return $this->signer->presign( 'GET', $this->url( $key ), $ttl, time() + $this->skew );
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- every throw below is a ProviderException.
	/**
	 * Send one request.
	 *
	 * @param string                $method  Method.
	 * @param string                $key     Object key ('' for the bucket).
	 * @param string                $query   Query string.
	 * @param array<string, string> $headers Extra headers.
	 * @param string|null           $body    Body.
	 * @param array<string, mixed>  $args    Extra HTTP args (`stream`, `filename`, `timeout`).
	 * @return array{status: int, headers: array<string, string>, body: string}
	 * @throws ProviderException On transport errors and non-2xx answers (404 on HEAD is returned).
	 * @throws ProviderException `RequestTimeTooSkewed` when the clock is still wrong after a retry.
	 */
	public function request( string $method, string $key, string $query = '', array $headers = array(), ?string $body = null, array $args = array() ): array {
		$url = $this->url( $key, $query );
		if ( ! str_starts_with( $url, 'https://' ) ) {
			throw new ProviderException( 'Storage requests must use https://.', 'insecure_endpoint' );
		}
		if ( StorageAddress::refused( $url ) ) {
			throw new ProviderException( 'The storage address points into a private or reserved network, so nothing is sent there.', 'address_refused' );
		}

		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			$hash   = null === $body ? SigV4Signer::EMPTY_SHA256 : hash( 'sha256', $body );
			$signed = $this->signer->sign( $method, $url, $headers, $hash, time() + $this->skew );

			$http = array(
				'method'      => $method,
				'headers'     => $signed,
				'timeout'     => (float) ( $args['timeout'] ?? self::TIMEOUT ),
				'sslverify'   => true,
				'redirection' => 0,
				'user-agent'  => ExternalRequests::USER_AGENT . '/' . EORB_VERSION,
				'stream'      => ! empty( $args['stream'] ),
			);
			if ( null !== $body ) {
				$http['body'] = $body;
			}
			if ( isset( $args['filename'] ) && is_string( $args['filename'] ) ) {
				$http['filename'] = $args['filename'];
			}
			$response = wp_safe_remote_request( $url, $http );

			if ( $response instanceof WP_Error ) {
				throw self::transport_error( $response );
			}

			$status  = (int) wp_remote_retrieve_response_code( $response );
			$content = (string) wp_remote_retrieve_body( $response );
			if ( ! empty( $args['stream'] ) && $status >= 300 && is_string( $args['filename'] ?? null ) && is_file( $args['filename'] ) ) {
				$content = (string) file_get_contents( $args['filename'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the error document the stream wrote.
				wp_delete_file( $args['filename'] );
			}
			$out = array(
				'status'  => $status,
				'headers' => self::headers( $response ),
				'body'    => $content,
			);

			if ( $status >= 200 && $status < 300 ) {
				return $out;
			}
			if ( 'HEAD' === $method && 404 === $status ) {
				return $out;
			}

			$code = self::error_code( $content, $status );
			if ( 'RequestTimeTooSkewed' === $code && 0 === $attempt ) {
				$server = strtotime( (string) ( $out['headers']['date'] ?? '' ) );
				if ( false !== $server ) {
					$this->skew = $server - time();
					continue;
				}
			}

			throw new ProviderException( self::error_message( $content, $code, $status ), $code, $status, $status >= 500 || 'SlowDown' === $code );
		}

		throw new ProviderException( 'The clock on this server is wrong.', 'RequestTimeTooSkewed' );
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber

	/**
	 * Lower-case response headers.
	 *
	 * @param array<string, mixed>|mixed $response Response.
	 * @return array<string, string>
	 */
	private static function headers( $response ): array {
		$out     = array();
		$headers = wp_remote_retrieve_headers( $response );
		if ( is_object( $headers ) && method_exists( $headers, 'getAll' ) ) {
			$headers = $headers->getAll();
		}
		foreach ( is_array( $headers ) ? $headers : array() as $name => $value ) {
			$out[ strtolower( (string) $name ) ] = is_array( $value ) ? (string) end( $value ) : (string) $value;
		}

		return $out;
	}

	/**
	 * The S3 `<Code>` of an error document, or a code from the status.
	 *
	 * @param string $body   Body.
	 * @param int    $status Status.
	 */
	public static function error_code( string $body, int $status ): string {
		if ( 1 === preg_match( '#<Code>([^<]+)</Code>#', $body, $m ) ) {
			return trim( $m[1] );
		}
		switch ( $status ) {
			case 403:
				return 'AccessDenied';
			case 404:
				return 'NoSuchKey';
		}

		return 'http_' . $status;
	}

	/**
	 * A plain message for an error.
	 *
	 * @param string $body   Body.
	 * @param string $code   Code.
	 * @param int    $status Status.
	 */
	private static function error_message( string $body, string $code, int $status ): string {
		if ( 1 === preg_match( '#<Message>([^<]+)</Message>#', $body, $m ) ) {
			return sanitize_text_field( $m[1] );
		}

		/* translators: 1: error code, 2: HTTP status. */
		return sprintf( __( 'Storage answered %1$s (HTTP %2$d).', 'editorialorbit' ), $code, $status );
	}

	/**
	 * A transport error as a ProviderException.
	 *
	 * @param WP_Error $error Error.
	 */
	private static function transport_error( WP_Error $error ): ProviderException {
		$message = $error->get_error_message();
		$lower   = strtolower( $message );
		$code    = 'http_error';
		if ( str_contains( $lower, 'resolve' ) || str_contains( $lower, 'curl error 6' ) || str_contains( $lower, 'a valid url was not provided' ) ) {
			$code = 'dns_failure';
		} elseif ( str_contains( $lower, 'ssl' ) || str_contains( $lower, 'certificate' ) || str_contains( $lower, 'tls' ) ) {
			$code = 'tls_failure';
		} elseif ( str_contains( $lower, 'timed out' ) || str_contains( $lower, 'timeout' ) ) {
			$code = 'timeout';
		}

		return new ProviderException( sanitize_text_field( $message ), $code, null, 'timeout' === $code || 'http_error' === $code );
	}
}
// phpcs:enable
