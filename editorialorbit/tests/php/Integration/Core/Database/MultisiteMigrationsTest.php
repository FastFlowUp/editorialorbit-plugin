<?php
/**
 * Per-site tables on a network (EO-CORE-004).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Database;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Database\DatabaseServiceProvider;
use EditorialOrbit\Core\Database\Migrator;
use EditorialOrbit\Core\Database\Schema;
use EditorialOrbit\Core\Fields\FieldValueMover;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Jobs\JobsServiceProvider;
use EditorialOrbit\Core\Jobs\NetworkMigrateJob;
use WP_UnitTestCase;

/**
 * Runs only in the multisite suite (WP_TESTS_MULTISITE=1).
 *
 * @group ms-required
 */
final class MultisiteMigrationsTest extends WP_UnitTestCase {

	use RealTables;

	/**
	 * Sites created by the test.
	 *
	 * @var array<int, int>
	 */
	private array $sites = array();

	public function set_up(): void {
		parent::set_up();

		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}

		$this->use_real_tables();
		$this->reset_schema();
		update_site_option( 'active_sitewide_plugins', array( plugin_basename( EORB_FILE ) => time() ) );
	}

	public function tear_down(): void {
		if ( is_multisite() ) {
			foreach ( $this->sites as $site_id ) {
				switch_to_blog( $site_id );
				$this->reset_schema();
				restore_current_blog();
				wp_delete_site( $site_id );
			}
			delete_site_option( 'active_sitewide_plugins' );
			delete_site_option( NetworkMigrateJob::OPTION );
			as_unschedule_all_actions( NetworkMigrateJob::HOOK );
			$this->restore_schema();
		}
		parent::tear_down();
	}

	/**
	 * Every site of the network, and a site created later, gets its own tables and version.
	 *
	 * @covers TC-CORE-004d
	 */
	public function test_network_activation_and_new_sites_get_their_own_tables(): void {
		$this->sites[] = (int) self::factory()->blog->create();

		$container = new Container();
		$database  = new DatabaseServiceProvider();
		$jobs      = new JobsServiceProvider();
		$database->register( $container );
		$jobs->register( $container );
		$database->boot();
		$jobs->boot();

		// Network activation of a network of up to 50 sites: one batch of the network job.
		$container->get( NetworkMigrateJob::class )->run( array( 'offset' => 0 ) );

		// A third site created afterwards migrates on wp_initialize_site.
		$this->sites[] = (int) self::factory()->blog->create();

		foreach ( array_merge( array( get_main_site_id() ), $this->sites ) as $site_id ) {
			switch_to_blog( $site_id );
			$this->assertCount( 46, $this->real_tables(), "site $site_id tables" );
			$this->assertSame( Schema::VERSION, (int) get_option( Migrator::VERSION_OPTION ), "site $site_id version" );
			restore_current_blog();
		}
	}

	/**
	 * An update (no activation) of a network-active plugin: the main site's first admin or
	 * cron request queues one pass over every site, which migrates sites nobody opened (their
	 * custom field move starts too); a finished pass isn't queued again, a stopped one resumes.
	 *
	 * @covers TC-CORE-004g
	 */
	public function test_an_update_migrates_every_site_without_its_dashboard(): void {
		$this->sites[] = (int) self::factory()->blog->create();
		$this->sites[] = (int) self::factory()->blog->create();
		foreach ( $this->sites as $site_id ) {
			switch_to_blog( $site_id );
			$this->reset_schema();
			delete_option( FieldValueMover::OPTION );
			restore_current_blog();
		}

		$container = new Container();
		$database  = new DatabaseServiceProvider();
		$jobs      = new JobsServiceProvider();
		$database->register( $container );
		$jobs->register( $container );
		$jobs->boot();
		$scheduler = $container->get( JobScheduler::class );

		$jobs->start_network_migrate();
		$jobs->start_network_migrate();

		$pending = $scheduler->pending( NetworkMigrateJob::HOOK );
		$this->assertCount( 1, $pending, 'One pass, queued once.' );
		$this->assertSame( array( 'offset' => 0 ), array_values( $pending )[0]['payload'] );
		$this->assertSame( 'running', NetworkMigrateJob::status()['state'] );
		foreach ( $this->sites as $site_id ) {
			switch_to_blog( $site_id );
			$this->assertSame( 0, (int) get_option( Migrator::VERSION_OPTION, 0 ), "site $site_id waits for the pass" );
			restore_current_blog();
		}

		as_unschedule_all_actions( NetworkMigrateJob::HOOK );
		$container->get( NetworkMigrateJob::class )->run( array( 'offset' => 0 ) );

		foreach ( $this->sites as $site_id ) {
			switch_to_blog( $site_id );
			$this->assertSame( Schema::VERSION, (int) get_option( Migrator::VERSION_OPTION ), "site $site_id version" );
			$move = get_option( FieldValueMover::OPTION );
			$this->assertIsArray( $move, "site $site_id custom field move started" );
			restore_current_blog();
		}
		$status = NetworkMigrateJob::status();
		$this->assertSame( 'done', $status['state'] );
		$this->assertSame( Schema::VERSION, $status['version'] );

		$jobs->start_network_migrate();
		$this->assertSame( array(), $scheduler->pending( NetworkMigrateJob::HOOK ), 'A finished pass is not queued again.' );

		// A pass that stopped (no batch for 10 minutes, nothing queued) resumes from its offset.
		update_site_option(
			NetworkMigrateJob::OPTION,
			array(
				'version'    => Schema::VERSION,
				'state'      => 'running',
				'offset'     => 50,
				'touched_at' => time() - NetworkMigrateJob::STALE_SECONDS - 1,
			)
		);
		$jobs->start_network_migrate();
		$this->assertSame( array( array( 'offset' => 50 ) ), array_column( array_values( $scheduler->pending( NetworkMigrateJob::HOOK ) ), 'payload' ) );
	}
}
