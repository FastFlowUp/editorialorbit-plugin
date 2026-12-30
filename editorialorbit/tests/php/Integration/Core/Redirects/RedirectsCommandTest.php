<?php
/**
 * `wp editorialorbit redirects list|add|import|export` (EO-CORE-022).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Redirects;

use EditorialOrbit\Core\Redirects\Cli\RedirectsCommand;
use EditorialOrbit\Core\Redirects\RedirectImporter;
use EditorialOrbit\Core\Redirects\RedirectService;
use EditorialOrbit\Plugin;
use RuntimeException;
use WP_CLI;

require_once dirname( __DIR__, 3 ) . '/Unit/Core/Cli/Fixtures/wp-cli.php';
require_once __DIR__ . '/Fixtures/format-items.php';

/**
 * The WP-CLI stand-in records the output.
 */
final class RedirectsCommandTest extends RedirectsTestCase {

	/**
	 * The command.
	 */
	private function command(): RedirectsCommand {
		return new RedirectsCommand(
			fn(): RedirectService => $this->service(),
			fn(): RedirectImporter => Plugin::instance()->container()->get( RedirectImporter::class )
		);
	}

	/**
	 * Add, list, export to a file, import it back (dry run first).
	 *
	 * @covers TC-CORE-022l
	 */
	public function test_add_list_export_import(): void {
		WP_CLI::$lines = array();
		$post          = $this->published( 'cli-post' );

		$this->command()->add( array( '/cli-old/', '/cli-new/' ), array( 'type' => '302' ) );
		$this->command()->add( array( '/cli-post-old/' ), array( 'post' => (string) $post ) );
		$this->assertStringStartsWith( 'success: Added redirect', WP_CLI::$lines[0] );

		try {
			$this->command()->add( array( '/wp-admin/', '/x/' ), array() );
			$this->fail( 'A blocked source was added.' );
		} catch ( RuntimeException $error ) {
			$this->assertStringContainsString( 'WordPress itself', $error->getMessage() );
		}

		$this->command()->list_( array(), array( 'format' => 'json' ) );
		$items = json_decode( substr( (string) end( WP_CLI::$lines ), strlen( 'items: ' ) ), true );
		$this->assertSame( array( '/cli-old/', '/cli-post-old/' ), array_column( $items, 'source' ) );
		$this->assertSame( $this->url( '/cli-post/' ), $items[1]['target'] );
		$this->assertSame( 'cli', $this->service()->match_row( '/cli-old/' )['origin'] );

		$file = get_temp_dir() . 'eorb-redirects-' . wp_rand() . '.csv';
		ob_start();
		$this->command()->export( array(), array() );
		file_put_contents( $file, (string) ob_get_clean() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- what `> file` does on the command line.
		$this->service()->delete( array_column( $this->rows(), 'id' ) );

		WP_CLI::$lines = array();
		$this->command()->import( array( $file ), array( 'dry-run' => true ) );
		$this->assertStringContainsString( 'Dry run: 2 to add', (string) end( WP_CLI::$lines ) );
		$this->assertSame( array(), $this->rows() );

		$this->command()->import( array( $file ), array() );
		$this->assertCount( 2, $this->rows() );
		$this->assertSame( array( 302, $this->url( '/cli-new/' ) ), $this->follow( '/cli-old/' ) );
		wp_delete_file( $file );
	}
}
