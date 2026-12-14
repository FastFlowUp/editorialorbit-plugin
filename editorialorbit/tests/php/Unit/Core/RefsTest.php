<?php
/**
 * Reference formatting and parsing.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core;

use EditorialOrbit\Core\Refs;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * EO-PLAN-032.
 */
final class RefsTest extends TestCase {

	/**
	 * `TSK-{id}` and `CPN-{id}`, parsed back case-insensitively; anything else is null.
	 *
	 * @covers TC-PLAN-032
	 */
	public function test_format_and_parse(): void {
		$this->assertSame( 'TSK-42', Refs::task( 42 ) );
		$this->assertSame( 'CPN-3', Refs::campaign( 3 ) );

		$this->assertSame(
			array(
				'type' => 'task',
				'id'   => 42,
			),
			Refs::parse( ' tsk-42 ' )
		);
		$this->assertSame(
			array(
				'type' => 'campaign',
				'id'   => 3,
			),
			Refs::parse( 'CPN-3' )
		);

		$this->assertNull( Refs::parse( 'TSK-0' ) );
		$this->assertNull( Refs::parse( 'TSK-' ) );
		$this->assertNull( Refs::parse( 'ABC-12' ) );
		$this->assertNull( Refs::parse( 'TSK-12x' ) );
	}
}
