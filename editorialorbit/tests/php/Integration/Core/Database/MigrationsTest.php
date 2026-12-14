<?php
/**
 * Install and upgrade of the custom tables against a real database (EO-CORE-004).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Database;

use EditorialOrbit\Core\Activity\ActivityServiceProvider;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Jobs\JobsServiceProvider;
use EditorialOrbit\Core\Database\DatabaseServiceProvider;
use EditorialOrbit\Core\Database\Migration;
use EditorialOrbit\Core\Database\Migrator;
use EditorialOrbit\Core\Database\Schema;
use EditorialOrbit\Core\Database\SchemaRepository;
use RuntimeException;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Activation, admin-request upgrades, no front-end/REST migrations, failure recovery.
 */
final class MigrationsTest extends WP_UnitTestCase {

	use RealTables;

	/**
	 * Versions run by fixture migrations, in order.
	 *
	 * @var array<int, int>
	 */
	private array $ran = array();

	public function set_up(): void {
		parent::set_up();
		$this->use_real_tables();
		$this->reset_schema();
		$this->ran = array();
	}

	public function tear_down(): void {
		$this->restore_schema();
		parent::tear_down();
	}

	/**
	 * Activation creates all 46 tables with their columns and keys, and records the version.
	 *
	 * @covers TC-CORE-004
	 */
	public function test_activation_creates_every_table_with_its_columns_and_keys(): void {
		$this->provider()->activate();

		$expected = Schema::table_names();
		sort( $expected );
		$this->assertSame( $expected, $this->real_tables() );
		$this->assertCount( 46, $this->real_tables() );
		$this->assertSame( Schema::VERSION, (int) get_option( Migrator::VERSION_OPTION ) );

		global $wpdb;

		foreach ( Schema::tables() as $name => $sql ) {
			[ $columns, $keys ] = $this->parse( $sql );
			$table              = $wpdb->prefix . $name;

			$actual_columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$this->assertSame( $columns, $actual_columns, "$name columns" );

			$actual_keys = array();
			foreach ( (array) $wpdb->get_results( "SHOW INDEX FROM {$table}", ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$actual_keys[ (string) $row['Key_name'] ][ (int) $row['Seq_in_index'] - 1 ] = (string) $row['Column_name'];
			}
			ksort( $actual_keys );
			ksort( $keys );
			$this->assertSame( $keys, $actual_keys, "$name keys" );
		}
	}

	/**
	 * Locale columns of R54d, nullable, and a second dbDelta run changes nothing.
	 *
	 * @covers TC-CORE-015
	 */
	public function test_locale_columns_exist_and_dbdelta_rerun_makes_no_change(): void {
		global $wpdb;

		$this->provider()->activate();

		foreach ( array( 'eorb_tasks', 'eorb_contents' ) as $name ) {
			$columns = array();
			foreach ( (array) $wpdb->get_results( "SHOW COLUMNS FROM {$wpdb->prefix}{$name}", ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$columns[ (string) $row['Field'] ] = $row;
			}
			$this->assertSame( 'varchar(20)', $columns['locale']['Type'] );
			$this->assertSame( 'YES', $columns['locale']['Null'] );
			$this->assertSame( 'bigint(20) unsigned', $columns['translation_group']['Type'] );
			$this->assertSame( 'YES', $columns['translation_group']['Null'] );
		}

		$keys = array_column( (array) $wpdb->get_results( "SHOW INDEX FROM {$wpdb->prefix}eorb_tasks", ARRAY_A ), 'Column_name', 'Key_name' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertSame( 'translation_group', $keys['translation_group'] ?? null );

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$this->assertSame( array(), dbDelta( array_values( Schema::tables() ) ) );
	}

	/**
	 * Stored version = code version − 2, fixture migrations M(n−1) and M(n).
	 *
	 * @covers TC-CORE-004b
	 */
	public function test_admin_requests_run_pending_migrations_once_in_order(): void {
		global $wpdb;

		$target   = Schema::VERSION + 2;
		$provider = $this->provider( new Migrator( new SchemaRepository(), array( $this->fixture( $target ), $this->fixture( $target - 1 ) ), $target ) );
		( new SchemaRepository() )->install();
		update_option( Migrator::VERSION_OPTION, $target - 2 );

		$steps = array();
		add_action(
			'eorb_db_migrated',
			static function ( $from, $to ) use ( &$steps ): void {
				$steps[] = array( $from, $to );
			},
			10,
			2
		);

		$this->assertNotFalse( has_action( 'admin_init', array( $provider, 'on_admin_init' ) ) );
		$provider->on_admin_init();
		$provider->on_admin_init();

		$this->assertSame( array( $target - 1, $target ), $this->ran );
		$this->assertSame( array( array( $target - 2, $target - 1 ), array( $target - 1, $target ) ), $steps );
		$this->assertSame( $target, (int) get_option( Migrator::VERSION_OPTION ) );
		$this->assertFalse( get_option( Migrator::LOCK_OPTION ) );

		$logged = $wpdb->get_results( "SELECT before_value, after_value, source FROM {$wpdb->prefix}eorb_activity WHERE action = 'db.migrated' ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertCount( 2, (array) $logged );
		$this->assertSame( '{"version":' . $target . '}', $logged[1]['after_value'] );
	}

	/**
	 * Front-end and REST requests leave an old schema alone.
	 *
	 * @covers TC-CORE-004c
	 */
	public function test_front_end_and_rest_requests_never_migrate(): void {
		$this->provider();

		$this->go_to( home_url( '/' ) );
		rest_do_request( new WP_REST_Request( 'GET', '/' ) );

		$this->assertFalse( get_option( Migrator::VERSION_OPTION ) );
		$this->assertSame( array(), $this->real_tables() );
	}

	/**
	 * A failing step never advances the version; the next admin request retries.
	 *
	 * @covers TC-CORE-004f
	 */
	public function test_failed_step_keeps_the_version_and_the_next_admin_request_retries(): void {
		$target   = Schema::VERSION + 1;
		$provider = $this->provider( new Migrator( new SchemaRepository(), array( $this->fixture( $target, true ) ), $target ) );
		$log      = (string) tempnam( sys_get_temp_dir(), 'eorb' );
		$previous = (string) ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky

		$provider->on_admin_init();
		$after_first = (int) get_option( Migrator::VERSION_OPTION );
		$provider->on_admin_init();

		ini_set( 'error_log', $previous ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		$written = (string) file_get_contents( $log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		unlink( $log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink

		$this->assertSame( Schema::VERSION, $after_first );
		$this->assertSame( Schema::VERSION, (int) get_option( Migrator::VERSION_OPTION ) );
		$this->assertSame( array( $target, $target ), $this->ran );
		$this->assertStringContainsString( 'database migration stopped at version ' . Schema::VERSION . ': Injected failure.', $written );
		$this->assertFalse( get_option( Migrator::LOCK_OPTION ) );
	}

	/**
	 * A booted provider, optionally with a fixture migrator.
	 *
	 * @param Migrator|null $migrator Migrator to use instead of the real one.
	 */
	private function provider( ?Migrator $migrator = null ): DatabaseServiceProvider {
		$container = new Container();
		// The database provider's children (security, media routes) need jobs and the activity logger.
		( new JobsServiceProvider() )->register( $container );
		( new ActivityServiceProvider() )->register( $container );
		$provider = new DatabaseServiceProvider();
		$provider->register( $container );

		if ( null !== $migrator ) {
			$container->instance( Migrator::class, $migrator );
		}

		$provider->boot();

		return $provider;
	}

	/**
	 * A fixture migration that records its run.
	 *
	 * @param int  $version Version.
	 * @param bool $fails   Whether it throws.
	 */
	private function fixture( int $version, bool $fails = false ): Migration {
		$ran = &$this->ran;

		return new class( $version, $fails, $ran ) implements Migration {

			/**
			 * Build it.
			 *
			 * @param int             $version Version.
			 * @param bool            $fails   Whether up() throws.
			 * @param array<int, int> $ran     Shared run log.
			 */
			public function __construct( private int $version, private bool $fails, private array &$ran ) {
			}

			public function version(): int {
				return $this->version;
			}

			public function up(): void {
				$this->ran[] = $this->version;

				if ( $this->fails ) {
					throw new RuntimeException( 'Injected failure.' );
				}
			}
		};
	}

	/**
	 * Column names and keys of a CREATE TABLE statement.
	 *
	 * @param string $sql Statement.
	 * @return array{0: array<int, string>, 1: array<string, array<int, string>>}
	 */
	private function parse( string $sql ): array {
		$columns = array();
		$keys    = array();

		foreach ( array_slice( explode( "\n", $sql ), 1, -1 ) as $line ) {
			$line = trim( $line, " \t," );

			if ( preg_match( '/^(PRIMARY KEY|UNIQUE KEY (\S+)|KEY (\S+))\s+\(([^)]+)\)$/', $line, $m ) ) {
				$name          = 'PRIMARY KEY' === $m[1] ? 'PRIMARY' : trim( '' !== $m[2] ? $m[2] : $m[3], '`' );
				$keys[ $name ] = explode( ',', $m[4] );
				continue;
			}

			$columns[] = strtok( $line, ' ' );
		}

		return array( $columns, $keys );
	}
}
