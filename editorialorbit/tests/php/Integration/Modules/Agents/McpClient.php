<?php
/**
 * Stub MCP client for the integration tests: JSON-RPC 2.0 over Streamable HTTP to
 * `POST /wp-json/editorialorbit/v1/mcp`, in the modern (2026-07-28) or legacy shape.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Agents;

use WP_REST_Request;
use WP_REST_Response;

/**
 * Sends requests straight to the REST server, as an HTTP client would: headers, raw body.
 */
final class McpClient {

	/**
	 * Next request ID.
	 *
	 * @var int
	 */
	private int $next = 1;

	/**
	 * Build the client.
	 *
	 * @param string      $authorization `Bearer …` or `Basic …` ('' for none).
	 * @param string      $version       Protocol version.
	 * @param string|null $origin        Origin header.
	 */
	public function __construct( public string $authorization = '', public string $version = '2026-07-28', public ?string $origin = null ) {
	}

	/**
	 * Whether the client speaks the stateless revision.
	 */
	public function modern(): bool {
		return '2026-07-28' === $this->version;
	}

	/**
	 * Send a request (or a notification with `$notification`).
	 *
	 * @param string                $method       Method.
	 * @param array<string, mixed>  $params       Params.
	 * @param bool                  $notification No ID.
	 * @param array<string, string> $headers     Extra or overriding headers.
	 */
	public function send( string $method, array $params = array(), bool $notification = false, array $headers = array() ): WP_REST_Response {
		$message = array(
			'jsonrpc' => '2.0',
			'method'  => $method,
		);
		if ( ! $notification ) {
			$message['id'] = $this->next++;
		}
		if ( $this->modern() ) {
			$params['_meta'] = array(
				'io.modelcontextprotocol/protocolVersion' => $this->version,
				'io.modelcontextprotocol/clientInfo'      => array(
					'name'    => 'eo-stub',
					'version' => '1.0',
				),
				'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
			);
		}
		if ( array() !== $params ) {
			$message['params'] = $params;
		}
		$base = array(
			'Content-Type' => 'application/json',
			'Accept'       => 'application/json, text/event-stream',
		);
		if ( 'initialize' !== $method ) {
			$base['MCP-Protocol-Version'] = $this->version;
		}
		if ( $this->modern() ) {
			$base['Mcp-Method'] = $method;
			if ( 'tools/call' === $method ) {
				$base['Mcp-Name'] = (string) ( $params['name'] ?? '' );
			}
		}

		return $this->raw( 'POST', (string) wp_json_encode( $message ), $headers + $base );
	}

	/**
	 * `tools/call`.
	 *
	 * @param string               $tool Tool.
	 * @param array<string, mixed> $args Arguments.
	 */
	public function call( string $tool, array $args = array() ): WP_REST_Response {
		return $this->send(
			'tools/call',
			array(
				'name'      => $tool,
				'arguments' => array() === $args ? new \stdClass() : $args,
			)
		);
	}

	/**
	 * A raw HTTP request to the MCP route.
	 *
	 * @param string                $method  HTTP method.
	 * @param string                $body    Body.
	 * @param array<string, string> $headers Headers.
	 */
	public function raw( string $method, string $body, array $headers = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/editorialorbit/v1/mcp' );
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}
		if ( '' !== $this->authorization ) {
			$request->set_header( 'Authorization', $this->authorization );
		}
		if ( null !== $this->origin ) {
			$request->set_header( 'Origin', $this->origin );
		}
		$request->set_body( $body );

		// A new HTTP request: nobody signed in, no agent remembered.
		\EditorialOrbit\Plugin::instance()->container()->get( \EditorialOrbit\Modules\Agents\AgentContext::class )->reset();
		wp_set_current_user( 0 );

		$server   = rest_get_server();
		$response = $server->dispatch( $request );

		return rest_ensure_response(
			apply_filters(
				'rest_post_dispatch', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook, as the REST server runs it.
				$response,
				$server,
				$request
			)
		);
	}
}
