<?php
/**
 * JWKS cache test double.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\Sso\Oidc;

use EditorialOrbit\Modules\Sso\Oidc\JwksCache;

/**
 * A JWKS cache with an in-memory store and a counted fetcher.
 */
final class MemoryJwks extends JwksCache {

	/**
	 * Stored values.
	 *
	 * @var array<string, array<mixed>>
	 */
	public array $store = array();

	/**
	 * JWKS documents served, in order (the last one repeats).
	 *
	 * @var list<array<mixed>>
	 */
	public array $documents = array();

	/**
	 * Fetches made.
	 *
	 * @var int
	 */
	public int $fetches = 0;

	/**
	 * Serve the next document.
	 *
	 * @param string $url Address.
	 * @return array<mixed>|null
	 */
	protected function fetch( string $url ): ?array {
		unset( $url );
		$doc = $this->documents[ min( $this->fetches, count( $this->documents ) - 1 ) ] ?? null;
		++$this->fetches;

		return $doc;
	}

	/**
	 * Read.
	 *
	 * @param string $key Key.
	 * @return array<mixed>|null
	 */
	protected function load( string $key ): ?array {
		return $this->store[ $key ] ?? null;
	}

	/**
	 * Write.
	 *
	 * @param string       $key   Key.
	 * @param array<mixed> $value Value.
	 * @param int          $ttl   Seconds.
	 */
	protected function save( string $key, array $value, int $ttl ): void {
		unset( $ttl );
		$this->store[ $key ] = $value;
	}
}
