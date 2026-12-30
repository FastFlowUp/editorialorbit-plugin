<?php
/**
 * The OAuth 2.1 authorization server for agents: registration, codes, tokens and revocation
 * (agents.md §4.2, EO-AGT-007, EO-AGT-008).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents\OAuth;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Modules\Agents\AgentClient;
use EditorialOrbit\Modules\Agents\AgentsSettings;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Public clients only; PKCE S256 required; tokens bound to the MCP address (`resource`, RFC 8707).
 * Clients identify themselves with a Client ID Metadata Document (an https `client_id`, the
 * current MCP way) or through dynamic registration (RFC 7591, kept for older clients, R511).
 * Codes live 10 minutes and work once; access tokens 1 hour; refresh tokens 30 days, rotated on
 * each use; reusing a used code or refresh token revokes its whole family.
 *
 * @phpstan-type Client array{client_id: string, name: string, redirect_uris: list<string>, software_id: string|null}
 */
class AuthorizationServer {

	public const CODE_TTL    = 600;
	public const ACCESS_TTL  = 3600;
	public const REFRESH_TTL = 30 * DAY_IN_SECONDS;

	/**
	 * Largest Client ID Metadata Document read (bytes).
	 */
	private const CIMD_MAX = 5120;

	/**
	 * Build the server.
	 *
	 * @param ClientRepository    $clients  Connections.
	 * @param TokenRepository     $tokens   Tokens.
	 * @param AgentsSettings      $settings Settings.
	 * @param ActivityLogger|null $activity Activity log.
	 * @param Notifier|null       $notifier Notifications.
	 */
	public function __construct( private ClientRepository $clients, private TokenRepository $tokens, private AgentsSettings $settings, private ?ActivityLogger $activity = null, private ?Notifier $notifier = null ) {
	}

	/**
	 * Whether a redirect URI may be registered: https, or http on a loopback host (RFC 8252),
	 * and already a clean URL. One that sanitising would change is refused rather than changed:
	 * the address must equal the client's own, character for character (OAuth 2.1 §2.3).
	 *
	 * @param mixed $uri URI.
	 */
	public static function valid_redirect( $uri ): bool {
		if ( ! is_string( $uri ) || strlen( $uri ) > 2048 || str_contains( $uri, '#' ) ) {
			return false;
		}
		$parts = wp_parse_url( $uri );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) || isset( $parts['user'] ) || esc_url_raw( $uri, array( 'http', 'https' ) ) !== $uri ) {
			return false;
		}
		$scheme = strtolower( $parts['scheme'] );
		$host   = strtolower( $parts['host'] );

		return 'https' === $scheme || ( 'http' === $scheme && in_array( $host, array( '127.0.0.1', 'localhost', '[::1]' ), true ) );
	}

	/**
	 * The redirect URIs of a registration or metadata document that may be kept, sanitised.
	 *
	 * @param array<mixed> $uris Addresses.
	 * @return list<string>
	 */
	private static function clean_redirects( array $uris ): array {
		$out = array();
		foreach ( $uris as $uri ) {
			$clean = is_string( $uri ) ? esc_url_raw( $uri, array( 'http', 'https' ) ) : '';
			if ( $clean === $uri && self::valid_redirect( $clean ) ) {
				$out[] = $clean;
			}
		}

		return $out;
	}

	/**
	 * RFC 7591 dynamic registration.
	 *
	 * @param array<string, mixed> $input `client_name`, `redirect_uris`, `software_id`.
	 * @return array{status: int, body: array<string, mixed>}
	 */
	public function register( array $input ): array {
		$uris = $input['redirect_uris'] ?? null;
		if ( ! is_array( $uris ) || array() === $uris || count( $uris ) > 5 ) {
			return self::oauth_error( 'invalid_redirect_uri', 'Send one to five redirect_uris.', 400 );
		}
		$clean = self::clean_redirects( $uris );
		if ( count( $clean ) !== count( $uris ) ) {
			return self::oauth_error( 'invalid_redirect_uri', 'Redirect URIs must use https, or http on 127.0.0.1 or localhost.', 400 );
		}
		$name = is_string( $input['client_name'] ?? null ) ? trim( sanitize_text_field( $input['client_name'] ) ) : '';
		$name = '' === $name ? 'Agent' : mb_substr( $name, 0, 100 );

		$client_id = 'eoc_' . TokenRepository::random( 24 );
		$this->clients->insert(
			array(
				'user_id'       => 0,
				'name'          => $name,
				'auth_type'     => AgentClient::AUTH_OAUTH,
				'client_id'     => $client_id,
				'redirect_uris' => $clean,
				'software_id'   => is_string( $input['software_id'] ?? null ) ? sanitize_text_field( $input['software_id'] ) : null,
				'status'        => AgentClient::STATUS_PENDING,
			)
		);

		return array(
			'status' => 201,
			'body'   => array(
				'client_id'                  => $client_id,
				'client_id_issued_at'        => time(),
				'client_name'                => $name,
				'redirect_uris'              => $clean,
				'token_endpoint_auth_method' => 'none',
				'grant_types'                => array( 'authorization_code', 'refresh_token' ),
				'response_types'             => array( 'code' ),
			),
		);
	}

	/**
	 * The client behind a client ID: a registration, or a Client ID Metadata Document.
	 *
	 * @param string $client_id Client ID.
	 * @phpstan-return Client|null
	 */
	public function client( string $client_id ): ?array {
		if ( str_starts_with( $client_id, 'https://' ) ) {
			return $this->metadata_document( $client_id );
		}
		$row = $this->clients->registration( $client_id );
		if ( null === $row ) {
			return null;
		}

		return array(
			'client_id'     => $client_id,
			'name'          => $row->name,
			'redirect_uris' => $row->redirect_uris,
			'software_id'   => $row->software_id,
		);
	}

	/**
	 * Fetch and check a Client ID Metadata Document (cached for an hour).
	 *
	 * @param string $url The client ID.
	 * @phpstan-return Client|null
	 */
	private function metadata_document( string $url ): ?array {
		$parts = wp_parse_url( $url );
		if ( strlen( $url ) > 191 || esc_url_raw( $url, array( 'https' ) ) !== $url || ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['path'] ) || '/' === $parts['path'] || isset( $parts['fragment'] ) || isset( $parts['user'] ) ) {
			return null;
		}
		$key    = 'eorb_agt_cimd_' . md5( $url );
		$cached = get_transient( $key );
		if ( is_array( $cached ) && isset( $cached['client_id'], $cached['name'], $cached['redirect_uris'] ) && is_array( $cached['redirect_uris'] ) ) {
			return array(
				'client_id'     => (string) $cached['client_id'],
				'name'          => (string) $cached['name'],
				'redirect_uris' => array_values( array_map( 'strval', $cached['redirect_uris'] ) ),
				'software_id'   => isset( $cached['software_id'] ) ? (string) $cached['software_id'] : null,
			);
		}

		/**
		 * Filters the Client ID Metadata Document before it is fetched (tests, allow lists).
		 *
		 * @param array<string, mixed>|null $document Document, or null to fetch it.
		 * @param string                    $url      The client ID.
		 */
		$document = apply_filters( 'eorb_agent_client_metadata', null, $url );
		if ( ! is_array( $document ) ) {
			$response = wp_safe_remote_get(
				$url,
				array(
					'timeout'             => 5,
					'redirection'         => 0,
					'limit_response_size' => self::CIMD_MAX,
					'headers'             => array( 'Accept' => 'application/json' ),
				)
			);
			if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
				return null;
			}
			$document = json_decode( wp_remote_retrieve_body( $response ), true );
		}
		if ( ! is_array( $document ) || ( $document['client_id'] ?? null ) !== $url || ! is_array( $document['redirect_uris'] ?? null ) ) {
			return null;
		}
		$uris = self::clean_redirects( $document['redirect_uris'] );
		if ( array() === $uris || 'none' !== ( $document['token_endpoint_auth_method'] ?? 'none' ) ) {
			return null;
		}
		$name   = is_string( $document['client_name'] ?? null ) ? mb_substr( trim( sanitize_text_field( $document['client_name'] ) ), 0, 100 ) : '';
		$client = array(
			'client_id'     => $url,
			'name'          => '' === $name ? (string) $parts['host'] : $name,
			'redirect_uris' => array_slice( $uris, 0, 10 ),
			'software_id'   => is_string( $document['software_id'] ?? null ) ? sanitize_text_field( $document['software_id'] ) : null,
		);
		set_transient( $key, $client, HOUR_IN_SECONDS );

		return $client;
	}

	/**
	 * Check an authorization request (the consent screen's query).
	 *
	 * @param array<string, mixed> $query Query parameters.
	 * @return array{ok: bool, client: array<string, mixed>|null, error: string|null, redirect: bool, params: array<string, string>}
	 */
	public function check_authorize( array $query ): array {
		$params = array();
		foreach ( array( 'client_id', 'redirect_uri', 'response_type', 'code_challenge', 'code_challenge_method', 'state', 'resource', 'scope' ) as $key ) {
			$params[ $key ] = isset( $query[ $key ] ) && is_string( $query[ $key ] ) ? $query[ $key ] : '';
		}
		$out = array(
			'ok'       => false,
			'client'   => null,
			'error'    => 'invalid_request',
			'redirect' => false,
			'params'   => $params,
		);

		$client = '' === $params['client_id'] ? null : $this->client( $params['client_id'] );
		if ( null === $client || ! in_array( $params['redirect_uri'], $client['redirect_uris'], true ) ) {
			return $out; // Never redirect to an address the client didn't register.
		}
		$out['client']   = $client;
		$out['redirect'] = true;

		if ( 'code' !== $params['response_type'] ) {
			$out['error'] = 'unsupported_response_type';
			return $out;
		}
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{43,128}$/', $params['code_challenge'] ) || 'S256' !== $params['code_challenge_method'] ) {
			return $out; // PKCE S256 only; `plain` is refused.
		}
		if ( '' !== $params['resource'] && untrailingslashit( $params['resource'] ) !== untrailingslashit( Metadata::mcp_url() ) ) {
			$out['error'] = 'invalid_target';
			return $out;
		}

		$out['ok']    = true;
		$out['error'] = null;

		return $out;
	}

	/**
	 * Allow: connect the client for the person and issue a code.
	 *
	 * @param array<string, mixed>  $client    Checked client.
	 * @param array<string, string> $params   Checked parameters.
	 * @param WP_User               $user      Person.
	 * @param string[]              $abilities Abilities the person ticked.
	 * @return string The code.
	 */
	public function issue_code( array $client, array $params, WP_User $user, array $abilities ): string {
		$existing = $this->clients->for_user( (string) $client['client_id'], $user->ID );
		if ( null === $existing ) {
			$id = $this->clients->insert(
				array(
					'user_id'       => $user->ID,
					'name'          => (string) $client['name'],
					'auth_type'     => AgentClient::AUTH_OAUTH,
					'client_id'     => (string) $client['client_id'],
					'redirect_uris' => $client['redirect_uris'],
					'software_id'   => $client['software_id'],
					'abilities'     => $abilities,
				)
			);
			$this->connected( $id, $user );
		} else {
			$id = $existing->id;
			$this->clients->update(
				$id,
				array(
					'name'       => (string) $client['name'],
					'abilities'  => $abilities,
					'status'     => AgentClient::STATUS_ACTIVE,
					'revoked_at' => null,
				)
			);
			if ( AgentClient::STATUS_ACTIVE !== $existing->status ) {
				$this->connected( $id, $user );
			}
		}

		return $this->tokens->issue(
			TokenRepository::KIND_CODE,
			$id,
			$user->ID,
			self::CODE_TTL,
			array(
				'family_id'      => bin2hex( random_bytes( 16 ) ),
				'code_challenge' => $params['code_challenge'],
				'redirect_uri'   => $params['redirect_uri'],
				'resource'       => Metadata::mcp_url(),
				'abilities'      => $abilities,
			)
		);
	}

	/**
	 * `POST /oauth/token`.
	 *
	 * @param array<string, mixed> $input Form or JSON parameters.
	 * @return array{status: int, body: array<string, mixed>}
	 */
	public function token( array $input ): array {
		if ( $this->settings->is_off() ) {
			return self::oauth_error( 'eorb_agents_off', __( 'Agent access is turned off on this site.', 'editorialorbit' ), 403 );
		}
		$grant = (string) ( $input['grant_type'] ?? '' );
		if ( isset( $input['resource'] ) && '' !== $input['resource'] && untrailingslashit( (string) $input['resource'] ) !== untrailingslashit( Metadata::mcp_url() ) ) {
			return self::oauth_error( 'invalid_target', 'This server only issues tokens for its own MCP address.', 400 );
		}

		if ( 'authorization_code' === $grant ) {
			return $this->exchange_code( $input );
		}
		if ( 'refresh_token' === $grant ) {
			return $this->refresh( $input );
		}

		return self::oauth_error( 'unsupported_grant_type', 'Use authorization_code or refresh_token.', 400 );
	}

	/**
	 * Code → tokens.
	 *
	 * @param array<string, mixed> $input Parameters.
	 * @return array{status: int, body: array<string, mixed>}
	 */
	private function exchange_code( array $input ): array {
		$code     = (string) ( $input['code'] ?? '' );
		$verifier = (string) ( $input['code_verifier'] ?? '' );
		if ( '' === $code || 1 !== preg_match( '/^[A-Za-z0-9._~-]{43,128}$/', $verifier ) ) {
			return self::oauth_error( 'invalid_request', 'Send code and code_verifier.', 400 );
		}
		$row = $this->tokens->find( TokenRepository::KIND_CODE, $code );
		if ( null === $row ) {
			return self::oauth_error( 'invalid_grant', 'The code is not valid.', 400 );
		}
		if ( null !== $row['used_at'] || ! $this->tokens->mark_used( $row['id'] ) ) {
			// A code used twice: every token from it goes (OAuth 2.1 §4.1.3).
			$this->tokens->revoke_family( (string) $row['family_id'] );
			return self::oauth_error( 'invalid_grant', 'The code was already used.', 400 );
		}
		$client = $this->clients->find( $row['agent_client_id'] );
		$expect = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE S256.
		if (
			strtotime( $row['expires_at'] . ' UTC' ) < time()
			|| null === $client
			|| (string) ( $input['client_id'] ?? '' ) !== (string) $client->client_id
			|| (string) ( $input['redirect_uri'] ?? '' ) !== (string) $row['redirect_uri']
			|| ! hash_equals( (string) $row['code_challenge'], $expect )
		) {
			return self::oauth_error( 'invalid_grant', 'The code doesn\'t match this request.', 400 );
		}

		return $this->pair( $client, $row['user_id'], (string) $row['family_id'], $row['abilities'] );
	}

	/**
	 * Refresh token → a new pair; the used one is spent.
	 *
	 * @param array<string, mixed> $input Parameters.
	 * @return array{status: int, body: array<string, mixed>}
	 */
	private function refresh( array $input ): array {
		$row = $this->tokens->find( TokenRepository::KIND_REFRESH, (string) ( $input['refresh_token'] ?? '' ) );
		if ( null === $row ) {
			return self::oauth_error( 'invalid_grant', 'The refresh token is not valid.', 400 );
		}
		if ( null !== $row['used_at'] || ! $this->tokens->mark_used( $row['id'] ) ) {
			$this->tokens->revoke_family( (string) $row['family_id'] );
			return self::oauth_error( 'invalid_grant', 'The refresh token was already used.', 400 );
		}
		$client = $this->clients->find( $row['agent_client_id'] );
		if ( strtotime( $row['expires_at'] . ' UTC' ) < time() || null === $client || ( isset( $input['client_id'] ) && (string) $input['client_id'] !== (string) $client->client_id ) || AgentClient::STATUS_REVOKED === $client->status || AgentClient::STATUS_EXPIRED === $client->status ) {
			return self::oauth_error( 'invalid_grant', 'The refresh token is not valid.', 400 );
		}

		return $this->pair( $client, $row['user_id'], (string) $row['family_id'], $row['abilities'] );
	}

	/**
	 * Issue an access and a refresh token in one family.
	 *
	 * @param AgentClient   $client    Connection.
	 * @param int           $user_id   Person.
	 * @param string        $family    Family.
	 * @param string[]|null $abilities Abilities.
	 * @return array{status: int, body: array<string, mixed>}
	 */
	private function pair( AgentClient $client, int $user_id, string $family, ?array $abilities ): array {
		$extra = array(
			'family_id' => $family,
			'resource'  => Metadata::mcp_url(),
			'abilities' => $abilities,
		);

		return array(
			'status' => 200,
			'body'   => array(
				'access_token'  => $this->tokens->issue( TokenRepository::KIND_ACCESS, $client->id, $user_id, self::ACCESS_TTL, $extra ),
				'token_type'    => 'Bearer',
				'expires_in'    => self::ACCESS_TTL,
				'refresh_token' => $this->tokens->issue( TokenRepository::KIND_REFRESH, $client->id, $user_id, self::REFRESH_TTL, $extra ),
				'scope'         => Metadata::SCOPE,
			),
		);
	}

	/**
	 * `POST /oauth/revoke` (RFC 7009): always 200.
	 *
	 * @param array<string, mixed> $input `token`, `token_type_hint`.
	 */
	public function revoke( array $input ): void {
		$token = (string) ( $input['token'] ?? '' );
		if ( '' === $token ) {
			return;
		}
		$refresh = $this->tokens->find( TokenRepository::KIND_REFRESH, $token );
		if ( null !== $refresh ) {
			$this->tokens->revoke_family( (string) $refresh['family_id'] );
			return;
		}
		$access = $this->tokens->find( TokenRepository::KIND_ACCESS, $token );
		if ( null !== $access ) {
			$this->tokens->delete( $access['id'] );
		}
	}

	/**
	 * A newly allowed connection: activity, hook and notification.
	 *
	 * @param int     $id   Connection.
	 * @param WP_User $user Person.
	 */
	private function connected( int $id, WP_User $user ): void {
		$client = $this->clients->find( $id );
		if ( null === $client ) {
			return;
		}
		$this->activity?->log(
			'agent.connected',
			'agent',
			$id,
			array(
				'meta' => array(
					'agent_client_id' => $id,
					'agent_name'      => $client->name,
					'auth_type'       => $client->auth_type,
				),
			)
		);

		/**
		 * Fires when a person connects an agent (hooks.md).
		 *
		 * @param AgentClient $client Connection.
		 * @param WP_User     $user   Person.
		 */
		do_action( 'eorb_agent_connected', $client, $user );

		$this->notifier?->notify(
			'agent_connected',
			$this->notifier->users_with_capability( 'eorb_manage_integrations' ),
			array(
				'actor_id'    => $user->ID,
				'object_type' => 'agent',
				'object_id'   => $id,
				'capability'  => 'eorb_manage_integrations',
				'link'        => 'admin.php?page=eorb-settings&tab=agents',
				'vars'        => array(
					'agent'   => $client->name,
					'person'  => $user->display_name,
					/* translators: 1: person, 2: agent. */
					'details' => sprintf( __( '%1$s connected %2$s. It works as them and can never do more than they can.', 'editorialorbit' ), $user->display_name, $client->name ),
				),
			)
		);
	}

	/**
	 * An OAuth error body.
	 *
	 * @param string $error       Code.
	 * @param string $description Description.
	 * @param int    $status      HTTP status.
	 * @return array{status: int, body: array<string, mixed>}
	 */
	public static function oauth_error( string $error, string $description, int $status ): array {
		return array(
			'status' => $status,
			'body'   => array(
				'error'             => $error,
				'error_description' => $description,
			),
		);
	}
}
