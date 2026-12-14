<?php
/**
 * The clone rule on the main site's side of every answer (M2-T34, EO-HUB-017).
 *
 * @package EditorialOrbit\ConnectorCore\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Tests\Unit;

use EditorialOrbit\ConnectorCore\Http\Reply;
use EditorialOrbit\ConnectorCore\Master\MasterClient;
use EditorialOrbit\ConnectorCore\Signing\SignatureError;

/**
 * A verified answer from another address, or with another site UUID, is the clone refusal
 * (`401 eorb_site_url_changed`); scheme, `www.` and trailing slashes don't count.
 *
 * @covers TC-HUB-017b
 */
final class MasterClientTest extends TestCase {

	/**
	 * The registered site.
	 *
	 * @return array{api: string, public_key: string, url: string, site_uuid: string}
	 */
	private static function site(): array {
		return array(
			'api'        => 'https://blog.lumen.test/wp-json/',
			'public_key' => str_repeat( 'k', 32 ),
			'url'        => 'https://blog.lumen.test',
			'site_uuid'  => '6f1c0b52-7d0e-4a8e-9b1a-0000000000aa',
		);
	}

	/**
	 * An answer with these site headers.
	 *
	 * @param string $uuid UUID.
	 * @param string $url  Address.
	 */
	private static function reply( string $uuid, string $url ): Reply {
		return new Reply(
			200,
			array(),
			'{}',
			array(
				'x-eo-site-uuid' => $uuid,
				'x-eo-site-url'  => $url,
			),
			true
		);
	}

	public function test_the_same_site_passes(): void {
		$this->assertNull( MasterClient::clone_check( self::site(), self::reply( self::site()['site_uuid'], 'http://www.blog.lumen.test/' ) ) );
		$this->assertNull( MasterClient::clone_check( self::site(), new Reply( 200, array(), '{}', array(), true ) ), 'An older site without the headers passes.' );
	}

	public function test_another_address_is_a_clone(): void {
		$error = MasterClient::clone_check( self::site(), self::reply( self::site()['site_uuid'], 'https://staging.blog.lumen.test/' ) );
		$this->assertInstanceOf( SignatureError::class, $error );
		$this->assertSame( 'eorb_site_url_changed', $error->code );
		$this->assertSame( 401, $error->status );
	}

	public function test_another_uuid_is_refused(): void {
		$this->assertInstanceOf( SignatureError::class, MasterClient::clone_check( self::site(), self::reply( '6f1c0b52-7d0e-4a8e-9b1a-0000000000bb', 'https://blog.lumen.test/' ) ) );
	}
}
