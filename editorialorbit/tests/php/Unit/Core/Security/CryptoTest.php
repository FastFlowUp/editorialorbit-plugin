<?php
/**
 * Crypto and the Secrets resolver (security.md §2).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Security;

use EditorialOrbit\Core\Security\Crypto;
use EditorialOrbit\Core\Security\SecretUnavailable;
use EditorialOrbit\Core\Security\Secrets;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * EO-STO-002, EO-STO-003.
 */
final class CryptoTest extends TestCase {

	/**
	 * A constant reader over an array.
	 *
	 * @param array<string, mixed> $constants Constants.
	 */
	private static function reader( array $constants ): \Closure {
		return static fn( string $name ) => $constants[ $name ] ?? null;
	}

	/**
	 * Unique salts.
	 *
	 * @param string $suffix Changes the salts.
	 * @return array<string, string>
	 */
	private static function salts( string $suffix = '' ): array {
		return array(
			'AUTH_KEY'         => 'a1' . $suffix,
			'SECURE_AUTH_KEY'  => 'b2',
			'AUTH_SALT'        => 'c3',
			'SECURE_AUTH_SALT' => 'd4',
			'LOGGED_IN_SALT'   => 'e5',
		);
	}

	/**
	 * Round trip and stored format.
	 *
	 * @covers TC-STO-003
	 */
	public function test_it_round_trips_with_the_eo1_format(): void {
		$crypto = new Crypto( self::reader( self::salts() ) );
		$stored = $crypto->encrypt( 'AKIAEXAMPLE3F9A' );

		$this->assertMatchesRegularExpression( '/^eo1:[0-9a-f]{8}:/', $stored );
		$this->assertStringNotContainsString( 'AKIAEXAMPLE3F9A', $stored );
		$this->assertSame( 'AKIAEXAMPLE3F9A', $crypto->decrypt( $stored ) );
		$this->assertNotSame( $stored, $crypto->encrypt( 'AKIAEXAMPLE3F9A' ), 'A fresh nonce per value.' );
	}

	/**
	 * Changed salts fail safely.
	 *
	 * @covers TC-STO-003d
	 */
	public function test_changed_salts_raise_secret_unavailable(): void {
		$stored = ( new Crypto( self::reader( self::salts() ) ) )->encrypt( 'secret-value-123' );

		$this->expectException( SecretUnavailable::class );
		( new Crypto( self::reader( self::salts( 'rotated' ) ) ) )->decrypt( $stored );
	}

	/**
	 * Weak salts refuse; the override key works.
	 *
	 * @covers TC-STO-003e
	 */
	public function test_weak_salts_refuse_and_the_override_key_works(): void {
		$weak = array( 'AUTH_KEY' => 'put your unique phrase here' ) + self::salts();
		$this->assertFalse( ( new Crypto( self::reader( $weak ) ) )->can_encrypt() );

		$override = $weak + array( 'EORB_ENCRYPTION_KEY' => base64_encode( str_repeat( 'k', 32 ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- test key.
		$crypto   = new Crypto( self::reader( $override ) );
		$this->assertTrue( $crypto->can_encrypt() );
		$this->assertSame( 'x', $crypto->decrypt( $crypto->encrypt( 'x' ) ) );
	}

	/**
	 * Constant → saved → empty.
	 *
	 * @covers TC-STO-002d
	 */
	public function test_secrets_resolve_constant_then_saved_then_empty(): void {
		$crypto = new Crypto( self::reader( self::salts() ) );
		$saved  = $crypto->encrypt( 'saved-secret-value' );

		$only_constant = new Secrets( $crypto, self::reader( array( 'EORB_S3_SECRET' => 'constant-secret' ) ) );
		$this->assertSame( 'constant-secret', $only_constant->resolve( '', 'EORB_S3_SECRET' ) );
		$this->assertSame( 'constant-secret', $only_constant->resolve( $saved, 'EORB_S3_SECRET' ) );

		$no_constant = new Secrets( $crypto, self::reader( array() ) );
		$this->assertSame( 'saved-secret-value', $no_constant->resolve( $saved, 'EORB_S3_SECRET' ) );
		$this->assertSame( '', $no_constant->resolve( '', 'EORB_S3_SECRET' ) );
	}

	/**
	 * The mask shows the last 4 only.
	 *
	 * @covers TC-STO-003b
	 */
	public function test_mask_shows_last_four_only(): void {
		$crypto  = new Crypto( self::reader( self::salts() ) );
		$secrets = new Secrets( $crypto, self::reader( array() ) );
		$mask    = $secrets->mask( $crypto->encrypt( 'AKIAEXAMPLEKEY3F9A' ), 'EORB_S3_KEY' );

		$this->assertSame(
			array(
				'set'         => true,
				'last4'       => '3F9A',
				'locked'      => false,
				'unavailable' => false,
			),
			$mask
		);
		$json = (string) json_encode( $mask ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- unit test without WordPress.
		$this->assertStringNotContainsString( 'AKIA', $json );
	}
}
