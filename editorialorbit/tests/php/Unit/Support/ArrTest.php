<?php
/**
 * Arr tests.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Support;

use EditorialOrbit\Support\Arr;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * Dot-path reads and defaults merging.
 */
final class ArrTest extends TestCase {

	public function test_get_reads_dot_paths(): void {
		$data = array( 'a' => array( 'b' => array( 'c' => 3 ) ) );

		$this->assertSame( 3, Arr::get( $data, 'a.b.c' ) );
		$this->assertSame( 'x', Arr::get( $data, 'a.z', 'x' ) );
		$this->assertSame( $data, Arr::get( $data, '' ) );
	}

	public function test_only(): void {
		$this->assertSame(
			array( 'a' => 1 ),
			Arr::only(
				array(
					'a' => 1,
					'b' => 2,
				),
				array( 'a' )
			)
		);
	}

	public function test_with_defaults_merges_nested_maps_but_not_lists(): void {
		$merged = Arr::with_defaults(
			array(
				'n'    => array( 'email' => false ),
				'list' => array( 'x' ),
			),
			array(
				'n'    => array(
					'email' => true,
					'bell'  => true,
				),
				'list' => array( 'a', 'b' ),
				'new'  => 1,
			)
		);

		$this->assertSame(
			array(
				'n'    => array(
					'email' => false,
					'bell'  => true,
				),
				'list' => array( 'x' ),
				'new'  => 1,
			),
			$merged
		);
	}
}
