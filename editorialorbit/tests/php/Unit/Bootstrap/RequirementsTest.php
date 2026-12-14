<?php
/**
 * Requirements tests.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Bootstrap;

use Brain\Monkey\Functions;
use EditorialOrbit\Bootstrap\Requirements;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * The plugin refuses PHP below 8.1 and WordPress below 6.6.
 *
 * Unit-level check of the version logic behind TC-CORE-004e; the activation
 * refusal itself is covered by the integration case in the CI matrix.
 *
 * @covers TC-CORE-004e
 */
final class RequirementsTest extends TestCase {

	protected function set_up(): void {
		parent::set_up();
		Functions\when( '__' )->returnArg();
	}

	public function test_supported_versions_pass(): void {
		$this->assertTrue( Requirements::met( '8.1.0', '6.6' ) );
		$this->assertTrue( Requirements::met( '8.4.2', '6.8.1' ) );
	}

	public function test_old_php_fails_with_a_message_naming_the_minimum(): void {
		$failures = Requirements::failures( '8.0.30', '6.6' );

		$this->assertCount( 1, $failures );
		$this->assertStringContainsString( '8.1', $failures[0] );
		$this->assertStringContainsString( '8.0.30', $failures[0] );
	}

	public function test_old_wordpress_fails(): void {
		$this->assertFalse( Requirements::met( '8.1.0', '6.5.5' ) );
	}

	public function test_both_too_old_gives_two_messages(): void {
		$this->assertCount( 2, Requirements::failures( '7.4', '6.0' ) );
	}
}
