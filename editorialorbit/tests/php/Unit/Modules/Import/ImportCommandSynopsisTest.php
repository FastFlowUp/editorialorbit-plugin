<?php
/**
 * `wp editorialorbit import` declares no argument named like a WP-CLI global (compatibility QA).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\Import;

use EditorialOrbit\Modules\Import\Cli\ImportCommand;
use EditorialOrbit\Tests\Unit\TestCase;
use ReflectionMethod;

/**
 * WP-CLI warns "is registering an argument '--user' that conflicts with a global argument" on
 * every command when a synopsis declares one; the owner comes from the global `--user`.
 */
final class ImportCommandSynopsisTest extends TestCase {

	/**
	 * WP-CLI's global arguments (`wp help`, GLOBAL PARAMETERS).
	 */
	private const GLOBALS = array( 'path', 'url', 'ssh', 'http', 'user', 'skip-plugins', 'skip-themes', 'skip-packages', 'require', 'exec', 'context', 'color', 'no-color', 'debug', 'prompt', 'quiet' );

	/**
	 * Every `[--name]` in the synopsis is the command's own.
	 *
	 * @covers TC-IMP-004b
	 */
	public function test_synopsis_declares_no_global_argument(): void {
		$doc = (string) ( new ReflectionMethod( ImportCommand::class, '__invoke' ) )->getDocComment();
		$this->assertStringContainsString( '## OPTIONS', $doc );

		preg_match_all( '/^\s*\*\s*\[--([a-z-]+)[=\]]/m', $doc, $matches );
		$this->assertNotEmpty( $matches[1] );
		$this->assertSame( array(), array_values( array_intersect( $matches[1], self::GLOBALS ) ) );
	}
}
