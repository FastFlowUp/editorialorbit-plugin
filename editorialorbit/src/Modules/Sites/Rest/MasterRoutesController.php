<?php
/**
 * The main site's signed routes: pair/complete, revoke and webhooks (connector-protocol.md §3, §8).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Sites\IntegrationHealth\IntegrationHealth;
use EditorialOrbit\Modules\Sites\Pairing\PairingService;
use EditorialOrbit\Modules\Sites\SiteRepository;
use EditorialOrbit\Modules\Sites\SitesSettings;
use EditorialOrbit\Modules\Sites\Targets\Drift;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Http\Endpoint;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Identity;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Schema\Schemas;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\Headers;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\SignatureError;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\Signer;
use RuntimeException;
use WP_Error;
use WP_HTTP_Response;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * No cookies: a site signs these requests (§4). pair/complete is signed by the key the body
 * carries (proof the site holds it); revoke and webhooks by a paired site's key. Every answer is
 * signed by the main site's key over the exact bytes printed (`wp_json_encode`, served by
 * serve()), bound to the request's nonce. A webhook is verified, checked against the clone rule
 * (EO-HUB-017), de-duplicated on `event_id` and processed in the background
 * (`eorb_webhook_process`); a refused one is logged as `webhook_invalid`.
 */
final class MasterRoutesController extends RestController {

	/**
	 * Build the controller.
	 *
	 * @param PairingService    $pairing  Pairing.
	 * @param SiteRepository    $sites    Sites.
	 * @param Drift             $drift    Webhook processing.
	 * @param IntegrationHealth $health   Integration Health.
	 * @param SitesSettings     $settings Settings (keys).
	 */
	public function __construct(
		private PairingService $pairing,
		private SiteRepository $sites,
		private Drift $drift,
		private IntegrationHealth $health,
		private SitesSettings $settings
	) {
		parent::__construct();
	}

	/**
	 * Register the routes and the exact-bytes printer.
	 */
	public function register_routes(): void {
		$routes = array(
			'pair/complete' => 'pair_complete',
			'revoke'        => 'revoke',
			'webhooks'      => 'webhooks',
		);
		foreach ( $routes as $path => $callback ) {
			register_rest_route(
				self::NAMESPACE,
				'/connector/v1/' . $path,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, $callback ),
					'permission_callback' => array( $this, 'has_signature' ),
				)
			);
		}

		add_filter( 'rest_pre_serve_request', array( $this, 'serve' ), 998, 4 );
	}

	/**
	 * Permission: the six signing headers must be there; the signature itself is checked by
	 * the route (pair/complete verifies with the key in its body).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function has_signature( WP_REST_Request $request ) {
		foreach ( Headers::SIGNED as $name ) {
			$value = $request->get_header( $name );
			if ( ! is_string( $value ) || '' === $value ) {
				return new WP_Error( SignatureError::SIGNATURE, 'The request is not signed.', array( 'status' => 401 ) );
			}
		}

		return true;
	}

	/**
	 * `POST /connector/v1/pair/complete`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function pair_complete( WP_REST_Request $request ): WP_REST_Response {
		try {
			$result = $this->pairing->endpoints()->pair_complete( $request->get_route(), self::query( $request ), $request->get_body(), self::headers( $request ) );
		} catch ( RuntimeException $error ) {
			$result = array(
				'status' => 400,
				'body'   => array(
					'code'    => 'eorb_weak_salts',
					'message' => 'The main site can\'t store keys safely.',
					'data'    => array( 'status' => 400 ),
				),
			);
		}

		return $this->signed( $request, $result['status'], $result['body'] );
	}

	/**
	 * `POST /connector/v1/revoke`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function revoke( WP_REST_Request $request ): WP_REST_Response {
		$result = $this->pairing->endpoints()->revoke( $request->get_route(), self::query( $request ), $request->get_body(), self::headers( $request ) );

		return $this->signed( $request, $result['status'], $result['body'] );
	}

	/**
	 * `POST /connector/v1/webhooks`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function webhooks( WP_REST_Request $request ): WP_REST_Response {
		$checked = $this->pairing->endpoints()->verify_site_request( 'POST', $request->get_route(), self::query( $request ), $request->get_body(), self::headers( $request ) );
		if ( $checked instanceof SignatureError ) {
			$key  = (string) $request->get_header( Headers::KEY_ID );
			$site = '' === $key ? null : $this->sites->find_by_key_id( $key );
			$this->health->record(
				'webhook_invalid',
				array(
					'site_id' => null === $site ? null : $site->id,
					'message' => null === $site
						? __( 'A message that claimed to come from a connected site was refused.', 'editorialorbit' )
						/* translators: %s: site name. */
						: sprintf( __( 'A message from %s was refused: its security check failed.', 'editorialorbit' ), $site->label() ),
					'detail'  => array(
						'code'   => $checked->code,
						'key_id' => substr( $key, 0, 16 ),
					),
				)
			);

			return $this->signed( $request, $checked->status, self::error_body( $checked->code, $checked->message, $checked->status ) );
		}

		$site     = $this->sites->find_by_key_id( $checked->key_id );
		$envelope = json_decode( $request->get_body(), true );
		if ( null === $site || ! is_array( $envelope ) ) {
			return $this->signed( $request, 400, self::error_body( 'eorb_invalid_payload', 'The webhook is not valid.', 400 ) );
		}
		$errors = Schemas::validate( 'webhook-event', $envelope );
		if ( array() !== $errors ) {
			return $this->signed( $request, 400, self::error_body( 'eorb_invalid_payload', 'The webhook is not valid.', 400 ) + array( 'errors' => $errors ) );
		}

		// The clone rule (EO-HUB-017): the address and UUID the site reports must be the ones it paired with.
		$uuid = (string) ( $envelope['site_uuid'] ?? $request->get_header( Headers::SITE_UUID ) ?? '' );
		$url  = (string) ( $envelope['hub_url'] ?? $request->get_header( Headers::SITE_URL ) ?? '' );
		if ( ( '' !== $url && Identity::url_changed( $site->url, $url ) ) || ( '' !== $uuid && null !== $site->site_uuid && $uuid !== $site->site_uuid ) ) {
			$clone = Identity::clone_error();
			$this->health->record(
				'site_url_changed',
				array(
					'site_id' => $site->id,
					/* translators: 1: site name, 2: address. */
					'message' => sprintf( __( '%1$s sent a message from %2$s, a different address. Connect it again.', 'editorialorbit' ), $site->label(), $url ),
					'detail'  => array( 'reported_url' => $url ),
				)
			);

			return $this->signed( $request, $clone->status, self::error_body( $clone->code, $clone->message, $clone->status ) );
		}

		$new = $this->drift->receive( $site, $envelope );

		return $this->signed(
			$request,
			202,
			array(
				'received'  => true,
				'duplicate' => ! $new,
			)
		);
	}

	/**
	 * `rest_pre_serve_request`: print exactly the bytes that were signed.
	 *
	 * @param mixed $served  Whether served already.
	 * @param mixed $result  Response.
	 * @param mixed $request Request.
	 * @param mixed $server  Server.
	 * @return mixed
	 */
	public function serve( $served, $result, $request, $server = null ) {
		unset( $server );
		if ( true === $served || ! $result instanceof WP_HTTP_Response || ! $request instanceof WP_REST_Request ) {
			return $served;
		}
		if ( ! in_array( $request->get_route(), array( Endpoint::MASTER_PAIR_COMPLETE, Endpoint::MASTER_REVOKE, Endpoint::MASTER_WEBHOOKS ), true ) || ! isset( $result->get_headers()['X-EO-Signature'] ) ) {
			return $served;
		}
		echo (string) wp_json_encode( $result->get_data() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the signed JSON body of a REST answer.

		return true;
	}

	/**
	 * A signed answer.
	 *
	 * @param WP_REST_Request      $request Request.
	 * @param int                  $status  Status.
	 * @param array<string, mixed> $body    Body.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private function signed( WP_REST_Request $request, int $status, array $body ): WP_REST_Response {
		$response = new WP_REST_Response( $body, $status );
		try {
			$keys    = $this->settings->master_keys();
			$headers = ( new Signer( $keys ) )->sign_response( $status, $request->get_route(), (string) $request->get_header( Headers::NONCE ), (string) wp_json_encode( $body ) );
			foreach ( $headers as $name => $value ) {
				$response->header( $name, $value );
			}
			$response->header( Headers::MIN_CONNECTOR_CORE, $this->settings->min_connector_core() );
		} catch ( RuntimeException $error ) {
			unset( $error ); // Unsigned: the site refuses it (eorb_connector_bad_response).
		}

		return $response;
	}

	/**
	 * A WordPress-style error body.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param int    $status  Status.
	 * @return array<string, mixed>
	 */
	private static function error_body( string $code, string $message, int $status ): array {
		return array(
			'code'    => $code,
			'message' => $message,
			'data'    => array( 'status' => $status ),
		);
	}

	/**
	 * Query parameters without `rest_route`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<mixed>
	 */
	private static function query( WP_REST_Request $request ): array {
		$query = $request->get_query_params();
		unset( $query['rest_route'] );

		return $query;
	}

	/**
	 * Headers as one value each (`X-EO-…` names).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, string>
	 */
	private static function headers( WP_REST_Request $request ): array {
		$out = array();
		foreach ( $request->get_headers() as $name => $values ) {
			$out[ (string) $name ] = is_array( $values ) ? (string) reset( $values ) : (string) $values;
		}

		return $out;
	}
}
