<?php
/**
 * `editorialorbit/v1/cloud*` (M8-T06…T08, M8-T11; SCR-CLD-06, SCR-CLD-07; rest-api.md §13c).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Cloud\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Notifications\AdminBarItem;
use EditorialOrbit\Modules\Cloud\Announcements;
use EditorialOrbit\Modules\Cloud\CloudService;
use EditorialOrbit\Modules\Cloud\CloudSettings;
use EditorialOrbit\Modules\Cloud\HealthCheck;
use EditorialOrbit\Modules\Cloud\ManagedUpdates;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\KeyPair;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\NonceStore;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\SignatureError;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\Signer;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\Verifier;
use WP_Error;
use WP_HTTP_Response;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Routes:
 *
 * | Route | Who | What |
 * |---|---|---|
 * | `GET /cloud` | `manage_options` | Connection, plan, services, usage, credits, last update |
 * | `POST /cloud/connect {code}` | `manage_options` | Connect with a cloud code |
 * | `PATCH /cloud/services {services, relay_mode?}` | `manage_options` | Switch services |
 * | `POST /cloud/disconnect` | `manage_options` | Disconnect (keys deleted even when unreachable) |
 * | `GET /cloud/announcements` | any EditorialOrbit user | What's new for the current user |
 * | `POST /cloud/announcements/{id}/dismiss` | any EditorialOrbit user | Dismiss for good |
 * | `POST /cloud/rollback` | `update_plugins` | Reinstall the previous wordpress.org version |
 * | `GET /cloud/health` | the cloud (signed with a pinned cloud key) | Health report, answer signed with the site key |
 * | `GET /cloud/challenge?key_id=` | the cloud (signed with the cloud key) | Proof this site answers at its address (R640): `{key_id, site_uuid}` signed with that site key |
 */
final class CloudController extends RestController {

	public const HEALTH_ROUTE = '/editorialorbit/v1/cloud/health';

	public const CHALLENGE_ROUTE = '/editorialorbit/v1/cloud/challenge';

	/**
	 * Build the controller.
	 *
	 * @param CloudService   $service       Service.
	 * @param Announcements  $announcements What's new.
	 * @param HealthCheck    $health        Health check.
	 * @param ManagedUpdates $updates       Updates.
	 */
	public function __construct(
		private CloudService $service,
		private Announcements $announcements,
		private HealthCheck $health,
		private ManagedUpdates $updates
	) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$admin = fn() => $this->authorize( 'manage_options' );

		register_rest_route(
			self::NAMESPACE,
			'/cloud',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => fn() => $this->respond( fn() => $this->state() ),
				'permission_callback' => $admin,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/cloud/connect',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'connect' ),
				'permission_callback' => $admin,
				// Not `required`: WordPress checks required args before the permission
				// callback, so a signed-out call would get 400 instead of 401 (R721).
				'args'                => array(
					'code' => array( 'type' => 'string' ),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/cloud/services',
			array(
				'methods'             => 'PATCH',
				'callback'            => array( $this, 'services' ),
				'permission_callback' => $admin,
				'args'                => array(
					'services'   => array( 'type' => 'object' ),
					'relay_mode' => array(
						'type' => 'string',
						'enum' => array( 'push', 'collect' ),
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/cloud/disconnect',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'disconnect' ),
				'permission_callback' => $admin,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/cloud/announcements',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => fn() => $this->respond( fn() => $this->announcements_for_user() ),
				'permission_callback' => array( $this, 'can_read_news' ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/cloud/announcements/(?P<id>[A-Za-z0-9_.:-]{1,80})/dismiss',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'dismiss' ),
				'permission_callback' => array( $this, 'can_read_news' ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/cloud/rollback',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rollback' ),
				'permission_callback' => fn() => $this->authorize( 'update_plugins' ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/cloud/health',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'health' ),
				'permission_callback' => array( $this, 'verify_cloud' ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/cloud/challenge',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'challenge' ),
				'permission_callback' => array( $this, 'verify_challenge' ),
				'args'                => array(
					// Not `required` (R721): a missing key is 401 eorb_connector_unpaired.
					'key_id' => array(
						'type'    => 'string',
						'pattern' => '^[0-9a-f]{16}$',
					),
				),
			)
		);
	}

	/**
	 * `GET /cloud` body.
	 *
	 * @return array<string, mixed>
	 */
	private function state(): array {
		$state           = $this->service->state();
		$state['update'] = $this->update_state();

		return $state;
	}

	/**
	 * The last update, for the screen.
	 *
	 * @return array<string, mixed>|null
	 */
	private function update_state(): ?array {
		$update = $this->updates->state();
		if ( array() === $update ) {
			return null;
		}
		$previous = is_string( $update['previous'] ?? null ) ? $update['previous'] : null;

		return array(
			'from'         => $update['from'] ?? null,
			'to'           => $update['to'] ?? null,
			'updated_at'   => $update['updated_at'] ?? null,
			'health'       => $update['health'] ?? null,
			'rolled_back'  => (bool) ( $update['rolled_back'] ?? false ),
			'previous'     => $previous,
			'can_rollback' => null !== $previous && current_user_can( 'update_plugins' ) && version_compare( $previous, (string) ( defined( 'EORB_VERSION' ) ? EORB_VERSION : '0' ), '<' ),
		);
	}

	/**
	 * `POST /cloud/connect`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function connect( WP_REST_Request $request ) {
		$code = is_string( $request->get_param( 'code' ) ) ? sanitize_text_field( $request->get_param( 'code' ) ) : '';
		if ( '' === $code ) {
			return $this->invalid_params( array( 'code' => __( 'Paste the connection code.', 'editorialorbit' ) ) );
		}
		$result = $this->service->connect( $code );
		if ( ! $result->ok() ) {
			$error = $result->to_wp_error();
			if ( null !== $error ) {
				$data = (array) $error->get_error_data();
				// A refusal from the cloud is the administrator's to fix: answer it as 400/402/409.
				return new WP_Error( $error->get_error_code(), $error->get_error_message(), array( 'status' => 'unreachable' === $result->kind ? 502 : max( 400, (int) ( $data['status'] ?? 400 ) ) ) );
			}
		}

		return rest_ensure_response( $this->state() );
	}

	/**
	 * `PATCH /cloud/services`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function services( WP_REST_Request $request ) {
		$raw = $request->get_param( 'services' );
		if ( ! is_array( $raw ) ) {
			return $this->invalid_params( array( 'services' => __( 'Choose on or off for each service.', 'editorialorbit' ) ) );
		}
		$switches = array();
		foreach ( $raw as $service => $on ) {
			if ( ! in_array( $service, CloudSettings::SERVICES, true ) || ! is_bool( $on ) ) {
				return $this->invalid_params( array( 'services' => __( 'Choose on or off for each service.', 'editorialorbit' ) ) );
			}
			$switches[ $service ] = $on;
		}
		$mode = $request->get_param( 'relay_mode' );
		$out  = $this->service->set_switches( $switches, is_string( $mode ) ? $mode : null );

		$state           = $this->service->state( false );
		$state['synced'] = $out['synced'];
		$state['update'] = $this->update_state();

		return rest_ensure_response( $state );
	}

	/**
	 * `POST /cloud/disconnect`.
	 *
	 * @return WP_REST_Response
	 */
	public function disconnect(): WP_REST_Response {
		$result          = $this->service->disconnect();
		$state           = $this->service->state( false );
		$state['told']   = $result->ok();
		$state['update'] = $this->update_state();

		return rest_ensure_response( $state );
	}

	/**
	 * Whether the user may read What's new: any EditorialOrbit user.
	 *
	 * @return true|WP_Error
	 */
	public function can_read_news() {
		if ( ! is_user_logged_in() ) {
			return $this->forbidden();
		}

		return AdminBarItem::is_editorial_user( wp_get_current_user() ) || current_user_can( 'manage_options' ) ? true : $this->forbidden();
	}

	/**
	 * `GET /cloud/announcements` body.
	 *
	 * @return array{items: list<array<string, string>>, connected: bool}
	 */
	private function announcements_for_user(): array {
		return array(
			'items'     => $this->announcements->for_user( get_current_user_id() ),
			'connected' => $this->service->settings()->is_connected(),
		);
	}

	/**
	 * `POST /cloud/announcements/{id}/dismiss`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function dismiss( WP_REST_Request $request ): WP_REST_Response {
		Announcements::dismiss( get_current_user_id(), (string) $request->get_param( 'id' ) );

		return rest_ensure_response( $this->announcements_for_user() );
	}

	/**
	 * `POST /cloud/rollback`.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function rollback() {
		$result = $this->updates->roll_back();
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response( array( 'rolled_back' => true ) );
	}

	/**
	 * Permission for `GET /cloud/health`: a request signed with the pinned cloud key (EO1, ±300 s,
	 * nonce unseen). Not connected, or Monitoring switched off here: `401 eorb_connector_unpaired`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function verify_cloud( WP_REST_Request $request ) {
		$settings = $this->service->settings();
		$pinned   = $settings->cloud_keys();
		if ( array() === $pinned || null === $settings->keys() || ! $settings->switches()['monitoring'] ) {
			return new WP_Error( 'eorb_connector_unpaired', __( 'This site isn’t connected to EditorialOrbit Cloud.', 'editorialorbit' ), array( 'status' => 401 ) );
		}

		// Either pinned cloud key (primary or the next one during a rotation, R643).
		$verifier = new Verifier( static fn( string $id ): ?string => $pinned[ $id ] ?? null, new NonceStore() );
		$result   = $verifier->verify_request( $request->get_method(), $request->get_route(), $request->get_query_params(), (string) $request->get_body(), $request->get_headers() );
		if ( $result instanceof SignatureError ) {
			return new WP_Error( $result->code, $result->message, array( 'status' => $result->status ) );
		}
		$request->set_param( '_eorb_nonce', $result->nonce );

		return true;
	}

	/**
	 * `GET /cloud/health`: the report, signed with the site key over EO1R.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function health( WP_REST_Request $request ): WP_REST_Response {
		$report   = $this->health->run( false );
		$response = new WP_REST_Response( $report, 200 );
		$keys     = $this->service->settings()->keys();
		$nonce    = (string) $request->get_param( '_eorb_nonce' );
		if ( null !== $keys && '' !== $nonce ) {
			$headers = ( new Signer( $keys ) )->sign_response( 200, self::HEALTH_ROUTE, $nonce, self::body( $response ) );
			foreach ( $headers as $name => $value ) {
				$response->header( $name, $value );
			}
		}
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * Permission for `GET /cloud/challenge` (R640): a request signed with the cloud key, naming a
	 * site key this site holds: the key of a connect in progress (verified with the cloud key it
	 * trusted at the start), else the connected key (verified with a pinned cloud key). Anything
	 * else: `401 eorb_connector_unpaired`, and nothing is signed.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function verify_challenge( WP_REST_Request $request ) {
		$settings = $this->service->settings();
		$key_id   = (string) $request->get_param( 'key_id' );
		$pending  = $settings->pending();
		$keys     = null;
		$trusted  = array();
		if ( null !== $pending && hash_equals( $pending['keys']->id(), $key_id ) ) {
			$keys    = $pending['keys'];
			$trusted = array( KeyPair::key_id( $pending['cloud_key'] ) => $pending['cloud_key'] );
		} else {
			$connected = $settings->keys();
			if ( null !== $connected && hash_equals( $connected->id(), $key_id ) ) {
				$keys    = $connected;
				$trusted = $settings->cloud_keys();
			}
		}
		if ( null === $keys || array() === $trusted ) {
			return new WP_Error( 'eorb_connector_unpaired', __( 'This site isn’t connecting to EditorialOrbit Cloud with that key.', 'editorialorbit' ), array( 'status' => 401 ) );
		}

		$verifier = new Verifier( static fn( string $id ): ?string => $trusted[ $id ] ?? null, new NonceStore() );
		$result   = $verifier->verify_request( $request->get_method(), $request->get_route(), $request->get_query_params(), (string) $request->get_body(), $request->get_headers() );
		if ( $result instanceof SignatureError ) {
			return new WP_Error( $result->code, $result->message, array( 'status' => $result->status ) );
		}
		$request->set_param( '_eorb_nonce', $result->nonce );

		return true;
	}

	/**
	 * `GET /cloud/challenge`: `{key_id, site_uuid}`, signed EO1R with the named site key.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function challenge( WP_REST_Request $request ): WP_REST_Response {
		$settings = $this->service->settings();
		$key_id   = (string) $request->get_param( 'key_id' );
		$pending  = $settings->pending();
		$keys     = null !== $pending && hash_equals( $pending['keys']->id(), $key_id ) ? $pending['keys'] : $settings->keys();
		$response = new WP_REST_Response(
			array(
				'key_id'    => $key_id,
				'site_uuid' => $settings->site_uuid(),
			),
			200
		);
		$nonce    = (string) $request->get_param( '_eorb_nonce' );
		if ( null !== $keys && hash_equals( $keys->id(), $key_id ) && '' !== $nonce ) {
			$headers = ( new Signer( $keys ) )->sign_response( 200, self::CHALLENGE_ROUTE, $nonce, self::body( $response ) );
			foreach ( $headers as $name => $value ) {
				$response->header( $name, $value );
			}
		}
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * `rest_pre_serve_request`: print exactly the signed body of `/cloud/health` and `/cloud/challenge`.
	 *
	 * @param mixed $served  Whether served.
	 * @param mixed $result  Response.
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public static function serve( $served, $result, $request ) {
		if ( true === $served || ! $result instanceof WP_HTTP_Response || ! $request instanceof WP_REST_Request || ! in_array( $request->get_route(), array( self::HEALTH_ROUTE, self::CHALLENGE_ROUTE ), true ) ) {
			return $served;
		}
		if ( ! isset( $result->get_headers()['X-EO-Signature'] ) ) {
			return $served;
		}
		echo self::body( $result ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the JSON body of a REST answer, exactly as signed.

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
