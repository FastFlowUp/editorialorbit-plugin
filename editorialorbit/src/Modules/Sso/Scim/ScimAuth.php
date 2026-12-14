<?php
/**
 * Bearer-key authentication, HTTPS rule and rate limits for the SCIM routes (sso.md §6).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Scim;

use EditorialOrbit\Modules\Sso\Connections\Connection;
use EditorialOrbit\Modules\Sso\Connections\ConnectionRepository;
use EditorialOrbit\Modules\Sso\Support\SsoLog;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * The `permission_callback` of every SCIM route. Cookies and nonces are ignored: only
 * `Authorization: Bearer eorb_scim_…` counts. The key's connection must be active with
 * automatic account updates on. HTTPS is required except in a `local` environment with
 * `EORB_SSO_ALLOW_HTTP_SCIM`. Limits: 600 requests a minute per key; after 10 bad keys in a
 * minute from one IP address, every request from it gets `429`.
 */
class ScimAuth {

	public const KEY_LIMIT     = 600;
	public const BAD_KEY_LIMIT = 10;

	/**
	 * Keys.
	 *
	 * @var ScimTokenRepository
	 */
	private ScimTokenRepository $tokens;

	/**
	 * Connections.
	 *
	 * @var ConnectionRepository
	 */
	private ConnectionRepository $connections;

	/**
	 * The authenticated connection for this request.
	 *
	 * @var Connection|null
	 */
	private ?Connection $connection = null;

	/**
	 * The key row used.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $token = null;

	/**
	 * The key row this request used, or null before the check.
	 *
	 * @return array<string, mixed>|null
	 */
	public function token(): ?array {
		return $this->token;
	}

	/**
	 * The request checked last.
	 *
	 * @var object|null
	 */
	private ?object $checked_request = null;

	/**
	 * Result for `$checked_request`.
	 *
	 * @var true|WP_Error|null
	 */
	private $checked_result = null;

	/**
	 * Build.
	 *
	 * @param ScimTokenRepository  $tokens      Keys.
	 * @param ConnectionRepository $connections Connections.
	 */
	public function __construct( ScimTokenRepository $tokens, ConnectionRepository $connections ) {
		$this->tokens      = $tokens;
		$this->connections = $connections;
	}

	/**
	 * Permission check.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function check( $request ) {
		// Checked once per request, however often WordPress asks.
		if ( $request === $this->checked_request && null !== $this->checked_result ) {
			return $this->checked_result;
		}
		$this->checked_request = $request;
		$this->checked_result  = $this->authenticate( $request );

		return $this->checked_result;
	}

	/**
	 * The check itself.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	private function authenticate( $request ) {
		$this->connection = null;
		$this->token      = null;
		$ip               = SsoLog::ip();

		if ( ! self::secure_enough() ) {
			return ( new ScimError( 403, '', 'Automatic account updates need HTTPS.' ) )->to_wp_error();
		}

		$bad_key = 'eorb_scim_bad_' . md5( $ip );
		if ( (int) get_transient( $bad_key ) >= self::BAD_KEY_LIMIT ) {
			return ( new ScimError( 429, 'tooMany', 'Too many requests with a wrong key. Wait a minute.' ) )->to_wp_error();
		}

		$header = (string) $request->get_header( 'authorization' );
		$key    = 1 === preg_match( '/^\s*Bearer\s+(\S+)\s*$/i', $header, $m ) ? $m[1] : '';
		$token  = '' === $key ? null : $this->tokens->find_live_by_key( $key );
		$conn   = null === $token ? null : $this->connections->find( $token['connection_id'] );

		if ( null === $token || null === $conn || ! $conn->is_active() || 1 !== $conn->int( 'scim_enabled' ) ) {
			set_transient( $bad_key, (int) get_transient( $bad_key ) + 1, MINUTE_IN_SECONDS );
			return ( new ScimError( 401, '', 'The provisioning key is missing, removed or not for this site.' ) )->to_wp_error();
		}

		$rate_key = 'eorb_scim_rate_' . $token['id'];
		$count    = (int) get_transient( $rate_key ) + 1;
		set_transient( $rate_key, $count, MINUTE_IN_SECONDS );
		if ( $count > self::KEY_LIMIT ) {
			return ( new ScimError( 429, 'tooMany', 'Too many requests with this key. Wait a minute.' ) )->to_wp_error();
		}

		$this->tokens->touch( $token, $ip );
		$this->connection = $conn;
		$this->token      = $token;

		return true;
	}

	/**
	 * The connection of the current request.
	 *
	 * @throws ScimError `401` when called outside an authenticated request.
	 */
	public function connection(): Connection {
		if ( null === $this->connection ) {
			throw new ScimError( 401, '', 'Not authenticated.' );
		}

		return $this->connection;
	}

	/**
	 * Whether the request may go over plain HTTP.
	 */
	public static function secure_enough(): bool {
		if ( is_ssl() ) {
			return true;
		}

		return 'local' === wp_get_environment_type() && defined( 'EORB_SSO_ALLOW_HTTP_SCIM' ) && (bool) constant( 'EORB_SSO_ALLOW_HTTP_SCIM' );
	}
}
