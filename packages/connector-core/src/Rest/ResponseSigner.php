<?php
/**
 * Signs the site's answers to the main site (connector-protocol.md §4).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Rest;

use EditorialOrbit\ConnectorCore\Identity;
use EditorialOrbit\ConnectorCore\Signing\Signer;
use EditorialOrbit\ConnectorCore\Site\Context;
use EditorialOrbit\ConnectorCore\Site\Settings;
use WP_Error;
use WP_HTTP_Response;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * After a verified request's callback (`rest_request_after_callbacks`), the answer gets the six
 * `X-EO-*` headers over `wp_json_encode( $data )`, bound to the request's nonce, plus
 * `X-EO-Site-UUID` and `X-EO-Site-Url`. `rest_pre_serve_request` then prints exactly those bytes,
 * so `?_pretty`, `_envelope` or `_fields` can't change the signed body. The keys come from
 * Context, so an answer to `POST /connector/revoke` is still signed after the pairing is gone.
 */
final class ResponseSigner {

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Build the signer.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Hook in.
	 */
	public function register(): void {
		add_filter( 'rest_request_after_callbacks', array( $this, 'sign' ), 999, 3 );
		add_filter( 'rest_pre_serve_request', array( $this, 'serve' ), 999, 4 );
	}

	/**
	 * `rest_request_after_callbacks`.
	 *
	 * @param mixed           $response Response or error.
	 * @param mixed           $handler  Route handler.
	 * @param WP_REST_Request $request  Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return mixed
	 */
	public function sign( $response, $handler, $request ) {
		unset( $handler );
		if ( ! $request instanceof WP_REST_Request || ! Context::serving( $request->get_route() ) ) {
			return $response;
		}

		$keys = Context::keys();
		if ( null === $keys ) {
			return $response;
		}

		if ( $response instanceof WP_Error ) {
			$response = rest_convert_error_to_response( $response );
		}
		$response = rest_ensure_response( $response );
		if ( ! $response instanceof WP_REST_Response ) {
			return $response;
		}

		$body    = self::body( $response );
		$headers = ( new Signer( $keys ) )->sign_response( $response->get_status(), $request->get_route(), Context::nonce(), $body );
		$pairing = $this->settings->pairing();
		$uuid    = is_array( $pairing ) ? (string) ( $pairing['site_uuid'] ?? '' ) : '';
		if ( '' !== $uuid ) {
			$headers += Identity::headers( $uuid, home_url( '/' ) );
		}
		foreach ( $headers as $name => $value ) {
			$response->header( $name, $value );
		}

		Context::end();

		return $response;
	}

	/**
	 * `rest_pre_serve_request`: print exactly the signed body.
	 *
	 * @param mixed          $served  Whether served already.
	 * @param mixed          $result  Response.
	 * @param mixed          $request Request.
	 * @param WP_REST_Server $server  Server.
	 * @return mixed
	 */
	public function serve( $served, $result, $request, $server = null ) {
		unset( $server );
		if ( true === $served || ! $result instanceof WP_HTTP_Response || ! $request instanceof WP_REST_Request ) {
			return $served;
		}
		$headers = $result->get_headers();
		if ( ! isset( $headers['X-EO-Signature'] ) || ! str_starts_with( $request->get_route(), '/editorialorbit/v1/connector/' ) ) {
			return $served;
		}
		if ( 'HEAD' !== $request->get_method() ) {
			echo self::body( $result ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON body of a REST answer, as WP_REST_Server prints it.
		}

		return true;
	}

	/**
	 * The exact body bytes.
	 *
	 * @param WP_HTTP_Response $response Response.
	 */
	public static function body( WP_HTTP_Response $response ): string {
		return (string) wp_json_encode( $response->get_data() );
	}
}
