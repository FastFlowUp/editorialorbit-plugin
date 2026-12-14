<?php
/**
 * The Sites module turned off (M2-T33, EO-HUB-006 AC 3).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sites;

use ActionScheduler;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Core\Settings\ModuleSwitcher;
use EditorialOrbit\Modules\Sites\Jobs\SiteJobs;
use EditorialOrbit\Modules\Sites\Schema;
use EditorialOrbit\Modules\Sites\Targets\PublishTargetRepository;

/**
 * With Sites off, the jobs a running module queued find nothing to run them: no push, health
 * poll or webhook processing, no request to the site, and every row and the pairing are kept.
 */
final class ModuleOffTest extends SitesTestCase {

	/**
	 * Turn Sites off with a push, a health poll and a received webhook queued; run every due
	 * Sites job for the next hour; nothing reaches the site and the data stays.
	 *
	 * @covers TC-HUB-006c
	 */
	public function test_module_off_runs_no_sites_jobs_and_keeps_the_data(): void {
		[ $blog, $site_id ] = $this->paired_site();
		$this->sign_in( 'administrator' );
		$task = $this->task_with_post( 'publish' );
		$this->call( 'PUT', "/tasks/{$task}/targets", array( 'targets' => array( array( 'site_id' => $site_id ) ) ) );
		$target_id = (int) $this->container()->get( PublishTargetRepository::class )->find_for_site( $task, $site_id )?->id;
		$this->assertSame( 'live', $this->push( $target_id ) );

		// What a running module leaves queued: a received webhook (its processing job), a push
		// and the hourly health poll.
		$hook = $blog->webhook(
			'post.updated',
			array(
				'post_id'     => 40,
				'remote_id'   => 'pt_' . $target_id,
				'status'      => 'publish',
				'modified_at' => '2026-11-17T08:14:00Z',
			)
		);
		$this->assertSame( 202, $hook->get_status() );
		$jobs = $this->container()->get( JobScheduler::class );
		$this->assertTrue( $jobs->is_ready() );
		SiteJobs::push( $jobs, $target_id, 'upsert', 1, 10 * MINUTE_IN_SECONDS );
		$jobs->schedule_single( time() + 30 * MINUTE_IN_SECONDS, SiteJobs::HEALTH_POLL, array(), SiteJobs::MODULE, false );
		$jobs->schedule_every( SiteJobs::HEALTH_POLL, HOUR_IN_SECONDS, SiteJobs::MODULE );
		$this->assertNotSame( array(), $jobs->pending( SiteJobs::WEBHOOK_PROCESS, array(), SiteJobs::MODULE ), 'The webhook queued its processing.' );

		$before = $this->snapshot();
		$sent   = count( $blog->requests );

		// Settings › Modules: Sites off (it was on).
		update_option( ModuleLoader::OPTION, array_merge( (array) get_option( ModuleLoader::OPTION, array() ), array( 'sites' => true ) ) );
		$switcher = $this->container()->get( ModuleSwitcher::class );
		$changed  = $switcher->change( array( 'sites' => false ), true, get_current_user_id(), 'rest' );
		$this->assertSame( array( 'sites' ), $changed['removed'] );
		$this->assertNotContains( 'sites', $switcher->effective(), 'The next request doesn\'t load Sites.' );

		// The next request: the loader skipped the module, so none of its hooks or routes exist.
		$this->unload_sites();
		foreach ( array( SiteJobs::PUSH, SiteJobs::HEALTH_POLL, SiteJobs::WEBHOOK_PROCESS, SiteJobs::STRUCTURE_SYNC, SiteJobs::RESUME ) as $job ) {
			$this->assertFalse( has_action( $job ), "Nothing else runs {$job}." );
		}

		// Run every Sites job due in the next hour (the recurring health poll was cancelled).
		$ids = as_get_scheduled_actions(
			array(
				'group'        => JobScheduler::group( SiteJobs::MODULE ),
				'status'       => 'pending',
				'date'         => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
				'date_compare' => '<=',
				'per_page'     => -1,
			),
			'ids'
		);
		$this->assertNotSame( array(), $ids );
		foreach ( $ids as $action_id ) {
			try {
				ActionScheduler::runner()->process_action( (int) $action_id, 'eorb-test' );
			} catch ( \Throwable $error ) {
				unset( $error ); // Action Scheduler records an action without callbacks as failed.
			}
		}

		// A webhook arriving now finds no route and stores nothing.
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset for the next request.
		rest_get_server();
		$late = $blog->webhook( 'post.updated', array( 'post_id' => 40 ) );
		$this->assertSame( 404, $late->get_status() );

		$this->assertSame( $sent, count( $blog->requests ), 'Nothing was sent to the site.' );
		$this->assertSame( $before, $this->snapshot(), 'Sites, pairing, targets and events are kept and unchanged.' );
		$this->assertSame( array(), ( new Schema() )->missing(), 'The tables stay.' );
	}

	/**
	 * Remove the hooks the Sites module added (not the receiving side, which runs on every site).
	 */
	private function unload_sites(): void {
		global $wp_filter;
		foreach ( $wp_filter as $hook => $wp_hook ) {
			foreach ( $wp_hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$fn = $callback['function'];
					if ( ! is_array( $fn ) || ! is_object( $fn[0] ) ) {
						continue;
					}
					$class_name = get_class( $fn[0] );
					if ( str_starts_with( $class_name, 'EditorialOrbit\\Modules\\Sites\\' ) && ! str_starts_with( $class_name, 'EditorialOrbit\\Modules\\Sites\\Destination\\' ) ) {
						remove_filter( (string) $hook, $fn, (int) $priority );
					}
				}
			}
		}
	}

	/**
	 * Every row of the module's tables and its pairing settings.
	 *
	 * @return array<string, mixed>
	 */
	private function snapshot(): array {
		global $wpdb;
		$rows = array();
		foreach ( array_keys( Schema::bodies() ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
			$rows[ $table ] = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY 1, 2', $wpdb->prefix . $table ), ARRAY_A );
		}
		$this->assertNotSame( array(), $rows['eorb_sites'] ?? array() );
		$this->assertNotSame( array(), $rows['eorb_publish_targets'] ?? array() );
		$this->assertNotSame( array(), $rows['eorb_sync_events'] ?? array() );
		$rows['settings'] = get_option( \EditorialOrbit\Modules\Sites\SitesSettings::OPTION );

		return $rows;
	}
}
