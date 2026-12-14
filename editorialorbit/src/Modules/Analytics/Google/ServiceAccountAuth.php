<?php
/**
 * Service-account sign-in: a JWT signed with the key (RS256) swapped for an access token
 * (analytics.md §2, EO-ANA-002).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Google;

use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * The key file is checked before it is stored: `type = service_account`, `client_email` and
 * `private_key` (TC-ANA-002g).
 */
class ServiceAccountAuth {

	/**
	 * Build the auth.
	 *
	 * @param GoogleHttp $http HTTP.
	 */
	public function __construct( private GoogleHttp $http ) {}

	/**
	 * The key's fields when it is a usable service-account key, otherwise null.
	 *
	 * @param string $json Key file contents.
	 * @return array{client_email: string, private_key: string, token_uri: string}|null
	 */
	public static function parse( string $json ): ?array {
		$key = Json::decode_or( $json, null );
		if ( ! is_array( $key ) || 'service_account' !== ( $key['type'] ?? null ) ) {
			return null;
		}
		$email   = $key['client_email'] ?? null;
		$private = $key['private_key'] ?? null;
		if ( ! is_string( $email ) || ! is_email( $email ) || ! is_string( $private ) || ! str_contains( $private, 'PRIVATE KEY' ) ) {
			return null;
		}
		$uri = is_string( $key['token_uri'] ?? null ) && str_starts_with( $key['token_uri'], 'https://' ) ? $key['token_uri'] : OAuthClient::TOKEN_URL;

		return array(
			'client_email' => $email,
			'private_key'  => $private,
			'token_uri'    => $uri,
		);
	}

	/**
	 * An access token for the key.
	 *
	 * @param string   $json Key file contents.
	 * @param int|null $now  Now.
	 * @return array{access_token: string, expires_in: int}
	 * @throws GoogleError When the key is unusable or Google refuses it (reconnect).
	 */
	public function token( string $json, ?int $now = null ): array {
		$key = self::parse( $json );
		if ( null === $key ) {
			throw new GoogleError( __( 'The service account key isn\'t valid.', 'editorialorbit' ), 400, 'invalid_service_account', true ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not HTML output.
		}

		$body = $this->http->request(
			'POST',
			$key['token_uri'],
			null,
			null,
			array(
				'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
				'assertion'  => self::jwt( $key, $now ?? time() ),
			)
		);

		return array(
			'access_token' => is_string( $body['access_token'] ?? null ) ? $body['access_token'] : '',
			'expires_in'   => (int) ( $body['expires_in'] ?? 3600 ),
		);
	}

	/**
	 * The signed JWT assertion.
	 *
	 * @param array{client_email: string, private_key: string, token_uri: string} $key Key.
	 * @param int                                                                 $now Issued at.
	 * @throws GoogleError When the private key can't sign.
	 */
	public static function jwt( array $key, int $now ): string {
		$header = OAuthClient::base64url(
			Json::encode(
				array(
					'alg' => 'RS256',
					'typ' => 'JWT',
				)
			)
		);
		$claims = OAuthClient::base64url(
			Json::encode(
				array(
					'iss'   => $key['client_email'],
					'scope' => implode( ' ', OAuthClient::SCOPES ),
					'aud'   => $key['token_uri'],
					'iat'   => $now,
					'exp'   => $now + 3600,
				)
			)
		);

		$signature = '';
		$private   = openssl_pkey_get_private( $key['private_key'] );
		if ( false === $private || ! openssl_sign( $header . '.' . $claims, $signature, $private, OPENSSL_ALGO_SHA256 ) ) {
			throw new GoogleError( __( 'The service account\'s private key can\'t sign requests.', 'editorialorbit' ), 400, 'invalid_service_account', true ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not HTML output.
		}

		return $header . '.' . $claims . '.' . OAuthClient::base64url( $signature );
	}
}
