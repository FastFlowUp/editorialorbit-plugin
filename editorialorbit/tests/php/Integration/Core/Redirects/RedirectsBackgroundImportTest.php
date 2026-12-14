<?php
/**
 * Large redirect imports in the background (EO-CORE-022, R948).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Redirects;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Redirects\RedirectImportJob;
use EditorialOrbit\Core\Redirects\RedirectsRepository;
use EditorialOrbit\Plugin;

/**
 * A real import of more than RedirectImportJob::THRESHOLD rows answers 202 and runs in
 * batches; dry runs and small imports stay synchronous.
 */
final class RedirectsBackgroundImportTest extends RedirectsTestCase {

	/**
	 * Set up.
	 */
	public function set_up(): void {
		parent::set_up();
		delete_option( RedirectImportJob::OPTION );
		delete_option( RedirectImportJob::LOCK_OPTION );
		as_unschedule_all_actions( RedirectImportJob::HOOK );
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		as_unschedule_all_actions( RedirectImportJob::HOOK );
		delete_option( RedirectImportJob::OPTION );
		parent::tear_down();
	}

	/**
	 * A 600-row file: the dry run answers at once; the import answers 202 and each run of the
	 * job imports the next batch, as the person who started it, with one Activity log entry.
	 *
	 * @covers TC-CORE-022r
	 */
	public function test_large_import_runs_in_the_background(): void {
		$csv = $this->csv( 600 );

		$dry = $this->call(
			'POST',
			'/redirects/import',
			array(
				'csv'     => $csv,
				'dry_run' => true,
			)
		);
		$this->assertSame( 200, $dry->get_status() );
		$this->assertTrue( $dry->get_data()['dry_run'] );
		$this->assertSame( 598, $dry->get_data()['added'] );
		$this->assertSame( 2, $dry->get_data()['skipped'] );
		$this->assertCount( 0, $this->rows(), 'A dry run changes nothing.' );

		$started = $this->call(
			'POST',
			'/redirects/import',
			array(
				'csv'     => $csv,
				'dry_run' => false,
			)
		);
		$this->assertSame( 202, $started->get_status() );
		$progress = $started->get_data();
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9]{20}$/', $progress['job_id'] );
		$this->assertSame( 'queued', $progress['state'] );
		$this->assertSame( 600, $progress['total'] );
		$this->assertSame( 0, $progress['done'] );
		$this->assertArrayNotHasKey( 'report', $progress );
		$this->assertCount( 0, $this->rows(), 'Nothing is imported in the request itself.' );
		$this->assertTrue( $this->jobs()->has_pending( RedirectImportJob::HOOK ) );
		$this->assertSame( $progress['job_id'], $this->call( 'GET', '/redirects/overview' )->get_data()['import']['job_id'], 'Redirects shows the running import.' );

		$admin = $this->people['administrator'];
		wp_set_current_user( 0 );
		$state_writes = 0;
		$count        = static function ( $value, $old_value, $option ) use ( &$state_writes ) {
			if ( RedirectsRepository::STATE_OPTION === $option ) {
				++$state_writes;
			}
			return $value;
		};
		add_filter( 'pre_update_option', $count, 10, 3 );

		$this->batch( $progress['job_id'] );
		$this->assertCount( RedirectImportJob::BATCH - 1, $this->rows(), 'The first batch has one row with a problem.' );
		wp_set_current_user( $admin );
		$middle = $this->call( 'GET', '/redirects/import/' . $progress['job_id'] )->get_data();
		$this->assertSame( 'running', $middle['state'] );
		$this->assertSame( RedirectImportJob::BATCH, $middle['done'] );
		$this->assertSame( 0, $this->imported_entries(), 'No log entry before the end.' );
		wp_set_current_user( 0 );

		$this->batch( $progress['job_id'] );
		$this->batch( $progress['job_id'] );
		remove_filter( 'pre_update_option', $count, 10 );
		$this->assertLessThanOrEqual( 3, $state_writes, 'The switched-on state is written at most once per batch.' );
		$this->assertFalse( $this->jobs()->has_pending( RedirectImportJob::HOOK ), 'No run is queued after the last batch.' );

		wp_set_current_user( $admin );
		$done = $this->call( 'GET', '/redirects/import/' . $progress['job_id'] );
		$this->assertSame( 200, $done->get_status() );
		$done = $done->get_data();
		$this->assertSame( 'done', $done['state'] );
		$this->assertSame( 600, $done['done'] );
		$this->assertFalse( $done['report']['dry_run'] );
		$this->assertSame( 600, $done['report']['total'] );
		$this->assertSame( 598, $done['report']['added'] );
		$this->assertSame( 0, $done['report']['updated'] );
		$this->assertSame( 2, $done['report']['skipped'] );
		$this->assertSame( array( 101, 401 ), array_column( $done['report']['errors'], 'row' ) );
		$this->assertCount( 100, $done['report']['preview'] );
		$this->assertCount( 598, $this->rows() );
		$this->assertSame( array( 301, $this->url( '/bg-new-500/' ) ), $this->follow( '/bg-old-500/' ) );
		$this->assertSame( array( 'enabled' => 598 ), get_option( RedirectsRepository::STATE_OPTION ) );
		$this->assertSame( '', get_option( RedirectImportJob::OPTION )['csv'], 'The file is dropped once imported.' );
		$this->assertNull( $this->call( 'GET', '/redirects/overview' )->get_data()['import'] );

		global $wpdb;
		$actors = $wpdb->get_col( $wpdb->prepare( "SELECT actor_id FROM {$wpdb->prefix}eorb_activity WHERE action = %s", 'redirects.imported' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test assertion.
		$this->assertSame( array( (string) $admin ), $actors, 'One log entry, as the person who imported.' );

		// A small import stays synchronous, with the same report shape.
		$small = $this->call(
			'POST',
			'/redirects/import',
			array(
				'csv'     => "source,target\n/small-old/,/small-new/\n",
				'dry_run' => false,
			)
		);
		$this->assertSame( 200, $small->get_status() );
		$this->assertSame( 1, $small->get_data()['added'] );
	}

	/**
	 * One import at a time: a second real import while one runs is refused; a check isn't.
	 *
	 * @covers TC-CORE-022s
	 */
	public function test_one_import_at_a_time(): void {
		$csv   = $this->csv( 400 );
		$first = $this->call(
			'POST',
			'/redirects/import',
			array(
				'csv'     => $csv,
				'dry_run' => false,
			)
		);
		$this->assertSame( 202, $first->get_status() );

		foreach ( array( $csv, "source,target\n/one/,/uno/\n" ) as $text ) {
			$second = $this->call(
				'POST',
				'/redirects/import',
				array(
					'csv'     => $text,
					'dry_run' => false,
				)
			);
			$this->assertSame( 409, $second->get_status() );
			$this->assertSame( 'eorb_redirects_import_running', $second->get_data()['code'] );
		}

		$check = $this->call(
			'POST',
			'/redirects/import',
			array(
				'csv'     => $csv,
				'dry_run' => true,
			)
		);
		$this->assertSame( 200, $check->get_status() );
		$this->assertSame( $first->get_data()['job_id'], get_option( RedirectImportJob::OPTION )['id'] );
	}

	/**
	 * The progress route needs `eorb_manage_redirects`; an unknown import is not found.
	 *
	 * @covers TC-CORE-022t
	 */
	public function test_progress_permissions(): void {
		$job_id = $this->call(
			'POST',
			'/redirects/import',
			array(
				'csv'     => $this->csv( 400 ),
				'dry_run' => false,
			)
		)->get_data()['job_id'];
		$path   = '/redirects/import/' . $job_id;

		wp_set_current_user( $this->people['author'] );
		$this->assertSame( 403, $this->call( 'GET', $path )->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'GET', $path )->get_status() );
		wp_set_current_user( $this->people['editor'] );
		$this->assertSame( 200, $this->call( 'GET', $path )->get_status(), 'Anyone who manages redirects may follow it.' );
		$missing = $this->call( 'GET', '/redirects/import/' . str_repeat( 'a', 20 ) );
		$this->assertSame( 404, $missing->get_status() );
		$this->assertSame( 'eorb_not_found', $missing->get_data()['code'] );
	}

	/**
	 * A stalled import (no run for a while and none queued) goes on from its cursor when its
	 * progress is read, and queues the next run.
	 *
	 * @covers TC-CORE-022u
	 */
	public function test_stalled_import_resumes(): void {
		$job_id = $this->call(
			'POST',
			'/redirects/import',
			array(
				'csv'     => $this->csv( 600 ),
				'dry_run' => false,
			)
		)->get_data()['job_id'];
		$this->batch( $job_id );

		// The queued run is lost and nothing has happened for ten minutes.
		as_unschedule_all_actions( RedirectImportJob::HOOK );
		$state               = get_option( RedirectImportJob::OPTION );
		$state['touched_at'] = time() - 600;
		update_option( RedirectImportJob::OPTION, $state, false );

		$progress = $this->call( 'GET', '/redirects/import/' . $job_id )->get_data();
		$this->assertSame( 'running', $progress['state'] );
		$this->assertSame( 2 * RedirectImportJob::BATCH, $progress['done'] );
		$this->assertCount( 2 * RedirectImportJob::BATCH - 2, $this->rows(), 'Two rows with a problem so far.' );
		$this->assertTrue( $this->jobs()->has_pending( RedirectImportJob::HOOK ), 'The next run is queued again.' );

		// A fresh import is left to its queued run.
		$again = $this->call( 'GET', '/redirects/import/' . $job_id )->get_data();
		$this->assertSame( 2 * RedirectImportJob::BATCH, $again['done'] );
	}

	/**
	 * A CSV file of `$count` rows; rows 101 and 401 (file lines) have a problem.
	 *
	 * @param int $count Rows.
	 */
	private function csv( int $count ): string {
		$csv = "source,target,type\n";
		for ( $i = 1; $i <= $count; $i++ ) {
			$csv .= in_array( $i, array( 100, 400 ), true ) ? "/bg-bad-{$i}/,/x/,999\n" : "/bg-old-{$i}/,/bg-new-{$i}/,301\n";
		}

		return $csv;
	}

	/**
	 * Run the job's next batch, as Action Scheduler would.
	 *
	 * @param string $job_id Import ID.
	 */
	private function batch( string $job_id ): void {
		as_unschedule_all_actions( RedirectImportJob::HOOK );
		do_action( RedirectImportJob::HOOK, array( 'job_id' => $job_id ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the plugin's own job name.
	}

	/**
	 * `redirects.imported` entries.
	 */
	private function imported_entries(): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}eorb_activity WHERE action = %s", 'redirects.imported' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test assertion.
	}

	/**
	 * The job scheduler.
	 */
	private function jobs(): JobScheduler {
		return Plugin::instance()->container()->get( JobScheduler::class );
	}
}
