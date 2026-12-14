<?php
/**
 * Migrator tests with an in-memory options table and a fake schema repository.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Database;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use EditorialOrbit\Core\Database\Migration;
use EditorialOrbit\Core\Database\MigrationResult;
use EditorialOrbit\Core\Database\Migrator;
use EditorialOrbit\Core\Database\SchemaRepository;
use EditorialOrbit\Tests\Unit\TestCase;
use RuntimeException;

/**
 * Lock, ordered steps, version per step, failure handling.
 *
 * Unit-level checks behind TC-CORE-004b and TC-CORE-004f.
 *
 * @covers TC-CORE-004b
 * @covers TC-CORE-004f
 */
final class MigratorTest extends TestCase {

	/**
	 * Fake options table.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = array();

	protected function set_up(): void {
		parent::set_up();

		$this->options = array();

		Functions\when( 'get_option' )->alias( fn( $name, $fallback = false ) => $this->options[ $name ] ?? $fallback );
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'add_option' )->alias(
			function ( $name, $value ) {
				if ( array_key_exists( $name, $this->options ) ) {
					return false;
				}
				$this->options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( $name ) {
				unset( $this->options[ $name ] );
				return true;
			}
		);
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\when( 'esc_html' )->returnArg();
	}

	public function test_current_version_does_nothing(): void {
		$this->options['eorb_db_version'] = 1;
		$schema                           = new FakeSchemaRepository();

		$result = ( new Migrator( $schema, array(), 1 ) )->maybe_run();

		$this->assertSame( MigrationResult::CURRENT, $result->status );
		$this->assertSame( 0, $schema->installs );
	}

	public function test_fresh_site_installs_and_records_the_version(): void {
		$schema = new FakeSchemaRepository();
		Actions\expectDone( 'eorb_db_migrated' )->once()->with( 0, 1 );

		$result = ( new Migrator( $schema, array(), 1 ) )->maybe_run();

		$this->assertSame( MigrationResult::MIGRATED, $result->status );
		$this->assertSame( 1, $this->options['eorb_db_version'] );
		$this->assertSame( 1, $schema->installs );
		$this->assertSame( array( array( 0, 1, 'ui' ) ), $schema->logged );
		$this->assertArrayNotHasKey( 'eorb_db_migration_lock', $this->options );
	}

	public function test_steps_run_once_in_order_with_one_hook_per_step(): void {
		$this->options['eorb_db_version'] = 1;
		$schema                           = new FakeSchemaRepository();
		$calls                            = array();
		$migrations                       = array(
			new FakeMigration( 3, $calls ),
			new FakeMigration( 2, $calls ),
		);
		$migrator                         = new Migrator( $schema, $migrations, 3 );

		Actions\expectDone( 'eorb_db_migrated' )->twice();

		$first  = $migrator->maybe_run();
		$second = $migrator->maybe_run();

		$this->assertSame( array( 2, 3 ), $calls );
		$this->assertSame( MigrationResult::MIGRATED, $first->status );
		$this->assertSame( MigrationResult::CURRENT, $second->status );
		$this->assertSame( 3, $this->options['eorb_db_version'] );
		$this->assertSame( array( array( 1, 2, 'ui' ), array( 2, 3, 'ui' ) ), $schema->logged );
	}

	public function test_failure_keeps_the_last_good_version_and_retries_next_time(): void {
		$this->options['eorb_db_version'] = 1;
		$schema                           = new FakeSchemaRepository();
		$calls                            = array();
		$failing                          = new FakeMigration( 3, $calls, true );
		$migrator                         = new Migrator( $schema, array( new FakeMigration( 2, $calls ), $failing ), 3 );
		$log                              = (string) tempnam( sys_get_temp_dir(), 'eorb' );
		$previous                         = (string) ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- capture the failure log line.

		$result = $migrator->maybe_run();

		$this->assertSame( MigrationResult::FAILED, $result->status );
		$this->assertSame( 2, $result->to );
		$this->assertSame( 2, $this->options['eorb_db_version'] );
		$this->assertArrayNotHasKey( 'eorb_db_migration_lock', $this->options );

		$retry = $migrator->maybe_run();
		ini_set( 'error_log', $previous ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restore.

		$this->assertSame( MigrationResult::FAILED, $retry->status );
		$this->assertSame( array( 2, 3, 3 ), $calls );
		$this->assertSame( 2, substr_count( (string) file_get_contents( $log ), 'database migration stopped at version 2: Injected failure.' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local temp file.
		unlink( $log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- local temp file.
	}

	public function test_fresh_lock_blocks_a_second_run(): void {
		$this->options['eorb_db_migration_lock'] = time() - 60;
		$schema                                  = new FakeSchemaRepository();

		$result = ( new Migrator( $schema, array(), 1 ) )->maybe_run();

		$this->assertSame( MigrationResult::LOCKED, $result->status );
		$this->assertSame( 0, $schema->installs );
	}

	public function test_lock_older_than_ten_minutes_is_taken_over(): void {
		$this->options['eorb_db_migration_lock'] = time() - 601;
		$schema                                  = new FakeSchemaRepository();

		$result = ( new Migrator( $schema, array(), 1 ) )->maybe_run();

		$this->assertSame( MigrationResult::MIGRATED, $result->status );
		$this->assertArrayNotHasKey( 'eorb_db_migration_lock', $this->options );
	}

	public function test_newer_stored_version_is_left_alone(): void {
		$this->options['eorb_db_version'] = 5;
		$schema                           = new FakeSchemaRepository();

		$result = ( new Migrator( $schema, array(), 1 ) )->maybe_run();

		$this->assertSame( MigrationResult::NEWER, $result->status );
		$this->assertTrue( $result->is_up_to_date() );
		$this->assertSame( 5, $this->options['eorb_db_version'] );
	}
}

/**
 * Schema repository that touches no database.
 */
final class FakeSchemaRepository extends SchemaRepository {

	/**
	 * Calls to install().
	 *
	 * @var int
	 */
	public int $installs = 0;

	/**
	 * Logged steps: [from, to, source].
	 *
	 * @var array<int, array{0: int, 1: int, 2: string}>
	 */
	public array $logged = array();

	public function __construct() {
		// No database.
	}

	public function install(): void {
		++$this->installs;
	}

	public function log_migrated( int $from, int $to, string $source ): void {
		$this->logged[] = array( $from, $to, $source );
	}
}

/**
 * Migration that records its runs and can fail.
 */
final class FakeMigration implements Migration {

	/**
	 * Version.
	 *
	 * @var int
	 */
	private int $version;

	/**
	 * Shared run log.
	 *
	 * @var array<int, int>
	 */
	private array $calls;

	/**
	 * Whether up() throws.
	 *
	 * @var bool
	 */
	private bool $fails;

	/**
	 * Build it.
	 *
	 * @param int             $version Version.
	 * @param array<int, int> $calls   Shared run log.
	 * @param bool            $fails   Whether up() throws.
	 */
	public function __construct( int $version, array &$calls, bool $fails = false ) {
		$this->version = $version;
		$this->calls   = &$calls;
		$this->fails   = $fails;
	}

	public function version(): int {
		return $this->version;
	}

	public function up(): void {
		$this->calls[] = $this->version;

		if ( $this->fails ) {
			throw new RuntimeException( 'Injected failure.' );
		}
	}
}
