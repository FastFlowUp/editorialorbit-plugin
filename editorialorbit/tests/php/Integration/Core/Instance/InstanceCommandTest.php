<?php
/**
 * `wp editorialorbit instance …` (EO-CORE-019, M2-T52).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Instance;

use EditorialOrbit\Core\Instance\InstanceCommand;
use EditorialOrbit\Core\Instance\PausedWork;
use EditorialOrbit\Plugin;
use RuntimeException;
use WP_CLI;

require_once dirname( __DIR__, 3 ) . '/Unit/Core/Cli/Fixtures/wp-cli.php';

/**
 * The same rules as the REST routes, from a script; the WP-CLI stand-in records the output.
 */
final class InstanceCommandTest extends InstanceTestCase {

	public function set_up(): void {
		parent::set_up();
		WP_CLI::$lines = array();
	}

	/**
	 * The command from the container.
	 */
	private function command(): InstanceCommand {
		return Plugin::instance()->container()->get( InstanceCommand::class );
	}

	/**
	 * Status matches `GET /instance`; mark-copy and mark-moved apply the REST rules and log
	 * with source CLI; mark-moved needs `--yes`; check runs CloneGuard at once.
	 *
	 * @covers TC-CORE-019l
	 */
	public function test_status_mark_copy_mark_moved_and_check(): void {
		$this->move_to( 'https://staging.lumen.com' );
		$this->environment = 'staging';

		$this->command()->check( array(), array() );
		$this->assertStringStartsWith( 'warning:', (string) end( WP_CLI::$lines ) );
		$this->assertTrue( $this->service()->in_safe_mode() );

		$this->command()->status( array(), array( 'format' => 'json' ) );
		$status = json_decode( substr( (string) end( WP_CLI::$lines ), strlen( 'line: ' ) ), true );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( $this->call( 'GET', '/instance' )->get_data(), $status );
		wp_set_current_user( 0 );

		$this->command()->mark_copy( array(), array( 'staging' => true ) );
		$this->assertSame( 'success: Marked as a staging copy.', end( WP_CLI::$lines ) );
		$stored = $this->stored();
		$this->assertSame( 'copy', $stored['role'] );
		$this->assertSame( 'staging', $stored['environment'] );
		$logged = array_values( array_filter( $this->activity(), static fn( array $row ): bool => 'instance.marked_copy' === $row['action'] ) );
		$this->assertSame( 'cli', $logged[0]['source'] );

		// Another copy: mark-moved refuses without --yes and changes nothing.
		$this->move_to( 'https://lumenhq.com' );
		$this->environment = 'production';
		$this->command()->check( array(), array() );
		$before = $this->stored();
		try {
			$this->command()->mark_moved( array(), array() );
			$this->fail( 'mark-moved ran without --yes' );
		} catch ( RuntimeException $error ) {
			$this->assertStringContainsString( '--yes', $error->getMessage() );
		}
		$this->assertSame( $before, $this->stored() );

		$this->command()->mark_moved( array(), array( 'yes' => true ) );
		$this->assertStringStartsWith( 'success: This is the new home.', (string) end( WP_CLI::$lines ) );
		$this->assertSame( 'https://lumenhq.com', $this->stored()['url'] );
		$moved = array_values( array_filter( $this->activity(), static fn( array $row ): bool => 'instance.moved' === $row['action'] ) );
		$this->assertSame( 'cli', $moved[0]['source'] );

		$this->command()->check( array(), array() );
		$this->assertSame( 'success: This site is where EditorialOrbit expects it.', end( WP_CLI::$lines ) );
		$this->assertInstanceOf( PausedWork::class, Plugin::instance()->container()->get( PausedWork::class ) );
	}
}
