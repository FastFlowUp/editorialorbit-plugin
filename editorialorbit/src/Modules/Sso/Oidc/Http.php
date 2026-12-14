<?php
/**
 * Outbound requests to an OpenID provider: WordPress's HTTP API, HTTPS only, small and quick.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Oidc;

defined( 'ABSPATH' ) || exit;

/**
 * `wp_safe_remote_*` (no internal addresses) everywhere except the `local` environment type,
 * where a provider on localhost (the Keycloak test realm) must work and plain `http://` is
 * allowed. Answers over 1 MB are refused.
 */
class Http {

	public const TIMEOUT = 10;
	public const MAX     = 1048576;

	/**
	 * Whether this is a local development site.
	 */
	public static function is_local(): bool {
		return 'local' === wp_get_environment_type();
	}

	/**
	 * Whether an address may be called (HTTPS, or anything http(s) on a local site).
	 *
	 * @param string $url Address.
	 */
	public static function allowed_url( string $url ): bool {
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$host   = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( '' === $host ) {
			return false;
		}

		return 'https' === $scheme || ( 'http' === $scheme && self::is_local() );
	}

	/**
	 * GET a JSON document.
	 *
	 * @param string $url Address.
	 * @return array<mixed>|null Null when unreachable, not 200 or not JSON.
	 */
	public function get_json( string $url ): ?array {
		if ( ! self::allowed_url( $url ) ) {
			return null;
		}
		$args     = array(
			'timeout'             => self::TIMEOUT,
			'redirection'         => 2,
			'limit_response_size' => self::MAX,
			'headers'             => array( 'Accept' => 'application/json' ),
		);
		$response = self::is_local() ? wp_remote_get( $url, $args ) : wp_safe_remote_get( $url, $args );

		return self::json( $response );
	}

	/**
	 * POST a form and read JSON back.
	 *
	 * @param string                $url     Address.
	 * @param array<string, string> $body    Form fields.
	 * @param array<string, string> $headers Headers.
	 * @return array{status: int, body: array<mixed>|null}
	 */
	public function post_form( string $url, array $body, array $headers = array() ): array {
		if ( ! self::allowed_url( $url ) ) {
			return array(
				'status' => 0,
				'body'   => null,
			);
		}
		$args     = array(
			'timeout'             => self::TIMEOUT,
			'redirection'         => 0,
			'limit_response_size' => self::MAX,
			'headers'             => array_merge(
				array(
					'Accept'       => 'application/json',
					'Content-Type' => 'application/x-www-form-urlencoded',
				),
				$headers
			),
			'body'                => $body,
		);
		$response = self::is_local() ? wp_remote_post( $url, $args ) : wp_safe_remote_post( $url, $args );

		return array(
			'status' => is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response ),
			'body'   => self::json( $response, false ),
		);
	}

	/**
	 * Decode a JSON response.
	 *
	 * @param mixed $response   Response or WP_Error.
	 * @param bool  $need_200   Whether only 200 counts.
	 * @return array<mixed>|null
	 */
	private static function json( $response, bool $need_200 = true ): ?array {
		if ( is_wp_error( $response ) || ! is_array( $response ) ) {
			return null;
		}
		if ( $need_200 && 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$body = (string) wp_remote_retrieve_body( $response );
		if ( strlen( $body ) > self::MAX ) {
			return null;
		}
		$data = json_decode( $body, true );

		return is_array( $data ) ? $data : null;
	}
}
