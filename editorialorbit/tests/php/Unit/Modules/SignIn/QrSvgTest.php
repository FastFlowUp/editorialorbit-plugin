<?php
/**
 * The server-side QR code.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\SignIn;

use EditorialOrbit\Modules\SignIn\TwoStep\QrSvg;
use EditorialOrbit\Tests\Unit\TestCase;
use InvalidArgumentException;

/**
 * EO-AUTH-016 (auth.md §5.1, R500). Decoding was checked against jsQR for versions 1–20 and
 * every mask when the encoder was written; these tests keep its structure fixed.
 */
final class QrSvgTest extends TestCase {

	/**
	 * The block table matches each version's module count.
	 */
	public function test_block_table(): void {
		for ( $version = 1; $version <= 20; $version++ ) {
			$this->assertSame( QrSvg::raw_codewords( $version ), QrSvg::table_codewords( $version ), "version {$version}" );
		}
	}

	/**
	 * A typical authenticator address fits a small version, with finder patterns in the corners.
	 *
	 * @covers TC-AUTH-016c
	 */
	public function test_authenticator_address(): void {
		$qr     = new QrSvg( 'otpauth://totp/Lumen:maya%40lumen.com?secret=JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP&issuer=Lumen&algorithm=SHA1&digits=6&period=30' );
		$matrix = $qr->matrix();
		$size   = count( $matrix );

		$this->assertLessThanOrEqual( 8, $qr->version() );
		$this->assertSame( $qr->version() * 4 + 17, $size );
		foreach ( array( array( 0, 0 ), array( $size - 7, 0 ), array( 0, $size - 7 ) ) as $corner ) {
			list( $x, $y ) = $corner;
			for ( $i = 0; $i < 7; $i++ ) {
				$this->assertTrue( $matrix[ $y ][ $x + $i ] );
				$this->assertTrue( $matrix[ $y + 6 ][ $x + $i ] );
				$this->assertTrue( $matrix[ $y + $i ][ $x ] );
			}
			$this->assertTrue( $matrix[ $y + 3 ][ $x + 3 ] );
			$this->assertFalse( $matrix[ $y + 1 ][ $x + 1 ] );
		}
		$this->assertTrue( $matrix[ $size - 8 ][8], 'dark module' );
	}

	/**
	 * The SVG is self-contained, labelled and escapes the label.
	 */
	public function test_svg(): void {
		$svg = ( new QrSvg( 'HELLO' ) )->svg( 'QR "code" <x>' );
		$this->assertStringStartsWith( '<svg xmlns="http://www.w3.org/2000/svg"', $svg );
		$this->assertStringContainsString( 'role="img"', $svg );
		$this->assertStringContainsString( 'aria-label="QR &quot;code&quot; &lt;x&gt;"', $svg );
		$this->assertStringNotContainsString( 'http://', str_replace( 'http://www.w3.org/2000/svg', '', $svg ) );
	}

	/**
	 * Masks are honoured and text that's too long is refused.
	 */
	public function test_mask_and_limit(): void {
		for ( $mask = 0; $mask < 8; $mask++ ) {
			$this->assertSame( $mask, ( new QrSvg( 'HELLO', $mask ) )->mask() );
		}
		$this->expectException( InvalidArgumentException::class );
		new QrSvg( str_repeat( 'x', 700 ) );
	}
}
