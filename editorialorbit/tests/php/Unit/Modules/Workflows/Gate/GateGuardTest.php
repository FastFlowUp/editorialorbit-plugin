<?php
/**
 * GateGuard passes (M1-T33).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\Workflows\Gate;

use EditorialOrbit\Modules\Workflows\Gate\GateGuard;
use EditorialOrbit\Tests\Unit\TestCase;
use RuntimeException;

/**
 * The pass token of hooks.md §3.1.
 */
final class GateGuardTest extends TestCase {

	protected function tear_down(): void {
		GateGuard::reset();
		parent::tear_down();
	}

	/**
	 * The pass covers one post, only while the callback runs, even when it throws.
	 *
	 * @covers TC-WF-004p
	 */
	public function test_pass_is_for_one_post_inside_the_callback(): void {
		$seen = GateGuard::allow(
			5,
			static fn(): array => array( GateGuard::is_allowed( 5 ), GateGuard::is_allowed( 6 ) )
		);

		$this->assertSame( array( true, false ), $seen );
		$this->assertFalse( GateGuard::is_allowed( 5 ) );
		$this->assertFalse( GateGuard::is_allowed( 6 ) );

		GateGuard::allow(
			5,
			function (): void {
				GateGuard::allow( 5, static fn() => null );
				$this->assertTrue( GateGuard::is_allowed( 5 ), 'A nested pass keeps the outer one.' );
			}
		);

		try {
			GateGuard::allow(
				5,
				static function (): void {
					throw new RuntimeException( 'boom' );
				}
			);
		} catch ( RuntimeException $error ) {
			$this->assertSame( 'boom', $error->getMessage() );
		}
		$this->assertFalse( GateGuard::is_allowed( 5 ) );
	}
}
