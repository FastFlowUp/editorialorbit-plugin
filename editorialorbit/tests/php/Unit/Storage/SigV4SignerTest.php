<?php
/**
 * SigV4 against the AWS S3 signing examples (providers.md §2.3).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Storage;

use Brain\Monkey\Functions;
use EditorialOrbit\Modules\Storage\S3\SigV4Signer;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * EO-STO-004.
 */
final class SigV4SignerTest extends TestCase {

	private const KEY    = 'AKIAIOSFODNN7EXAMPLE';
	private const SECRET = 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY';

	protected function set_up(): void {
		parent::set_up();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
	}

	/**
	 * 24 May 2013, the date of the AWS examples.
	 */
	private static function time(): int {
		return (int) gmmktime( 0, 0, 0, 5, 24, 2013 );
	}

	/**
	 * The signature part of an Authorization header.
	 *
	 * @param array<string, string> $headers Signed headers.
	 */
	private static function signature( array $headers ): string {
		return (string) preg_replace( '/^.*Signature=/', '', $headers['authorization'] );
	}

	/**
	 * GET Object with a Range header.
	 *
	 * @covers TC-STO-004f
	 */
	public function test_get_object_vector(): void {
		$signer  = new SigV4Signer( self::KEY, self::SECRET, 'us-east-1' );
		$headers = $signer->sign( 'GET', 'https://examplebucket.s3.amazonaws.com/test.txt', array( 'range' => 'bytes=0-9' ), SigV4Signer::EMPTY_SHA256, self::time() );

		$this->assertSame( 'f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41', self::signature( $headers ) );
		$this->assertStringContainsString( 'SignedHeaders=host;range;x-amz-content-sha256;x-amz-date', $headers['authorization'] );
		$this->assertSame( '20130524T000000Z', $headers['x-amz-date'] );
	}

	/**
	 * GET Bucket lifecycle (a query key without a value).
	 *
	 * @covers TC-STO-004f
	 */
	public function test_get_bucket_lifecycle_vector(): void {
		$signer  = new SigV4Signer( self::KEY, self::SECRET, 'us-east-1' );
		$headers = $signer->sign( 'GET', 'https://examplebucket.s3.amazonaws.com/?lifecycle', array(), SigV4Signer::EMPTY_SHA256, self::time() );

		$this->assertSame( 'fea454ca298b7da1c68078a5d1bdbfbbe0d65c699e0f91ac7a200a0136783543', self::signature( $headers ) );
	}

	/**
	 * GET Bucket (list objects) with sorted query parameters.
	 *
	 * @covers TC-STO-004f
	 */
	public function test_list_objects_vector(): void {
		$signer  = new SigV4Signer( self::KEY, self::SECRET, 'us-east-1' );
		$headers = $signer->sign( 'GET', 'https://examplebucket.s3.amazonaws.com/?max-keys=2&prefix=J', array(), SigV4Signer::EMPTY_SHA256, self::time() );

		$this->assertSame( '34b48302e7b5fa45bde8084f4b7868a86f0a534bc59db6670ed5711ef69dc6f7', self::signature( $headers ) );
	}

	/**
	 * Presigned GET, 24 hours.
	 *
	 * @covers TC-STO-004f
	 */
	public function test_presigned_url_vector(): void {
		$signer = new SigV4Signer( self::KEY, self::SECRET, 'us-east-1' );
		$url    = $signer->presign( 'GET', 'https://examplebucket.s3.amazonaws.com/test.txt', 86400, self::time() );

		$this->assertStringEndsWith( 'X-Amz-Signature=aeeed9bbccd4d02ee5c0109b86d86835f995330da4c265957d157751f604d404', $url );
		$this->assertStringContainsString( 'X-Amz-Credential=AKIAIOSFODNN7EXAMPLE%2F20130524%2Fus-east-1%2Fs3%2Faws4_request', $url );
	}

	/**
	 * Keys are encoded once per segment.
	 */
	public function test_key_encoding(): void {
		$this->assertSame( 'wp-content/uploads/2026/12/Hero%20image%20%281%29.png', SigV4Signer::encode_key( 'wp-content/uploads/2026/12/Hero image (1).png' ) );
	}
}
