<?php
/**
 * CSV cells are safe to open in a spreadsheet (M1-T46).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Exports;

use EditorialOrbit\Core\Exports\ExportService;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * Text that a spreadsheet would run as a formula gets a leading apostrophe; numbers stay numbers.
 *
 * @covers TC-WF-017c
 */
final class ExportServiceTest extends TestCase {

	/**
	 * Formula-leading text.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function formulas(): array {
		return array(
			'equals'          => array( '=1+2', "'=1+2" ),
			'plus'            => array( '+1', "'+1" ),
			'minus'           => array( '-1', "'-1" ),
			'at'              => array( '@SUM(A1)', "'@SUM(A1)" ),
			'tab'             => array( "\t=1", "'\t=1" ),
			'carriage return' => array( "\r=1", "'\r=1" ),
		);
	}

	/**
	 * Each formula-leading text is escaped.
	 *
	 * @dataProvider formulas
	 *
	 * @param string $value    Cell.
	 * @param string $expected Escaped cell.
	 */
	public function test_formula_leading_text_is_escaped( string $value, string $expected ): void {
		$this->assertSame( $expected, ExportService::cell( $value ) );
	}

	public function test_plain_text_numbers_and_empty_cells_are_left_alone(): void {
		$this->assertSame( 'Launch FAQ', ExportService::cell( 'Launch FAQ' ) );
		$this->assertSame( 'a=b', ExportService::cell( 'a=b' ) );
		$this->assertSame( '-5', ExportService::cell( -5 ) );
		$this->assertSame( '1.5', ExportService::cell( 1.5 ) );
		$this->assertSame( '', ExportService::cell( null ) );
		$this->assertSame( '', ExportService::cell( '' ) );
		$this->assertSame( '1', ExportService::cell( true ) );
		$this->assertSame( array( "'=x", 'y', '3' ), ExportService::safe_row( array( '=x', 'y', 3 ) ) );
	}
}
