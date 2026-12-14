<?php
/**
 * Replay cache for request nonces (connector-protocol.md §4 step 3).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Signing;

defined( 'ABSPATH' ) || exit;

/**
 * Remembers each accepted nonce for 600 s: transient `eorb_cn_{sha1(nonce)}` on a WordPress site,
 * or an in-memory map (`memory()`, for the mock main site and plain-PHP tests). A nonce is
 * remembered only after its signature verified, so nobody can burn another sender's nonces.
 */
class NonceStore {

	public const TTL = 600;

	public const PREFIX = 'eorb_cn_';

	/**
	 * In-memory nonces (null = transients).
	 *
	 * @var array<string, true>|null
	 */
	private ?array $memory;

	/**
	 * Build a store.
	 *
	 * @param bool $in_memory Keep nonces in memory instead of transients.
	 */
	public function __construct( bool $in_memory = false ) {
		$this->memory = $in_memory ? array() : null;
	}

	/**
	 * An in-memory store.
	 */
	public static function memory(): self {
		return new self( true );
	}

	/**
	 * Whether a nonce was accepted in the last 600 s.
	 *
	 * @param string $nonce Nonce.
	 */
	public function seen( string $nonce ): bool {
		if ( null !== $this->memory ) {
			return isset( $this->memory[ $nonce ] );
		}

		return false !== get_transient( self::key( $nonce ) );
	}

	/**
	 * Remember an accepted nonce.
	 *
	 * @param string $nonce Nonce.
	 */
	public function remember( string $nonce ): void {
		if ( null !== $this->memory ) {
			$this->memory[ $nonce ] = true;
			return;
		}

		set_transient( self::key( $nonce ), 1, self::TTL );
	}

	/**
	 * Transient name of a nonce.
	 *
	 * @param string $nonce Nonce.
	 */
	public static function key( string $nonce ): string {
		return self::PREFIX . sha1( $nonce );
	}
}
