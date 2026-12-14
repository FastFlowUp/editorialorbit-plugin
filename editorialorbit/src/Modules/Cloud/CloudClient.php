<?php
/**
 * The signed client every cloud feature uses (M8-T06, EO-CLD-020; cloud.md §10, §13).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Cloud;

use Closure;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\Base64Url;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\KeyPair;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Http\Reply;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Http\SignedClient;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\Headers;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Requests to `api.editorialorbit.com` signed with the EO1 scheme of connector-core (the same
 * Signer, Verifier and SignedClient the connected sites use): the site's own Ed25519 key signs,
 * `X-EO-Environment` is signed (`env:` line), and every answer must verify against the cloud
 * key pinned at connect time, or it is dropped as `unreachable`. Every call also sends
 * `X-EO-Site-Url`, `X-EO-Plugin-Version` and `User-Agent: EditorialOrbit/{version}; {home}`
 * (so `EORB_DISABLE_EXTERNAL_REQUESTS` stops it too).
 *
 * Nothing is sent before the administrator connects: request() answers `not_connected`
 * without a key. A `401 eorb_connector_unpaired` or `eorb_site_url_changed` deletes the keys
 * (the account disconnected the site, or this is a copy).
 *
 * Key rotation (R643): every call names the pinned cloud keys in `X-EO-Cloud-Key-Id` (primary
 * first; the cloud answers with the first one it still holds) and verifies with the primary key;
 * a GET whose answer doesn't verify is asked once more naming only the next key (the cloud retired
 * the primary). A verified answer's `cloud_keys` moves the pins (CloudKeys). Connect proves the site's address (R640): while it runs, the new key
 * answers the cloud's call to `/cloud/challenge`.
 *
 * The AI module's Cloud provider uses this class too: `$client->request( 'POST', '/v1/ai/run', $body, array(), 120 )`.
 */
class CloudClient {

	public const TIMEOUT = 15;

	/**
	 * Build the client.
	 *
	 * @param CloudSettings $settings    Settings.
	 * @param Closure       $environment Returns this site's environment.
	 * @phpstan-param Closure(): string $environment
	 */
	public function __construct( private CloudSettings $settings, private Closure $environment ) {
	}

	/**
	 * The settings.
	 */
	public function settings(): CloudSettings {
		return $this->settings;
	}

	/**
	 * This site's environment (`production`, `staging`, `development`, `local`).
	 */
	public function environment(): string {
		$env = ( $this->environment )();

		return in_array( $env, array( 'production', 'staging', 'development', 'local' ), true ) ? $env : 'production';
	}

	/**
	 * A signed request.
	 *
	 * @param string            $method  HTTP method.
	 * @param string            $path    URL path, e.g. `/v1/site`.
	 * @param array<mixed>|null $body    JSON body or null.
	 * @param array<mixed>      $query   Query parameters.
	 * @param int               $timeout Seconds.
	 */
	public function request( string $method, string $path, ?array $body = null, array $query = array(), int $timeout = self::TIMEOUT ): CloudResult {
		$keys       = $this->settings->keys();
		$cloud_keys = $this->settings->cloud_keys();
		if ( null === $keys || null === $this->settings->cloud_public_key() || array() === $cloud_keys ) {
			return CloudResult::not_connected();
		}

		$ids   = array_keys( $cloud_keys );
		$reply = $this->send( $keys, $method, $this->settings->api_url(), $path, $body, $cloud_keys[ $ids[0] ], $query, $timeout, $ids );
		if ( isset( $ids[1] ) && 'GET' === strtoupper( $method ) && $reply instanceof WP_Error && 'eorb_connector_bad_response' === $reply->get_error_code() ) {
			$reply = $this->send( $keys, $method, $this->settings->api_url(), $path, $body, $cloud_keys[ $ids[1] ], $query, $timeout, array( $ids[1] ) );
		}
		$result = self::sort( $reply );
		if ( $result->ok() && $reply instanceof Reply && $reply->verified ) {
			$this->settings->learn_cloud_keys( (string) ( $reply->headers[ strtolower( Headers::KEY_ID ) ] ?? '' ), $result->body()['cloud_keys'] ?? null );
		}

		if ( 'unpaired' === $result->kind || 'url_changed' === $result->kind ) {
			$this->settings->forget( $result->kind );
			/**
			 * Fires when the cloud no longer knows this site and its keys were deleted.
			 *
			 * @param string $reason `unpaired` or `url_changed`.
			 */
			do_action( 'eorb_cloud_disconnected', $result->kind );
		} elseif ( 'unreachable' !== $result->kind && 'not_connected' !== $result->kind && true !== $this->settings->get( 'reachable' ) ) {
			$this->settings->update( array( 'reachable' => true ) );
		}

		return $result;
	}

	/**
	 * `GET /v1/health` (unsigned): `{ok, protocol, key_id, public_key, …}`, or null.
	 *
	 * @param string $api_url Address.
	 * @return array<string, mixed>|null
	 */
	public function health( string $api_url ): ?array {
		$response = wp_remote_get(
			$api_url . '/v1/health',
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'headers'     => array(
					'Accept'     => 'application/json',
					'User-Agent' => $this->user_agent(),
				),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		return is_array( $data ) ? $data : null;
	}

	/**
	 * `POST /v1/sites/connect`, signed with a new key pair carried in the body (cloud.md §10.1).
	 *
	 * @param string               $code    The cloud code.
	 * @param array<string, mixed> $details `{name, wp_version, locale}`.
	 * @return array{result: CloudResult, keys: KeyPair|null, cloud_key: string|null, api_url: string}
	 */
	public function connect( string $code, array $details ): array {
		$api_url = $this->settings->api_url( true );
		$health  = $this->health( $api_url );
		$key     = is_array( $health ) && is_string( $health['public_key'] ?? null ) ? Base64Url::decode( $health['public_key'] ) : null;
		if ( null === $key || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $key ) ) {
			return array(
				'result'    => new CloudResult( 'unreachable', 0, 'eorb_cloud_unreachable', __( 'Couldn’t reach EditorialOrbit Cloud. Your site works as usual. Try again in a few minutes.', 'editorialorbit' ), null ),
				'keys'      => null,
				'cloud_key' => null,
				'api_url'   => $api_url,
			);
		}

		$keys = KeyPair::generate();
		$old  = $this->settings->keys();
		$body = array(
			'code'           => $code,
			'site_url'       => home_url( '/' ),
			'site_uuid'      => $this->settings->site_uuid(),
			'name'           => (string) ( $details['name'] ?? '' ),
			'environment'    => $this->environment(),
			'plugin_version' => self::plugin_version(),
			'wp_version'     => (string) ( $details['wp_version'] ?? '' ),
			'locale'         => (string) ( $details['locale'] ?? '' ),
			'public_key'     => Base64Url::encode( $keys->public_key ),
		);
		// Still holding a connection's key: it signs the hand-over, so moving this site to another
		// organisation ends the old connection (R641).
		if ( null !== $old ) {
			$body['previous'] = CloudKeys::move_proof( $old, $this->settings->site_uuid(), $keys );
		}

		// The cloud calls this site back at site_url during the connect; the new key answers (R640).
		$this->settings->begin_pending( $keys, $key );
		try {
			$result = self::sort( $this->send( $keys, 'POST', $api_url, '/v1/sites/connect', $body, $key, array(), self::TIMEOUT ) );
		} finally {
			$this->settings->end_pending();
		}

		// The answer names the key that signed it; it must be the one /v1/health published.
		$named = $result->body()['cloud_key']['public_key'] ?? null;
		if ( $result->ok() && is_string( $named ) && Base64Url::decode( $named ) !== $key ) {
			$result = new CloudResult( 'unreachable', 502, 'eorb_connector_bad_response', __( 'EditorialOrbit Cloud answered with a different security key. Try again.', 'editorialorbit' ), null );
		}

		return array(
			'result'    => $result,
			'keys'      => $keys,
			'cloud_key' => $key,
			'api_url'   => $api_url,
		);
	}

	/**
	 * Send one signed request.
	 *
	 * @param KeyPair           $keys      Signing keys.
	 * @param string            $method    Method.
	 * @param string            $api_url   Address.
	 * @param string            $path      Path.
	 * @param array<mixed>|null $body      Body.
	 * @param string            $cloud_key Cloud key to verify the answer with.
	 * @param array<mixed>      $query     Query.
	 * @param int               $timeout   Seconds.
	 * @param array<string>     $pinned    Cloud key ids to name in `X-EO-Cloud-Key-Id` (none: no header).
	 */
	private function send( KeyPair $keys, string $method, string $api_url, string $path, ?array $body, string $cloud_key, array $query, int $timeout, array $pinned = array() ): Reply|WP_Error {
		$client = ( new SignedClient( $keys ) )->with_identity( $this->environment(), null, true );
		$pinned = array() === $pinned ? array() : array( CloudKeys::HEADER => implode( ',', $pinned ) );

		return $client->send(
			$method,
			$api_url,
			$path,
			$body,
			$cloud_key,
			array(
				Headers::SITE_URL     => home_url( '/' ),
				'X-EO-Plugin-Version' => self::plugin_version(),
				'User-Agent'          => $this->user_agent(),
			) + $pinned,
			$query,
			$timeout
		);
	}

	/**
	 * Sort an answer.
	 *
	 * @param Reply|WP_Error $reply Answer.
	 */
	public static function sort( Reply|WP_Error $reply ): CloudResult {
		$unreachable = __( 'Couldn’t reach EditorialOrbit Cloud. Your site works as usual.', 'editorialorbit' );
		if ( $reply instanceof WP_Error ) {
			return new CloudResult( 'unreachable', 0, 'eorb_cloud_unreachable', $unreachable, null );
		}

		$code    = (string) ( $reply->error_code() ?? '' );
		$message = is_array( $reply->data ) && is_string( $reply->data['message'] ?? null ) ? $reply->data['message'] : '';

		if ( $reply->ok() ) {
			// SignedClient already refused a 2xx that didn't verify; be explicit anyway.
			return $reply->verified
				? new CloudResult( 'ok', $reply->status, '', '', $reply->data )
				: new CloudResult( 'unreachable', 502, 'eorb_connector_bad_response', $unreachable, null );
		}

		$kind = match ( true ) {
			401 === $reply->status && 'eorb_connector_unpaired' === $code => 'unpaired',
			401 === $reply->status && 'eorb_site_url_changed' === $code   => 'url_changed',
			402 === $reply->status && 'eorb_cloud_no_plan' === $code      => 'no_plan',
			403 === $reply->status && 'eorb_cloud_service_off' === $code  => 'service_off',
			429 === $reply->status, $reply->status >= 500, 0 === $reply->status => 'unreachable',
			default                                                         => 'rejected',
		};

		if ( 'unreachable' === $kind ) {
			return new CloudResult( 'unreachable', $reply->status, '' !== $code ? $code : 'eorb_cloud_unreachable', $unreachable, $reply->data );
		}

		return new CloudResult( $kind, $reply->status, '' !== $code ? $code : 'eorb_cloud_refused', '' !== $message ? $message : __( 'EditorialOrbit Cloud refused the request.', 'editorialorbit' ), $reply->data );
	}

	/**
	 * `EditorialOrbit/{version}; {home_url}` (security.md).
	 */
	public function user_agent(): string {
		return 'EditorialOrbit/' . self::plugin_version() . '; ' . home_url( '/' );
	}

	/**
	 * The running plugin version.
	 */
	public static function plugin_version(): string {
		return defined( 'EORB_VERSION' ) ? (string) EORB_VERSION : '0.0.0';
	}
}
