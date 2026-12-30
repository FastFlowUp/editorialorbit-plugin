<?php
/**
 * Answers of other servers are cleaned before they are stored (R998).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Support;

use EditorialOrbit\Support\RemoteData;
use WP_UnitTestCase;

/**
 * RemoteData.
 */
final class RemoteDataTest extends WP_UnitTestCase {

	/**
	 * Each value by its kind; keys too; nothing else passes.
	 *
	 * @covers TC-SEC-010
	 */
	public function test_values_are_cleaned_by_kind(): void {
		$clean = RemoteData::clean(
			array(
				'name'       => "News <script>alert(1)</script>\n& more",
				'url'        => 'https://blog.example/a?b=1&c="><x',
				'bad_url'    => 'javascript:alert(1)',
				'slug'       => '%e0%a6%96%e0%a6%ac%e0%a6%b0',
				'count'      => 3,
				'on'         => true,
				'nothing'    => null,
				'<b>key</b>' => array( 'deep' => '<i>x</i>' ),
				'when'       => '2026-12-30T10:00:00+00:00',
			)
		);

		$this->assertSame( 'News & more', $clean['name'] );
		$this->assertStringNotContainsString( '"', $clean['url'] );
		$this->assertStringNotContainsString( '<', $clean['url'] );
		$this->assertSame( '%e0%a6%96%e0%a6%ac%e0%a6%b0', $clean['slug'], 'A slug in another script stays.' );
		$this->assertSame( 3, $clean['count'] );
		$this->assertTrue( $clean['on'] );
		$this->assertNull( $clean['nothing'] );
		$this->assertSame( array( 'deep' => 'x' ), $clean['bkeyb'] );
		$this->assertSame( '2026-12-30T10:00:00+00:00', $clean['when'] );
		$this->assertSame( array( array( 'a' => 1 ) ), RemoteData::records( array( 'x', array( 'a' => 1 ), 5 ) ) );
	}
}
