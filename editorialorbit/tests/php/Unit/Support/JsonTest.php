<?php
/**
 * Json tests.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Support;

use EditorialOrbit\Support\Json;
use EditorialOrbit\Tests\Unit\TestCase;
use JsonException;

/**
 * JSON round-trips and fails loudly.
 */
final class JsonTest extends TestCase {

	public function test_round_trip_keeps_unicode_and_slashes(): void {
		$json = Json::encode(
			array(
				'url'  => 'https://a.b/c',
				'name' => 'Café',
			)
		);

		$this->assertSame( '{"url":"https://a.b/c","name":"Café"}', $json );
		$this->assertSame(
			array(
				'url'  => 'https://a.b/c',
				'name' => 'Café',
			),
			Json::decode( $json )
		);
	}

	public function test_decode_throws_on_bad_json(): void {
		$this->expectException( JsonException::class );
		Json::decode( '{nope' );
	}

	public function test_decode_or_falls_back(): void {
		$this->assertSame( array(), Json::decode_or( null, array() ) );
		$this->assertSame( array(), Json::decode_or( '{nope', array() ) );
	}
}
