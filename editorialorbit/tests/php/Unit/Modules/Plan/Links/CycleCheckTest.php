<?php
/**
 * CycleCheck: a Depends on link that closes a loop is refused.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\Plan\Links;

use EditorialOrbit\Modules\Plan\Links\CycleCheck;
use EditorialOrbit\Modules\Plan\Links\TaskLinkRepository;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * EO-PLAN-037.
 */
final class CycleCheckTest extends TestCase {

	/**
	 * A check over fixed `depends_on` edges (task => tasks it depends on).
	 *
	 * @param array<int, list<int>> $edges Edges.
	 */
	private function check( array $edges ): CycleCheck {
		$links = $this->createMock( TaskLinkRepository::class );
		$links->method( 'depends_on_of' )->willReturnCallback(
			static function ( array $ids ) use ( $edges ): array {
				$out = array();
				foreach ( $ids as $id ) {
					foreach ( $edges[ $id ] ?? array() as $to ) {
						$out[] = $to;
					}
				}
				return array_values( array_unique( $out ) );
			}
		);

		return new CycleCheck( $links );
	}

	/**
	 * 40 depends on 41: 41 depending on 40 is refused, also through a longer chain and for a
	 * task depending on itself; unrelated and diamond shapes are allowed.
	 *
	 * @covers TC-PLAN-037c
	 */
	public function test_refuses_cycles_only(): void {
		$this->assertTrue( $this->check( array( 40 => array( 41 ) ) )->creates_cycle( 41, 40 ) );
		$this->assertTrue(
			$this->check(
				array(
					40 => array( 41 ),
					41 => array( 42 ),
				)
			)->creates_cycle(
				42,
				40
			)
		);
		$this->assertTrue( $this->check( array() )->creates_cycle( 7, 7 ) );

		$this->assertFalse( $this->check( array( 40 => array( 41 ) ) )->creates_cycle( 40, 42 ) );
		$this->assertFalse(
			$this->check(
				array(
					1 => array( 2, 3 ),
					2 => array( 4 ),
					3 => array( 4 ),
				)
			)->creates_cycle(
				5,
				1
			)
		);
		$this->assertFalse(
			$this->check(
				array(
					2 => array( 3 ),
					3 => array( 2 ),
				)
			)->creates_cycle(
				1,
				2
			)
		); // Existing loop elsewhere still ends.
	}
}
