<?php
/**
 * The uninstall entry point stands on its own.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Bootstrap;

use PHPUnit\Framework\TestCase;

/**
 * WordPress includes uninstall.php without the plugin's main file, which PHPUnit always loads:
 * a constant missing there is a fatal error only on real sites.
 */
final class UninstallEntryTest extends TestCase {

	public function test_uninstall_defines_every_constant_of_the_main_file(): void {
		$root = dirname( __DIR__, 4 ) . '/';
		$main = (string) file_get_contents( $root . 'editorialorbit.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		$own  = (string) file_get_contents( $root . 'uninstall.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.

		$this->assertGreaterThan( 0, preg_match_all( "/define\( '(EORB_[A-Z_]+)'/", $main, $found ) );
		foreach ( $found[1] as $constant ) {
			$this->assertStringContainsString( "define( '$constant'", $own, $constant );
		}
		$this->assertStringContainsString( 'vendor-prefixed/autoload.php', $own );
	}
}
