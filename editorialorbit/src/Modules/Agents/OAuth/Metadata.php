<?php
/**
 * OAuth discovery documents (RFC 9728, RFC 8414) and the addresses agents use (agents.md §4.2).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents\OAuth;

use EditorialOrbit\Modules\Agents\AgentsSettings;
use WP;

defined( 'ABSPATH' ) || exit;

/**
 * `/.well-known/oauth-protected-resource` (and the path-suffixed form for the MCP address) and
 * `/.well-known/oauth-authorization-server` are answered on `parse_request` from the requested
 * path, so they work without flushing rewrite rules (R511). With OAuth off they are `404`.
 */
class Metadata {

	public const SCOPE = 'eo:agent';

	/**
	 * Build the documents.
	 *
	 * @param AgentsSettings $settings Settings.
	 */
	public function __construct( private AgentsSettings $settings ) {
	}

	/**
	 * The MCP address (the OAuth resource and token audience).
	 */
	public static function mcp_url(): string {
		return rest_url( 'editorialorbit/v1/mcp' );
	}

	/**
	 * The issuer: the site's home address without a trailing slash.
	 */
	public static function issuer(): string {
		return untrailingslashit( home_url() );
	}

	/**
	 * Where the protected-resource document is.
	 */
	public static function resource_metadata_url(): string {
		return home_url( '/.well-known/oauth-protected-resource' );
	}

	/**
	 * RFC 9728 protected-resource metadata.
	 *
	 * @return array<string, mixed>
	 */
	public function protected_resource(): array {
		return array(
			'resource'                 => self::mcp_url(),
			'authorization_servers'    => array( self::issuer() ),
			'bearer_methods_supported' => array( 'header' ),
			'scopes_supported'         => array( self::SCOPE ),
			'resource_name'            => 'EditorialOrbit',
		);
	}

	/**
	 * RFC 8414 authorization-server metadata.
	 *
	 * @return array<string, mixed>
	 */
	public function server(): array {
		return array(
			'issuer'                                     => self::issuer(),
			'authorization_endpoint'                     => admin_url( 'admin.php?page=eorb-agent-connect' ),
			'token_endpoint'                             => rest_url( 'editorialorbit/v1/oauth/token' ),
			'registration_endpoint'                      => rest_url( 'editorialorbit/v1/oauth/register' ),
			'revocation_endpoint'                        => rest_url( 'editorialorbit/v1/oauth/revoke' ),
			'response_types_supported'                   => array( 'code' ),
			'grant_types_supported'                      => array( 'authorization_code', 'refresh_token' ),
			'code_challenge_methods_supported'           => array( 'S256' ),
			'token_endpoint_auth_methods_supported'      => array( 'none' ),
			'revocation_endpoint_auth_methods_supported' => array( 'none' ),
			'scopes_supported'                           => array( self::SCOPE ),
			'client_id_metadata_document_supported'      => true,
			'authorization_response_iss_parameter_supported' => true,
		);
	}

	/**
	 * The document for a requested path, or null when the path isn't one.
	 *
	 * @param string $path Path relative to the site root.
	 * @return array{status: int, body: array<string, mixed>}|null
	 */
	public function document( string $path ): ?array {
		$path = trim( $path, '/' );
		if ( str_starts_with( $path, '.well-known/oauth-protected-resource' ) ) {
			$body = $this->protected_resource();
		} elseif ( '.well-known/oauth-authorization-server' === $path || str_starts_with( $path, '.well-known/oauth-authorization-server/' ) ) {
			$body = $this->server();
		} else {
			return null;
		}
		if ( ! $this->settings->auth()['oauth'] || $this->settings->is_off() ) {
			return array(
				'status' => 404,
				'body'   => array( 'error' => 'not_found' ),
			);
		}

		return array(
			'status' => 200,
			'body'   => $body,
		);
	}

	/**
	 * `parse_request`: serve the documents.
	 *
	 * @param WP $wp The request.
	 */
	public function serve( WP $wp ): void {
		$document = $this->document( (string) $wp->request );
		if ( null === $document ) {
			return;
		}

		status_header( $document['status'] );
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Access-Control-Allow-Origin: *' ); // Public discovery documents (RFC 8414 §3).
		echo wp_json_encode( $document['body'], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
		exit;
	}
}
