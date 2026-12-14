<?php
/**
 * JSON requests to Google's APIs through the WordPress HTTP API.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Google;

use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * Every Google call goes through here (one place for timeouts, the user agent and error
 * mapping), so tests can answer them from recorded fixtures with `pre_http_request` and no
 * real request is ever made in CI.
 */
class GoogleHttp {

	/**
	 * Send a request and decode the JSON answer.
	 *
	 * @param string                    $method Method.
	 * @param string                    $url    URL.
	 * @param array<string, mixed>|null $json   JSON body.
	 * @param string|null               $token  Bearer token.
	 * @param array<string, string>     $form   Form body (token endpoint), used when `$json` is null.
	 * @return array<string, mixed>
	 * @throws GoogleError On a network error or a non-2xx answer.
	 */
	public function request( string $method, string $url, ?array $json = null, ?string $token = null, array $form = array() ): array {
		$headers = array( 'Accept' => 'application/json' );
		$body    = null;
		if ( null !== $json ) {
			$headers['Content-Type'] = 'application/json';
			$body                    = Json::encode( $json );
		} elseif ( array() !== $form ) {
			$headers['Content-Type'] = 'application/x-www-form-urlencoded';
			$body                    = http_build_query( $form, '', '&' );
		}
		if ( null !== $token ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}

		$args = array(
			'method'     => $method,
			'headers'    => $headers,
			'timeout'    => 30.0,
			'user-agent' => 'EditorialOrbit/' . ( defined( 'EORB_VERSION' ) ? EORB_VERSION : '1' ) . '; ' . home_url(),
		);
		if ( null !== $body ) {
			$args['body'] = $body;
		}
		$response = wp_remote_request( $url, $args );

		$decoded = array();
		if ( is_wp_error( $response ) ) {
			$failure = new GoogleError( $response->get_error_message(), 0, 'network' );
		} else {
			$status  = (int) wp_remote_retrieve_response_code( $response );
			$decoded = Json::decode_or( (string) wp_remote_retrieve_body( $response ), array() );
			$decoded = is_array( $decoded ) ? $decoded : array();
			$failure = $status < 200 || $status >= 300 ? self::error( $status, $decoded ) : null;
		}
		if ( null !== $failure ) {
			throw $failure; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not HTML output.
		}

		return $decoded;
	}

	/**
	 * Map Google's error body to a GoogleError.
	 *
	 * @param int                  $status HTTP status.
	 * @param array<string, mixed> $body   Decoded body.
	 */
	public static function error( int $status, array $body ): GoogleError {
		$reason  = '';
		$message = '';
		$error   = $body['error'] ?? null;
		if ( is_string( $error ) ) {
			// OAuth token endpoint: {error: invalid_grant, error_description}.
			$reason  = $error;
			$message = is_string( $body['error_description'] ?? null ) ? $body['error_description'] : $error;
		} elseif ( is_array( $error ) ) {
			$reason  = is_string( $error['status'] ?? null ) ? $error['status'] : '';
			$message = is_string( $error['message'] ?? null ) ? $error['message'] : '';
		}
		if ( '' === $message ) {
			/* translators: %d: HTTP status code. */
			$message = sprintf( __( 'Google answered with error %d.', 'editorialorbit' ), $status );
		}

		$reconnect = in_array( $reason, array( 'invalid_grant', 'unauthorized_client', 'invalid_client' ), true ) || 401 === $status;

		return new GoogleError( $message, $status, $reason, $reconnect );
	}
}
