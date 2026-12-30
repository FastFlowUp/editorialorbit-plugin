<?php
/**
 * `eorb_network_migrate` batching.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Jobs;

use Brain\Monkey\Functions;
use EditorialOrbit\Core\Database\MigrationResult;
use EditorialOrbit\Core\Database\Migrator;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Jobs\NetworkMigrateJob;
use EditorialOrbit\Tests\Unit\TestCase;
use Mockery;

/**
 * Sites are migrated 50 at a time; a full batch queues the next one.
 *
 * Unit-level check behind TC-CORE-004d.
 *
 * @covers TC-CORE-004d
 */
final class NetworkMigrateJobTest extends TestCase {

	/**
	 * Sites switched to, in order.
	 *
	 * @var array<int, int>
	 */
	private array $switched = array();

	/**
	 * Network options written.
	 *
	 * @var array<string, mixed>
	 */
	private array $saved = array();

	protected function set_up(): void {
		parent::set_up();
		$this->switched = array();

		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'switch_to_blog' )->alias(
			function ( $id ) {
				$this->switched[] = $id;
				return true;
			}
		);
		Functions\when( 'restore_current_blog' )->justReturn( true );
		$this->saved = array();
		Functions\when( 'update_site_option' )->alias(
			function ( $name, $value ) {
				$this->saved[ $name ] = $value;
				return true;
			}
		);
	}

	public function test_full_batch_migrates_each_site_and_queues_the_next_offset(): void {
		Functions\expect( 'get_sites' )->once()->with(
			Mockery::subset(
				array(
					'number' => 50,
					'offset' => 100,
				)
			)
		)->andReturn( range( 101, 150 ) );

		$migrator = Mockery::mock( Migrator::class );
		$migrator->shouldReceive( 'maybe_run' )->times( 50 )->andReturn( new MigrationResult( MigrationResult::CURRENT, 1, 1 ) );
		$migrator->shouldReceive( 'target_version' )->andReturn( 4 );
		$scheduler = Mockery::mock( JobScheduler::class );
		$scheduler->shouldReceive( 'enqueue_async' )->once()->with( 'eorb_network_migrate', array( 'offset' => 150 ), 'core' );

		$visited = ( new NetworkMigrateJob( $migrator, $scheduler ) )->run( array( 'offset' => 100 ) );

		$this->assertSame( 50, $visited );
		$this->assertSame( range( 101, 150 ), $this->switched );
		$this->assertSame( 'running', $this->saved['eorb_network_migrate']['state'] );
		$this->assertSame( 150, $this->saved['eorb_network_migrate']['offset'] );
	}

	public function test_last_partial_batch_stops_the_chain(): void {
		Functions\expect( 'get_sites' )->once()->andReturn( array( 7, 8 ) );

		$migrator = Mockery::mock( Migrator::class );
		$migrator->shouldReceive( 'maybe_run' )->twice()->andReturn( new MigrationResult( MigrationResult::MIGRATED, 0, 1 ) );
		$migrator->shouldReceive( 'target_version' )->andReturn( 4 );
		$scheduler = Mockery::mock( JobScheduler::class );
		$scheduler->shouldNotReceive( 'enqueue_async' );

		$this->assertSame( 2, ( new NetworkMigrateJob( $migrator, $scheduler ) )->run( array( 'offset' => 50 ) ) );
		$this->assertSame(
			array(
				'version' => 4,
				'state'   => 'done',
			),
			array_intersect_key( $this->saved['eorb_network_migrate'], array_flip( array( 'version', 'state' ) ) )
		);
	}

	public function test_single_site_does_nothing(): void {
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\expect( 'get_sites' )->never();

		$migrator  = Mockery::mock( Migrator::class );
		$scheduler = Mockery::mock( JobScheduler::class );

		$this->assertSame( 0, ( new NetworkMigrateJob( $migrator, $scheduler ) )->run( array() ) );
	}

	/**
	 * An update queues one pass over the network; a finished pass isn't queued again.
	 *
	 * @covers TC-CORE-004g
	 */
	public function test_an_update_queues_one_pass_and_a_finished_pass_stays_finished(): void {
		$stored = array();
		Functions\when( 'get_site_option' )->alias( fn() => $stored );
		$migrator = Mockery::mock( Migrator::class );
		$migrator->shouldReceive( 'target_version' )->andReturn( 4 );
		$scheduler = Mockery::mock( JobScheduler::class );
		$scheduler->shouldReceive( 'unschedule_matching' )->once()->with( 'eorb_network_migrate', array() );
		$scheduler->shouldReceive( 'enqueue_async' )->once()->with( 'eorb_network_migrate', array( 'offset' => 0 ), 'core' );
		$job = new NetworkMigrateJob( $migrator, $scheduler );

		$this->assertFalse( $job->maybe_start( false ), 'Not network-active: other sites are not ours.' );
		$this->assertTrue( $job->maybe_start( true ) );
		$this->assertSame( 'running', $this->saved['eorb_network_migrate']['state'] );

		$stored = array(
			'version' => 4,
			'state'   => 'done',
		);
		Functions\when( 'get_site_option' )->justReturn( $stored );
		$this->assertFalse( $job->maybe_start( true ) );
	}
}
