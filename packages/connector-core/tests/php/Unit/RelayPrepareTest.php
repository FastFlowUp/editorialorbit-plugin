<?php
/**
 * The publishing relay's half of connector-core (R431, R612).
 *
 * @package EditorialOrbit\ConnectorCore\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Tests\Unit;

use Brain\Monkey\Functions;
use EditorialOrbit\ConnectorCore\Crypto\Base64Url;
use EditorialOrbit\ConnectorCore\Crypto\KeyPair;
use EditorialOrbit\ConnectorCore\Master\MasterClient;
use EditorialOrbit\ConnectorCore\Signing\NonceStore;
use EditorialOrbit\ConnectorCore\Signing\RelayCountersignature;
use EditorialOrbit\ConnectorCore\Signing\SignatureError;
use EditorialOrbit\ConnectorCore\Signing\Verifier;

/**
 * A main site prepares the signed request without sending it; the relay forwards it unchanged
 * with its countersignature hours later, and the connected site accepts it once.
 *
 * @covers TC-CLD-010
 * @covers TC-HUB-SIG-04
 */
final class RelayPrepareTest extends TestCase {

	public function test_a_prepared_request_verifies_when_relayed_later(): void {
		Functions\when( 'wp_json_encode' )->alias( static fn( $v, $f = 0 ) => json_encode( $v, $f ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- the stub of wp_json_encode.
		$master = KeyPair::from_seed( str_repeat( "\1", 32 ) );
		$cloud  = KeyPair::from_seed( str_repeat( "\2", 32 ) );
		$at     = 1780000000;
		$client = new MasterClient( $master, '1.1.0', static fn(): int => $at );
		$site   = array(
			'api'        => 'https://blog.lumen.test/wp-json/',
			'public_key' => str_repeat( 'k', 32 ),
			'url'        => 'https://blog.lumen.test',
			'site_uuid'  => '6f1c0b52-7d0e-4a8e-9b1a-0000000000aa',
		);
		$route  = MasterClient::PUBLICATIONS . 'pt_7';
		$req    = $client->prepare( 'PUT', $site, $route, array( 'title' => 'Q4 pricing' ) );

		$this->assertSame( 'PUT', $req['method'] );
		$this->assertSame( $route, $req['path'] );
		$this->assertSame( '{"title":"Q4 pricing"}', $req['body'] );
		$this->assertSame( '1.1.0', $req['headers']['X-EO-Min-Connector-Core'] );
		foreach ( array_keys( $req['headers'] ) as $name ) {
			$this->assertMatchesRegularExpression( '/^X-EO-/', $name, 'Only X-EO-* headers go to the relay.' );
		}

		$later   = $at + 5 * 3600;
		$relayed = $req['headers'] + RelayCountersignature::sign( $cloud->secret_key, '3f6c2b1e-8a4d-4c5e-9f70-1b2c3d4e5f60', 'PUT', $route, $req['headers'], $later, 'cmVsYXktbm9uY2UtMDAwMDk5' );
		$nonces  = NonceStore::memory();
		$keys    = static fn( string $id ): ?string => $id === $master->id() ? $master->public_key : null;
		$check   = static fn( ?string $relay_key ) => ( new Verifier( $keys, $nonces, static fn(): int => $later, static fn(): ?string => $relay_key ) )->verify_request( 'PUT', $route, array(), $req['body'], $relayed );

		$this->assertInstanceOf( SignatureError::class, $check( null ), 'Not connected to the cloud: stale.' );
		$this->assertNotInstanceOf( SignatureError::class, $check( $cloud->public_key ) );
		$again = $check( $cloud->public_key );
		$this->assertInstanceOf( SignatureError::class, $again );
		$this->assertSame( 'eorb_connector_replay', $again->code );
		$this->assertSame( 43, strlen( Base64Url::encode( $cloud->public_key ) ) );
	}
}
