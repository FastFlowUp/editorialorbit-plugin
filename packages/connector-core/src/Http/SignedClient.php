<?php
/**
 * Sends signed requests to a peer and checks its signed answer.
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Http;

use Closure;
use EditorialOrbit\ConnectorCore\Crypto\KeyPair;
use EditorialOrbit\ConnectorCore\Signing\Headers;
use EditorialOrbit\ConnectorCore\Signing\NonceStore;
use EditorialOrbit\ConnectorCore\Signing\Signer;
use EditorialOrbit\ConnectorCore\Signing\Verifier;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Used by a site (pair/complete, revoke, webhooks) and, from M2-T34, by the main site's
 * `MasterClient`. The body is JSON; the six `X-EO-*` headers come from Signer, plus any extra
 * headers (`X-EO-Site-UUID`, `X-EO-Site-Url`, …). Requests go through `wp_safe_remote_request`;
 * the peer's own host and port are allowed for this one request, because the person who pasted
 * the signed pairing code chose that peer (so local `*.test` sites work in development). When the
 * peer's public key is given, an answer whose signature doesn't verify becomes
 * `502 eorb_connector_bad_response`; no answer at all is `502 eorb_connector_unreachable`.
 */
final class SignedClient {

	public const TIMEOUT = 15;

	/**
	 * Largest answer read from a peer, in bytes (R701).
	 */
	public const MAX_RESPONSE_BYTES = 8388608;

	/**
	 * Signing key pair.
	 *
	 * @var KeyPair
	 */
	private KeyPair $keys;

	/**
	 * Current Unix time.
	 *
	 * @var Closure(): int
	 */
	private Closure $clock;

	/**
	 * `X-EO-Environment` to send, or null (instances.md §5).
	 *
	 * @var string|null
	 */
	private ?string $environment = null;

	/**
	 * Whether the peer advertises `features: ["env"]`, so the environment is signed.
	 *
	 * @var bool
	 */
	private bool $sign_environment = false;

	/**
	 * `X-EO-Install-Id` to send (the main site's), or null.
	 *
	 * @var string|null
	 */
	private ?string $install_id = null;

	/**
	 * Build a client.
	 *
	 * @param KeyPair      $keys  The sender's keys.
	 * @param Closure|null $clock Returns Unix time; `time()` when null.
	 * @phpstan-param (Closure(): int)|null $clock
	 */
	public function __construct( KeyPair $keys, ?Closure $clock = null ) {
		$this->keys  = $keys;
		$this->clock = $clock ?? static fn(): int => time();
	}

	/**
	 * A client that also sends the sender's environment and install ID (EO-HUB-019,
	 * EO-HUB-020). The environment is signed only when the peer advertises
	 * `features: ["env"]` in its health; an older peer gets it unsigned (TC-HUB-019h).
	 *
	 * @param string      $environment      The sender's environment.
	 * @param string|null $install_id       The main site's install ID.
	 * @param bool        $sign_environment Whether the peer supports the `env:` line.
	 */
	public function with_identity( string $environment, ?string $install_id, bool $sign_environment ): self {
		$client                   = clone $this;
		$client->environment      = $environment;
		$client->install_id       = $install_id;
		$client->sign_environment = $sign_environment;

		return $client;
	}

	/**
	 * Sign a request without sending it: what the publishing relay forwards unchanged (R612).
	 * `headers` are the `X-EO-*` headers only (the signature set, the environment, the install
	 * ID and any `X-EO-*` extra header).
	 *
	 * @param string                $method        HTTP method.
	 * @param string                $route         Route.
	 * @param array<mixed>|null     $body          JSON body, or null for none.
	 * @param array<string, string> $extra_headers More headers (only `X-EO-*` ones are kept).
	 * @param array<mixed>          $query         Query parameters.
	 * @return array{method: string, path: string, query: array<mixed>, headers: array<string, string>, body: string}
	 */
	public function prepare( string $method, string $route, ?array $body, array $extra_headers = array(), array $query = array() ): array {
		$raw    = null === $body ? '' : (string) wp_json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$signer = new Signer( $this->keys, $this->clock );
		$signed = $signer->sign_request( $method, $route, $query, $raw, $this->environment, $this->sign_environment );
		if ( null !== $this->install_id && '' !== $this->install_id ) {
			$signed[ Headers::INSTALL_ID ] = $this->install_id;
		}
		foreach ( $extra_headers as $name => $value ) {
			if ( 1 === preg_match( '/^x-eo-/i', (string) $name ) && ! isset( $signed[ $name ] ) ) {
				$signed[ (string) $name ] = (string) $value;
			}
		}

		return array(
			'method'  => strtoupper( $method ),
			'path'    => $route,
			'query'   => $query,
			'headers' => $signed,
			'body'    => $raw,
		);
	}

	/**
	 * Send a request.
	 *
	 * @param string                $method          HTTP method.
	 * @param string                $api_root        Peer's REST root.
	 * @param string                $route           Route, e.g. Endpoint::MASTER_WEBHOOKS.
	 * @param array<mixed>|null     $body            JSON body, or null for none.
	 * @param string|null           $peer_public_key Peer's public key to verify the answer with.
	 * @param array<string, string> $extra_headers   More headers.
	 * @param array<mixed>          $query           Query parameters.
	 * @param int                   $timeout         Seconds.
	 */
	public function send( string $method, string $api_root, string $route, ?array $body, ?string $peer_public_key, array $extra_headers = array(), array $query = array(), int $timeout = self::TIMEOUT ): Reply|WP_Error {
		$prepared = $this->prepare( $method, $route, $body, $extra_headers, $query );
		$raw      = $prepared['body'];
		$signed   = $prepared['headers'];
		$headers  = $signed + $extra_headers + array(
			'Content-Type' => 'application/json; charset=utf-8',
			'Accept'       => 'application/json',
		);

		$url   = Endpoint::url( $api_root, $route, $query );
		$allow = self::allow_peer( $url );

		$args = array(
			'method'              => strtoupper( $method ),
			'headers'             => $headers,
			'timeout'             => (float) $timeout,
			'redirection'         => 0,
			'user-agent'          => 'EditorialOrbit-Connector/' . \EditorialOrbit\ConnectorCore\Version::VERSION,
			// A peer can't make this site hold a huge answer in memory; a cut answer fails its
			// signature check (R701).
			'limit_response_size' => self::MAX_RESPONSE_BYTES,
		);
		if ( '' !== $raw ) {
			$args['body'] = $raw;
		}

		$response = wp_safe_remote_request( $url, $args );

		$allow();

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'eorb_connector_unreachable', $response->get_error_message(), array( 'status' => 502 ) );
		}

		$status       = (int) wp_remote_retrieve_response_code( $response );
		$reply_body   = (string) wp_remote_retrieve_body( $response );
		$raw_headers  = wp_remote_retrieve_headers( $response );
		$list         = is_object( $raw_headers ) && method_exists( $raw_headers, 'getAll' ) ? $raw_headers->getAll() : (array) $raw_headers;
		$reply_header = array();
		foreach ( $list as $name => $value ) {
			$reply_header[ strtolower( (string) $name ) ] = is_array( $value ) ? (string) reset( $value ) : (string) $value;
		}

		$verified = false;
		if ( null !== $peer_public_key ) {
			$check    = ( new Verifier( static fn(): ?string => null, NonceStore::memory(), $this->clock ) )
				->verify_response( $status, $route, $signed[ Headers::NONCE ], $reply_body, $reply_header, $peer_public_key );
			$verified = ! ( $check instanceof \EditorialOrbit\ConnectorCore\Signing\SignatureError );
			if ( ! $verified && $status >= 200 && $status < 300 ) {
				return new WP_Error( 'eorb_connector_bad_response', 'The answer was not signed by the paired site.', array( 'status' => 502 ) );
			}
		}

		return new Reply( $status, json_decode( $reply_body, true ), $reply_body, $reply_header, $verified );
	}

	/**
	 * Allow the peer's host and port for one request; returns the undo callable.
	 *
	 * @param string $url Request URL.
	 * @return Closure(): void
	 */
	private static function allow_peer( string $url ): Closure {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$port = (int) wp_parse_url( $url, PHP_URL_PORT );

		$external = static fn( $is_external, $checked_host = '' ): bool => $is_external || strtolower( (string) $checked_host ) === $host;
		$ports    = static function ( $allowed ) use ( $port ): array {
			$allowed = is_array( $allowed ) ? $allowed : array( 80, 443, 8080 );
			if ( $port > 0 ) {
				$allowed[] = $port;
			}
			return $allowed;
		};

		add_filter( 'http_request_host_is_external', $external, 10, 2 );
		add_filter( 'http_allowed_safe_ports', $ports );

		return static function () use ( $external, $ports ): void {
			remove_filter( 'http_request_host_is_external', $external, 10 );
			remove_filter( 'http_allowed_safe_ports', $ports );
		};
	}
}
