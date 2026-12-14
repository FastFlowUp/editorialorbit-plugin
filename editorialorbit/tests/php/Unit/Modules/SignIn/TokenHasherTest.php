<?php
/**
 * Invite and sign-in link keys: random, base64url, stored only as an HMAC.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\SignIn;

use EditorialOrbit\Modules\SignIn\Tokens\TokenHasher;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * EO-AUTH-005 (auth.md §4, AUTH business rule 7).
 */
final class TokenHasherTest extends TestCase {

	/**
	 * Hasher with fixed salts.
	 *
	 * @param string $ikm Keying material.
	 */
	private static function hasher( string $ikm = 'keys-and-salts' ): TokenHasher {
		return new TokenHasher(
			array(
				'ikm'  => $ikm,
				'salt' => 'logged-in-salt',
			)
		);
	}

	/**
	 * Keys are 43 base64url characters and never repeat.
	 *
	 * @covers TC-AUTH-005b
	 */
	public function test_keys_are_random_base64url(): void {
		$hasher = self::hasher();
		$keys   = array();
		for ( $i = 0; $i < 50; $i++ ) {
			$key = $hasher->new_key();
			$this->assertTrue( TokenHasher::is_key( $key ), $key );
			$keys[ $key ] = true;
		}

		$this->assertCount( 50, $keys );
		$this->assertFalse( TokenHasher::is_key( 'short' ) );
		$this->assertFalse( TokenHasher::is_key( str_repeat( '+', 43 ) ) );
	}

	/**
	 * The stored hash is an HMAC-SHA256 under an HKDF key: hex, stable, salt-bound, and never the key.
	 *
	 * @covers TC-AUTH-005b
	 */
	public function test_hash_is_keyed_and_compared_in_constant_time(): void {
		$hasher = self::hasher();
		$key    = $hasher->new_key();
		$hash   = $hasher->hash( $key );

		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $hash );
		$this->assertSame( $hash, $hasher->hash( $key ) );
		$this->assertStringNotContainsString( $key, $hash );
		$this->assertNotSame( hash( 'sha256', $key ), $hash );
		$this->assertNotSame( $hash, self::hasher( 'other-salts' )->hash( $key ) );

		$expected = hash_hmac( 'sha256', $key, hash_hkdf( 'sha256', 'keys-and-salts', 32, 'editorialorbit/auth-tokens/v1', 'logged-in-salt' ) );
		$this->assertSame( $expected, $hash );

		$this->assertTrue( $hasher->matches( $key, $hash ) );
		$this->assertFalse( $hasher->matches( $key . 'x', $hash ) );
	}
}
