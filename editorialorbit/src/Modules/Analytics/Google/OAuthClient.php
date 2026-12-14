<?php
/**
 * "Sign in with Google": the consent URL (PKCE), the code exchange, refresh and revoke
 * (analytics.md §2, EO-ANA-002).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Google;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only scopes only. The `state` is `base64url(user_id . exp . HMAC)` with a 10-minute
 * expiry, checked on the `admin-post.php?action=eorb_google_oauth_callback` return.
 */
class OAuthClient {

	public const AUTH_URL   = 'https://accounts.google.com/o/oauth2/v2/auth';
	public const TOKEN_URL  = 'https://oauth2.googleapis.com/token';
	public const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';
	public const INFO_URL   = 'https://oauth2.googleapis.com/tokeninfo';
	public const SCOPES     = array(
		'https://www.googleapis.com/auth/analytics.readonly',
		'https://www.googleapis.com/auth/webmasters.readonly',
	);

	public const STATE_TTL = 600;

	/**
	 * Build the client.
	 *
	 * @param GoogleHttp $http HTTP.
	 */
	public function __construct( private GoogleHttp $http ) {}

	/**
	 * Where Google sends the person back.
	 */
	public static function redirect_uri(): string {
		return admin_url( 'admin-post.php?action=eorb_google_oauth_callback' );
	}

	/**
	 * The consent URL.
	 *
	 * @param string $client_id OAuth client ID.
	 * @param string $verifier  PKCE code verifier.
	 * @param string $state     Signed state.
	 */
	public function auth_url( string $client_id, string $verifier, string $state ): string {
		return add_query_arg(
			array(
				'client_id'              => rawurlencode( $client_id ),
				'redirect_uri'           => rawurlencode( self::redirect_uri() ),
				'response_type'          => 'code',
				'scope'                  => rawurlencode( implode( ' ', self::SCOPES ) ),
				'access_type'            => 'offline',
				'prompt'                 => 'consent',
				'include_granted_scopes' => 'true',
				'code_challenge'         => self::challenge( $verifier ),
				'code_challenge_method'  => 'S256',
				'state'                  => rawurlencode( $state ),
			),
			self::AUTH_URL
		);
	}

	/**
	 * A random PKCE verifier (43–128 characters).
	 */
	public static function verifier(): string {
		return self::base64url( random_bytes( 48 ) );
	}

	/**
	 * The S256 challenge of a verifier.
	 *
	 * @param string $verifier Verifier.
	 */
	public static function challenge( string $verifier ): string {
		return self::base64url( hash( 'sha256', $verifier, true ) );
	}

	/**
	 * A signed state for a user, valid 10 minutes.
	 *
	 * @param int      $user_id User.
	 * @param int|null $now     Now.
	 */
	public static function state( int $user_id, ?int $now = null ): string {
		$payload = $user_id . '.' . ( ( $now ?? time() ) + self::STATE_TTL );

		return self::base64url( $payload . '.' . hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) . 'eorb_google_oauth' ) );
	}

	/**
	 * The user a state was made for, or null when it is tampered with or expired.
	 *
	 * @param string   $state State.
	 * @param int|null $now   Now.
	 */
	public static function verify_state( string $state, ?int $now = null ): ?int {
		$raw = base64_decode( strtr( $state, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- base64url state.
		if ( false === $raw || 1 !== preg_match( '/^(\d+)\.(\d+)\.([0-9a-f]{64})$/', $raw, $m ) ) {
			return null;
		}
		$payload = $m[1] . '.' . $m[2];
		if ( ! hash_equals( hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) . 'eorb_google_oauth' ), $m[3] ) ) {
			return null;
		}
		if ( (int) $m[2] < ( $now ?? time() ) ) {
			return null;
		}

		return (int) $m[1];
	}

	/**
	 * Swap the code for tokens.
	 *
	 * @param string $client_id     Client ID.
	 * @param string $client_secret Client secret.
	 * @param string $code          Authorisation code.
	 * @param string $verifier      PKCE verifier.
	 * @return array{refresh_token: string, access_token: string, expires_in: int, email: string}
	 * @throws GoogleError When Google refuses.
	 */
	public function exchange( string $client_id, string $client_secret, string $code, string $verifier ): array {
		$body = $this->http->request(
			'POST',
			self::TOKEN_URL,
			null,
			null,
			array(
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'client_id'     => $client_id,
				'client_secret' => $client_secret,
				'redirect_uri'  => self::redirect_uri(),
				'code_verifier' => $verifier,
			)
		);

		$refresh = is_string( $body['refresh_token'] ?? null ) ? $body['refresh_token'] : '';
		$access  = is_string( $body['access_token'] ?? null ) ? $body['access_token'] : '';
		if ( '' === $refresh || '' === $access ) {
			throw new GoogleError( __( 'Google didn\'t return a long-lived token. Remove EditorialOrbit from your Google account\'s connected apps and try again.', 'editorialorbit' ), 400, 'no_refresh_token' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not HTML output.
		}

		$email = '';
		try {
			$info  = $this->http->request( 'GET', add_query_arg( 'access_token', rawurlencode( $access ), self::INFO_URL ) );
			$email = is_string( $info['email'] ?? null ) ? $info['email'] : '';
		} catch ( GoogleError $error ) {
			unset( $error ); // The email is only shown; the connection works without it.
		}

		return array(
			'refresh_token' => $refresh,
			'access_token'  => $access,
			'expires_in'    => (int) ( $body['expires_in'] ?? 3600 ),
			'email'         => $email,
		);
	}

	/**
	 * A fresh access token from the refresh token.
	 *
	 * @param string $client_id     Client ID.
	 * @param string $client_secret Client secret.
	 * @param string $refresh_token Refresh token.
	 * @return array{access_token: string, expires_in: int}
	 * @throws GoogleError `invalid_grant` when the person revoked access (reconnect).
	 */
	public function refresh( string $client_id, string $client_secret, string $refresh_token ): array {
		$body = $this->http->request(
			'POST',
			self::TOKEN_URL,
			null,
			null,
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $refresh_token,
				'client_id'     => $client_id,
				'client_secret' => $client_secret,
			)
		);

		return array(
			'access_token' => is_string( $body['access_token'] ?? null ) ? $body['access_token'] : '',
			'expires_in'   => (int) ( $body['expires_in'] ?? 3600 ),
		);
	}

	/**
	 * Revoke a token at Google (best effort: failures are ignored, TC-ANA-002l).
	 *
	 * @param string $token Refresh or access token.
	 */
	public function revoke( string $token ): bool {
		try {
			$this->http->request( 'POST', self::REVOKE_URL, null, null, array( 'token' => $token ) );
		} catch ( GoogleError $error ) {
			unset( $error );
			return false;
		}

		return true;
	}

	/**
	 * Base64url without padding.
	 *
	 * @param string $bytes Bytes.
	 */
	public static function base64url( string $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64url encoding.
	}
}
