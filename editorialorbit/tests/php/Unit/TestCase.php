<?php
/**
 * Base class for unit tests: sets Brain Monkey up and tears it down.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit;

use Brain\Monkey;
use Yoast\PHPUnitPolyfills\TestCases\TestCase as PolyfillTestCase;

/**
 * Every unit test extends this, so WordPress functions are faked the same way everywhere.
 */
abstract class TestCase extends PolyfillTestCase {

	/**
	 * Start Brain Monkey before each test.
	 */
	protected function set_up(): void {
		parent::set_up();
		Monkey\setUp();
	}

	/**
	 * Undo every fake after each test, so tests never leak into one another.
	 */
	protected function tear_down(): void {
		Monkey\tearDown();
		parent::tear_down();
	}
}
