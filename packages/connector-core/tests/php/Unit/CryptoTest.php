<?php
/**
 * Base64url, key IDs and stored-secret encryption (M2-T25, M2-T26; security.md §2).
 *
 * @package EditorialOrbit\ConnectorCore\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Tests\Unit;

use EditorialOrbit\ConnectorCore\Crypto\Base64Url;
use EditorialOrbit\ConnectorCore\Crypto\KeyPair;
use EditorialOrbit\ConnectorCore\Crypto\SecretBox;
use EditorialOrbit\ConnectorCore\Http\Endpoint;
use EditorialOrbit\ConnectorCore\Http\UrlGuard;

/**
 * Strict base64url, `key_id`, SecretBox round trip and refusal with another key, REST URLs for
 * pretty and plain permalinks, and the private-address check behind TC-HUB-002i.
 *
 * @covers TC-HUB-002i
 */
final class CryptoTest extends TestCase {

	public function test_base64url_is_strict(): void {
		$this->assertSame( 'AP8', Base64Url::encode( "\x00\xff" ) );
		$this->assertSame( "\x00\xff", Base64Url::decode( 'AP8' ) );
		$this->assertNull( Base64Url::decode( 'AP8=' ) );
		$this->assertNull( Base64Url::decode( 'A+8' ) );
		$this->assertNull( Base64Url::decode( 'A' ) );
		$this->assertNull( Base64Url::decode( 'AP9' ), 'Non-canonical trailing bits are refused.' );
	}

	public function test_key_id_is_sixteen_hex_of_sha256(): void {
		$pair = KeyPair::from_seed( str_repeat( "\x01", 32 ) );
		$this->assertSame( substr( hash( 'sha256', $pair->public_key ), 0, 16 ), $pair->id() );
		$this->assertSame( $pair->public_key, KeyPair::from_secret_key( $pair->secret_key )->public_key );
	}

	public function test_secret_box_round_trip_and_wrong_key(): void {
		$box    = new SecretBox( str_repeat( 'k', 32 ) );
		$stored = $box->encrypt( 'secret-key-bytes' );

		$this->assertStringStartsWith( 'eo1:' . $box->kid() . ':', $stored );
		$this->assertSame( 'secret-key-bytes', $box->decrypt( $stored ) );
		$this->assertNull( ( new SecretBox( str_repeat( 'x', 32 ) ) )->decrypt( $stored ) );
		$this->assertNull( $box->decrypt( substr( $stored, 0, -4 ) . 'AAAA' ) );
	}

	public function test_endpoint_urls_for_pretty_and_plain_permalinks(): void {
		$this->assertSame( 'https://lumen.test/wp-json/editorialorbit/v1/connector/v1/webhooks', Endpoint::url( 'https://lumen.test/wp-json/', Endpoint::MASTER_WEBHOOKS ) );
		$this->assertSame(
			'https://lumen.test/?rest_route=%2Feditorialorbit%2Fv1%2Fconnector%2Fevents&since_event_id=abc',
			Endpoint::url( 'https://lumen.test/?rest_route=/', '/editorialorbit/v1/connector/events', array( 'since_event_id' => 'abc' ) )
		);
	}

	public function test_private_and_metadata_addresses_are_not_public(): void {
		foreach ( array( '127.0.0.1', '10.0.0.5', '172.16.3.4', '192.168.1.1', '169.254.169.254', '100.64.0.1', '0.0.0.0', '::1', 'fd00::1', 'fe80::1', '::ffff:127.0.0.1', '64:ff9b::a9fe:a9fe', '64:ff9b:1::1' ) as $ip ) {
			$this->assertFalse( UrlGuard::is_public( $ip ), $ip );
		}
		foreach ( array( '93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946' ) as $ip ) {
			$this->assertTrue( UrlGuard::is_public( $ip ), $ip );
		}
	}
}
