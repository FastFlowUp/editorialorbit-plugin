<?php
/**
 * The Google access token, cached in an encrypted transient (`eorb_google_at`).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Google;

use EditorialOrbit\Core\Security\Crypto;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * TTL = `expires_in − 60` seconds, so a token is never used in its last minute.
 */
class TokenCache {

	public const TRANSIENT = 'eorb_google_at';

	/**
	 * Build the cache.
	 *
	 * @param Crypto $crypto Encryption.
	 */
	public function __construct( private Crypto $crypto ) {}

	/**
	 * The cached token, or null.
	 */
	public function get(): ?string {
		$stored = get_transient( self::TRANSIENT );
		if ( ! is_string( $stored ) || '' === $stored ) {
			return null;
		}
		try {
			$token = $this->crypto->decrypt( $stored );
		} catch ( Throwable $error ) {
			unset( $error );
			return null;
		}

		return '' === $token ? null : $token;
	}

	/**
	 * Keep a token.
	 *
	 * @param string $token      Access token.
	 * @param int    $expires_in Seconds Google gave it.
	 */
	public function put( string $token, int $expires_in ): void {
		if ( ! $this->crypto->can_encrypt() ) {
			return;
		}
		set_transient( self::TRANSIENT, $this->crypto->encrypt( $token ), max( 60, $expires_in - 60 ) );
	}

	/**
	 * Forget the token (disconnect, credentials changed).
	 */
	public function clear(): void {
		delete_transient( self::TRANSIENT );
	}
}
