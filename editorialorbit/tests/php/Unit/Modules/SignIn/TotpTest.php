<?php
/**
 * TOTP (RFC 6238), Base32 (RFC 4648) and backup code shapes.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\SignIn;

use EditorialOrbit\Modules\SignIn\TwoStep\BackupCodes;
use EditorialOrbit\Modules\SignIn\TwoStep\Base32;
use EditorialOrbit\Modules\SignIn\TwoStep\Totp;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * EO-AUTH-016, EO-AUTH-017, EO-AUTH-018 (auth.md §5.1, §5.2).
 */
final class TotpTest extends TestCase {

	/**
	 * The RFC 6238 Appendix B SHA-1 seed.
	 */
	private const SEED = '12345678901234567890';

	/**
	 * Appendix B SHA-1 vectors (8 digits), and their 6-digit truncation.
	 *
	 * @covers TC-AUTH-016e
	 */
	public function test_rfc_6238_appendix_b_vectors(): void {
		$vectors = array(
			59          => '94287082',
			1111111109  => '07081804',
			1111111111  => '14050471',
			1234567890  => '89005924',
			2000000000  => '69279037',
			20000000000 => '65353130',
		);
		foreach ( $vectors as $time => $code ) {
			$this->assertSame( $code, Totp::code( self::SEED, Totp::step( $time ), 8 ), (string) $time );
			$this->assertSame( substr( $code, 2 ), Totp::code( self::SEED, Totp::step( $time ) ), (string) $time );
		}
	}

	/**
	 * One step either side is accepted; two aren't.
	 *
	 * @covers TC-AUTH-017b
	 */
	public function test_window_is_one_step_either_side(): void {
		$now  = 1_800_000_000;
		$step = Totp::step( $now );
		foreach ( array( -1, 0, 1 ) as $offset ) {
			$result = Totp::verify( self::SEED, Totp::code( self::SEED, $step + $offset ), $now );
			$this->assertSame( $step + $offset, $result['step'], "offset {$offset}" );
		}
		foreach ( array( -2, 2 ) as $offset ) {
			$this->assertNull( Totp::verify( self::SEED, Totp::code( self::SEED, $step + $offset ), $now )['step'], "offset {$offset}" );
		}
	}

	/**
	 * A step at or before the last one used is refused as reused.
	 *
	 * @covers TC-AUTH-017c
	 */
	public function test_used_steps_are_refused(): void {
		$now    = 1_800_000_000;
		$step   = Totp::step( $now );
		$result = Totp::verify( self::SEED, Totp::code( self::SEED, $step ), $now, $step );
		$this->assertNull( $result['step'] );
		$this->assertTrue( $result['reused'] );

		$older = Totp::verify( self::SEED, Totp::code( self::SEED, $step - 1 ), $now, $step );
		$this->assertTrue( $older['reused'] );

		$this->assertSame( $step + 1, Totp::verify( self::SEED, Totp::code( self::SEED, $step + 1 ), $now, $step )['step'] );
	}

	/**
	 * Pasted codes with spaces or dashes work; anything else isn't six digits.
	 *
	 * @covers TC-AUTH-017
	 */
	public function test_pasted_codes(): void {
		$now  = 1_800_000_000;
		$code = Totp::code( self::SEED, Totp::step( $now ) );
		$this->assertNotNull( Totp::verify( self::SEED, substr( $code, 0, 3 ) . ' ' . substr( $code, 3 ), $now )['step'] );
		$this->assertNull( Totp::verify( self::SEED, '12345', $now )['step'] );
		$this->assertNull( Totp::verify( '', $code, $now )['step'] );
	}

	/**
	 * RFC 4648 test vectors, decoding with spaces and lower case, and the grouped display.
	 */
	public function test_base32(): void {
		$vectors = array(
			''       => '',
			'f'      => 'MY',
			'fo'     => 'MZXQ',
			'foo'    => 'MZXW6',
			'foob'   => 'MZXW6YQ',
			'fooba'  => 'MZXW6YTB',
			'foobar' => 'MZXW6YTBOI',
		);
		foreach ( $vectors as $plain => $encoded ) {
			$this->assertSame( $encoded, Base32::encode( $plain ) );
			$this->assertSame( $plain, Base32::decode( $encoded ) );
		}
		$key = random_bytes( Totp::KEY_BYTES );
		$enc = Base32::encode( $key );
		$this->assertSame( 32, strlen( $enc ) );
		$this->assertSame( $key, Base32::decode( strtolower( implode( ' ', Base32::groups( $enc ) ) ) ) );
		$this->assertNull( Base32::decode( 'AB1C' ) );
	}

	/**
	 * The authenticator address.
	 */
	public function test_uri(): void {
		$this->assertSame(
			'otpauth://totp/Lumen%20News:maya%40lumen.com?secret=JBSWY3DP&issuer=Lumen%20News&algorithm=SHA1&digits=6&period=30',
			Totp::uri( 'Lumen News', 'maya@lumen.com', 'JBSWY3DP' )
		);
	}

	/**
	 * Backup codes: 10 of 10 characters without look-alikes, shown with a dash; typed input is
	 * normalised.
	 *
	 * @covers TC-AUTH-018c
	 */
	public function test_backup_code_shape(): void {
		\Brain\Monkey\Functions\when( 'wp_hash_password' )->alias( static fn( string $code ): string => 'hash:' . $code );
		$codes = BackupCodes::generate();
		$this->assertCount( 10, $codes );
		$this->assertCount( 10, array_unique( $codes ) );
		foreach ( $codes as $code ) {
			$this->assertMatchesRegularExpression( '/^[2-9a-hjkmnp-z]{5}-[2-9a-hjkmnp-z]{5}$/', $code );
		}
		$this->assertSame( 'abcdefghjk', BackupCodes::normalize( ' ABCDE-fghjk ' ) );
		$this->assertTrue( BackupCodes::looks_like( 'ABCDE FGHJK' ) );
		$this->assertFalse( BackupCodes::looks_like( '123456' ) );
		$hashed = BackupCodes::hash_all( array( 'abcde-fghjk' ) );
		$this->assertSame( 'hash:abcdefghjk', $hashed[0]['hash'] );
		$this->assertNull( $hashed[0]['used_at'] );
	}
}
