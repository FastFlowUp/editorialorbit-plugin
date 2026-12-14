<?php
/**
 * GatedPostTasks::origin_of(): where an automatically created task came from.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\Plan\Tasks;

use EditorialOrbit\Modules\Plan\Tasks\GatedPostTasks;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * EO-WF-018, data-model §3.1 `origin`.
 */
final class GatedPostTasksOriginTest extends TestCase {

	/**
	 * Imports win; posts other apps send are `rest`; everything else is `editor`.
	 *
	 * @covers TC-WF-018
	 */
	public function test_origin_of(): void {
		$this->assertSame( 'import', GatedPostTasks::origin_of( true, true ) );
		$this->assertSame( 'import', GatedPostTasks::origin_of( true, false ) );
		$this->assertSame( 'rest', GatedPostTasks::origin_of( false, true ) );
		$this->assertSame( 'editor', GatedPostTasks::origin_of( false, false ) );
	}
}
