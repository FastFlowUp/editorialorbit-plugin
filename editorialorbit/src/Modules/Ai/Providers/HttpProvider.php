<?php
/**
 * Shared HTTP plumbing for the AI providers that call a vendor API with the customer's key.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Ai\Providers;

use Closure;
use EditorialOrbit\Providers\Contracts\AiProvider;
use EditorialOrbit\Providers\Contracts\AiUsage;
use EditorialOrbit\Providers\Contracts\ProviderException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- provider errors become REST errors sent as JSON.

/**
 * Calls go through `wp_safe_remote_request()` over HTTPS with the request's timeout (60 s,
 * AI rule 6), so `EORB_DISABLE_EXTERNAL_REQUESTS` and `pre_http_request` (the test mocks) see
 * them. Error texts are cleaned of anything key-like before anyone sees them (security.md §2).
 */
abstract class HttpProvider implements AiProvider {

	/**
	 * Usage of the last call, also after a failed but billed call.
	 *
	 * @var AiUsage
	 */
	protected AiUsage $last_usage;

	/**
	 * `fn( int $seconds ): void` (tests skip the wait).
	 *
	 * @var Closure
	 * @phpstan-var Closure(int): void
	 */
	protected Closure $sleep;

	/**
	 * Build the provider.
	 *
	 * @param Closure      $key    `fn(): string` the key (constant → saved → '').
	 * @param Closure      $effort `fn( string $feature ): string` effort for a feature.
	 * @param Closure|null $sleep  `fn( int $seconds ): void`.
	 * @phpstan-param Closure(): string $key
	 * @phpstan-param Closure(string): string $effort
	 * @phpstan-param (Closure(int): void)|null $sleep
	 */
	public function __construct( protected Closure $key, protected Closure $effort, ?Closure $sleep = null ) {
		$this->last_usage = new AiUsage( 0, 0, 0.0 );
		$this->sleep      = $sleep ?? static function ( int $seconds ): void {
			sleep( $seconds );
		};
	}

	/**
	 * Usage of the last complete() call.
	 */
	public function usage(): AiUsage {
		return $this->last_usage;
	}

	/**
	 * Configured: a key is there (and readable).
	 */
	public function is_available(): bool {
		try {
			return '' !== ( $this->key )();
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/**
	 * The key, or `auth` when there is none and `secret_unavailable` when it can't be read.
	 *
	 * @throws ProviderException When there's no usable key.
	 */
	protected function require_key(): string {
		try {
			$key = ( $this->key )();
		} catch ( \Throwable $error ) {
			throw new ProviderException( __( 'Re-enter your keys: the saved key can\'t be read on this site any more.', 'editorialorbit' ), 'secret_unavailable' );
		}
		if ( '' === $key ) {
			throw new ProviderException( __( 'Add an API key in Settings › AI first.', 'editorialorbit' ), 'auth' );
		}

		return $key;
	}

	/**
	 * One HTTPS request with a JSON body; the decoded answer.
	 *
	 * @param string                    $method  Method.
	 * @param string                    $url     URL.
	 * @param array<string, string>     $headers Headers.
	 * @param array<string, mixed>|null $body    JSON body.
	 * @param int                       $timeout Seconds.
	 * @return array{status: int, headers: array<string, string>, body: array<string, mixed>|null, raw: string}
	 * @throws ProviderException `timeout`, `network`, `external_requests_disabled`.
	 */
	protected function http( string $method, string $url, array $headers, ?array $body, int $timeout ): array {
		$args = array(
			'method'      => $method,
			'timeout'     => $timeout,
			'redirection' => 0,
			'sslverify'   => true,
			'headers'     => $headers + array( 'Content-Type' => 'application/json' ),
			'user-agent'  => 'EditorialOrbit/' . ( defined( 'EORB_VERSION' ) ? EORB_VERSION : 'dev' ) . '; ' . home_url( '/' ),
		);
		if ( null !== $body ) {
			$args['body'] = (string) wp_json_encode( $body );
		}

		$response = wp_safe_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			$code    = (string) $response->get_error_code();
			$message = $response->get_error_message();
			if ( 'eorb_external_requests_disabled' === $code ) {
				throw new ProviderException( __( 'Outgoing requests are turned off on this site (EORB_DISABLE_EXTERNAL_REQUESTS).', 'editorialorbit' ), 'external_requests_disabled' );
			}
			if ( false !== stripos( $message, 'timed out' ) || false !== stripos( $message, 'timeout' ) ) {
				throw new ProviderException( __( 'The AI provider took too long to answer.', 'editorialorbit' ), 'timeout', null, true );
			}
			throw new ProviderException( self::redact( $message ), 'network', null, true );
		}

		$raw     = (string) wp_remote_retrieve_body( $response );
		$decoded = json_decode( $raw, true );
		$headers = array();
		foreach ( (array) wp_remote_retrieve_headers( $response ) as $name => $value ) {
			$headers[ strtolower( (string) $name ) ] = is_array( $value ) ? (string) reset( $value ) : (string) $value;
		}

		return array(
			'status'  => (int) wp_remote_retrieve_response_code( $response ),
			'headers' => $headers,
			'body'    => is_array( $decoded ) ? $decoded : null,
			'raw'     => $raw,
		);
	}

	/**
	 * The ProviderException for an HTTP error answer.
	 *
	 * @param int    $status  HTTP status.
	 * @param string $message The vendor's message.
	 */
	protected static function http_error( int $status, string $message ): ProviderException {
		$message = '' !== $message ? self::redact( $message ) : __( 'The AI provider returned an error.', 'editorialorbit' );

		return match ( true ) {
			401 === $status, 403 === $status => new ProviderException( $message, 'auth', $status ),
			429 === $status                  => new ProviderException( $message, 'rate_limited', $status, true ),
			$status >= 500                   => new ProviderException( $message, 'overloaded', $status, true ),
			default                          => new ProviderException( $message, 'bad_request', $status ),
		};
	}

	/**
	 * Remove anything key-like (security.md §2).
	 *
	 * @param string $text Text.
	 */
	public static function redact( string $text ): string {
		$text = (string) preg_replace( '/(sk-[A-Za-z0-9_-]{8,}|AKIA[0-9A-Z]{16})/', '[redacted]', $text );

		return mb_substr( wp_strip_all_tags( $text ), 0, 300 );
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
