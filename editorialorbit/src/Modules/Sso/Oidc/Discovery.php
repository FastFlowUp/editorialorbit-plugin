<?php
/**
 * OpenID Connect Discovery 1.0: reads `{issuer}/.well-known/openid-configuration`.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Oidc;

use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Sso\Connections\Connection;
use EditorialOrbit\Modules\Sso\Connections\ConnectionRepository;

defined( 'ABSPATH' ) || exit;

/**
 * The document's `issuer` must equal the issuer the admin entered, character for character
 * (EO-SSO-003, TC-SSO-003e); every endpoint must be HTTPS (plain HTTP only on a local site).
 * The result is stored in `eorb_sso_connections.oidc_config` by whoever saves the connection.
 */
class Discovery {

	/**
	 * HTTP client.
	 *
	 * @var Http
	 */
	private Http $http;

	/**
	 * Build.
	 *
	 * @param Http $http HTTP client.
	 */
	public function __construct( Http $http ) {
		$this->http = $http;
	}

	/**
	 * Read and check a provider's discovery document.
	 *
	 * @param string $issuer Issuer as entered.
	 * @return array{issuer: string, authorization_endpoint: string, token_endpoint: string, userinfo_endpoint: string, jwks_uri: string, end_session_endpoint: string, id_token_signing_alg_values_supported: list<string>, fetched_at: string}
	 * @throws RestError `400 eorb_oidc_issuer_mismatch`, `502 eorb_oidc_discovery_failed`.
	 */
	public function fetch( string $issuer ): array {
		$issuer = trim( $issuer );
		if ( ! Http::allowed_url( $issuer ) ) {
			throw new RestError( 'eorb_oidc_discovery_failed', esc_html__( 'Enter the provider\'s issuer address. It must start with https://.', 'editorialorbit' ), 502 );
		}
		$doc = $this->http->get_json( rtrim( $issuer, '/' ) . '/.well-known/openid-configuration' );
		if ( null === $doc ) {
			throw new RestError( 'eorb_oidc_discovery_failed', esc_html__( 'We couldn\'t read the provider\'s settings from this issuer address. Check the address and try again.', 'editorialorbit' ), 502 );
		}
		if ( ! isset( $doc['issuer'] ) || ! is_string( $doc['issuer'] ) || $doc['issuer'] !== $issuer ) {
			throw new RestError(
				'eorb_oidc_issuer_mismatch',
				esc_html__( 'The provider says its issuer is a different address. Copy the issuer exactly as your provider shows it.', 'editorialorbit' ),
				400,
				array( 'issuer' => isset( $doc['issuer'] ) && is_string( $doc['issuer'] ) ? esc_url_raw( $doc['issuer'] ) : '' )
			);
		}

		$config = array(
			'issuer'                                => sanitize_text_field( $issuer ), // Not a URL sanitiser: Entra's shared issuer holds `{tenantid}`.
			'authorization_endpoint'                => self::url( $doc, 'authorization_endpoint', true ),
			'token_endpoint'                        => self::url( $doc, 'token_endpoint', true ),
			'userinfo_endpoint'                     => self::url( $doc, 'userinfo_endpoint', false ),
			'jwks_uri'                              => self::url( $doc, 'jwks_uri', true ),
			'end_session_endpoint'                  => self::url( $doc, 'end_session_endpoint', false ),
			'id_token_signing_alg_values_supported' => array_values( array_filter( array_map( static fn( $alg ): string => is_string( $alg ) ? sanitize_text_field( $alg ) : '', (array) ( $doc['id_token_signing_alg_values_supported'] ?? array() ) ) ) ),
			'fetched_at'                            => gmdate( 'Y-m-d H:i:s' ),
		);

		return $config;
	}

	/**
	 * The stored configuration of a connection, read from the issuer once when missing.
	 *
	 * @param Connection $connection Connection.
	 * @return array<string, mixed>
	 * @throws RestError When it can't be read.
	 */
	public function for_connection( Connection $connection ): array {
		$config = $connection->json( 'oidc_config' );
		if ( isset( $config['jwks_uri'], $config['token_endpoint'], $config['authorization_endpoint'] ) && '' !== $config['jwks_uri'] ) {
			return $config;
		}
		$config = $this->fetch( $connection->str( 'idp_entity_id' ) );
		( new ConnectionRepository( 'network' === $connection->scope() ) )->update( $connection->id(), array( 'oidc_config' => $config ) );

		return $config;
	}

	/**
	 * One endpoint from the document.
	 *
	 * @param array<mixed> $doc      Document.
	 * @param string       $key      Key.
	 * @param bool         $required Whether it must be there.
	 * @throws RestError `502 eorb_oidc_discovery_failed` when a required one is missing or not HTTPS.
	 */
	private static function url( array $doc, string $key, bool $required ): string {
		$value = isset( $doc[ $key ] ) && is_string( $doc[ $key ] ) ? esc_url_raw( $doc[ $key ], array( 'http', 'https' ) ) : '';
		if ( '' === $value && ! $required ) {
			return '';
		}
		if ( ! Http::allowed_url( $value ) ) {
			throw new RestError(
				'eorb_oidc_discovery_failed',
				/* translators: %s: setting name from the provider's document, e.g. "jwks_uri". */
				esc_html( sprintf( __( 'The provider\'s settings are missing a secure %s.', 'editorialorbit' ), $key ) ),
				502
			);
		}

		return $value;
	}
}
