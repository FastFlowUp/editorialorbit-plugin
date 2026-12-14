<?php
/**
 * Requests this site sent to the provider: single use, 10 minutes (sso.md §6 "Replay").
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Saml;

defined( 'ABSPATH' ) || exit;

/**
 * Keyed by `sha256(request ID)`; the value binds the request to its connection and to the
 * RelayState nonce, so a response is accepted only with the RelayState that went out with it.
 * No cookie is needed at the ACS (the cross-site POST works with SameSite=Lax).
 */
class RequestStore {

	public const TTL     = 10 * MINUTE_IN_SECONDS;
	private const PREFIX = 'eorb_sso_req_';

	/**
	 * Remember a request.
	 *
	 * @param string $request_id    AuthnRequest or LogoutRequest ID.
	 * @param int    $connection_id Connection.
	 * @param string $nonce         RelayState nonce.
	 */
	public function remember( string $request_id, int $connection_id, string $nonce ): void {
		set_transient(
			self::PREFIX . hash( 'sha256', $request_id ),
			array(
				'connection_id' => $connection_id,
				'nonce'         => $nonce,
			),
			self::TTL
		);
	}

	/**
	 * Whether a request is known for this connection and nonce (not used up).
	 *
	 * @param string $request_id    Request ID.
	 * @param int    $connection_id Connection.
	 * @param string $nonce         RelayState nonce.
	 */
	public function matches( string $request_id, int $connection_id, string $nonce ): bool {
		$value = get_transient( self::PREFIX . hash( 'sha256', $request_id ) );

		return is_array( $value )
			&& (int) ( $value['connection_id'] ?? 0 ) === $connection_id
			&& hash_equals( (string) ( $value['nonce'] ?? '' ), $nonce );
	}

	/**
	 * Use a request up.
	 *
	 * @param string $request_id Request ID.
	 */
	public function consume( string $request_id ): void {
		delete_transient( self::PREFIX . hash( 'sha256', $request_id ) );
	}
}
