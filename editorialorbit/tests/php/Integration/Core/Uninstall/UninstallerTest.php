<?php
/**
 * Safe uninstall: keep data by default, delete everything but post content when asked (EO-CORE-011).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Uninstall;

use ActionScheduler;
use EditorialOrbit\Bootstrap\Uninstaller;
use EditorialOrbit\Core\Database\Migrator;
use EditorialOrbit\Core\Database\Schema;
use EditorialOrbit\Core\Redirects\RedirectsSchema;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Plugin;
use WP_UnitTestCase;

/**
 * Never drops a real table: the agents share one test database. Every `DROP TABLE` the
 * uninstall sends is recorded and replaced with a no-op, and everything else it changes is
 * rolled back with the test's transaction.
 */
final class UninstallerTest extends WP_UnitTestCase {

	/**
	 * Tables the uninstall asked to drop (full names).
	 *
	 * @var list<string>
	 */
	private array $dropped = array();

	public function set_up(): void {
		parent::set_up();
		$this->dropped = array();
		// Before the test library's own filter (10), which would make it DROP TEMPORARY TABLE.
		add_filter( 'query', array( $this, 'intercept_drop' ), -1000 );
		Plugin::instance()->container()->get( StatusRegistry::class )->register_post_statuses();
	}

	public function tear_down(): void {
		remove_filter( 'query', array( $this, 'intercept_drop' ), -1000 );
		parent::tear_down();
		wp_roles()->for_site();
	}

	/**
	 * `query`: record a DROP TABLE and send a harmless query instead.
	 *
	 * @param string $query SQL.
	 */
	public function intercept_drop( $query ) {
		if ( 1 === preg_match( '/^\s*DROP\s+TABLE\s+(?:IF\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?/i', (string) $query, $match ) ) {
			$this->dropped[] = $match[1];
			return 'SELECT 1';
		}

		return $query;
	}

	/**
	 * Data in every place the uninstall cleans: a post in an EditorialOrbit status with hidden
	 * meta, a preview copy, a user option, an option, a transient and a pending job.
	 *
	 * @return array{post: int, preview: int, user: int}
	 */
	private function seed(): array {
		global $wpdb;

		$post = self::factory()->post->create( array( 'post_content' => 'The Q4 pricing explainer body.' ) );
		// Set the status directly: the workflow's own hooks would otherwise manage it.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test set-up.
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'eorb-in-review' ), array( 'ID' => $post ) );
		clean_post_cache( $post );
		update_post_meta( $post, '_eorb_task_id', 41 );
		update_post_meta( $post, 'eorb_seo_title', 'Pricing' );
		update_post_meta( $post, 'other_plugin_key', 'keep' );

		$preview = self::factory()->post->create();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test set-up.
		$wpdb->update( $wpdb->posts, array( 'post_status' => StatusRegistry::PREVIEW ), array( 'ID' => $preview ) );
		clean_post_cache( $preview );

		$user = self::factory()->user->create( array( 'role' => 'editor' ) );
		update_user_option( $user, 'eorb_recent', '[]' );

		update_option( 'eorb_onboarding', array( 'completed_at' => '2026-12-01' ) );
		set_transient( 'eorb_probe', 1, HOUR_IN_SECONDS );
		as_schedule_single_action( time() + DAY_IN_SECONDS, 'eorb_probe_job', array( array() ), JobScheduler::group( 'core' ) );

		return array(
			'post'    => $post,
			'preview' => $preview,
			'user'    => $user,
		);
	}

	/**
	 * Pending and finished actions in the EditorialOrbit groups.
	 */
	private static function our_actions(): int {
		$count = 0;
		foreach ( JobScheduler::groups() as $group ) {
			$count += (int) ActionScheduler::store()->query_actions( array( 'group' => $group ), 'count' );
		}

		return $count;
	}

	/**
	 * Default (setting off): nothing is removed.
	 *
	 * @covers TC-CORE-011c
	 */
	public function test_default_keeps_everything(): void {
		$ids = $this->seed();
		update_option( 'eorb_settings_general', array( 'delete_data_on_uninstall' => false ) );

		Uninstaller::run();

		$this->assertSame( array(), $this->dropped );
		$this->assertSame( 'eorb-in-review', get_post_status( $ids['post'] ) );
		$this->assertSame( '41', get_post_meta( $ids['post'], '_eorb_task_id', true ) );
		$this->assertNotNull( get_post( $ids['preview'] ) );
		$this->assertSame( '[]', get_user_option( 'eorb_recent', $ids['user'] ) );
		$this->assertNotFalse( get_option( 'eorb_onboarding' ) );
		$this->assertNotFalse( get_option( Migrator::VERSION_OPTION ) );
		$this->assertNotNull( get_role( 'eorb_approver' ) );
		$this->assertTrue( get_role( 'administrator' )->has_cap( 'eorb_manage_settings' ) );
		$this->assertTrue( as_has_scheduled_action( 'eorb_probe_job' ) );
	}

	/**
	 * Delete all data: tables, options, transients, meta, capabilities, role, jobs and preview
	 * copies go; posts keep their content and leave EditorialOrbit statuses for `draft`.
	 *
	 * @covers TC-CORE-011d
	 */
	public function test_delete_all_data_removes_everything_but_post_content(): void {
		global $wpdb;

		$ids = $this->seed();
		update_option( 'eorb_settings_general', array( 'delete_data_on_uninstall' => true ) );

		Uninstaller::run();

		$expected = array_map( static fn( string $name ): string => $wpdb->prefix . $name, Schema::table_names() );
		$this->assertCount( 46, $expected, 'R74: 46 tables.' );
		$this->assertSame( array(), array_diff( $expected, $this->dropped ), 'Every schema table is dropped.' );

		clean_post_cache( $ids['post'] );
		$post = get_post( $ids['post'] );
		$this->assertNotNull( $post );
		$this->assertSame( 'draft', $post->post_status );
		$this->assertSame( 'The Q4 pricing explainer body.', $post->post_content );
		$this->assertSame( '', get_post_meta( $ids['post'], '_eorb_task_id', true ) );
		$this->assertSame( '', get_post_meta( $ids['post'], 'eorb_seo_title', true ) );
		$this->assertSame( 'keep', get_post_meta( $ids['post'], 'other_plugin_key', true ) );
		$this->assertNull( get_post( $ids['preview'] ) );

		$this->assertFalse( get_user_option( 'eorb_recent', $ids['user'] ) );
		$this->assertFalse( get_option( 'eorb_onboarding' ) );
		$this->assertFalse( get_option( 'eorb_settings_general' ) );
		$this->assertFalse( get_option( Migrator::VERSION_OPTION ) );
		$this->assertFalse( get_transient( 'eorb_probe' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$left = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s OR option_name LIKE %s', $wpdb->options, 'eorb\_%', '\_transient\_%eorb\_%' ) );
		$this->assertSame( array(), $left );

		$this->assertNull( get_role( 'eorb_approver' ) );
		foreach ( wp_roles()->role_objects as $role ) {
			foreach ( array_keys( $role->capabilities ) as $cap ) {
				$this->assertStringStartsNotWith( 'eorb_', (string) $cap, $role->name );
			}
		}

		$this->assertSame( 0, self::our_actions() );
		$this->assertFalse( as_has_scheduled_action( 'eorb_probe_job' ) );
	}

	/**
	 * Network uninstall: each site follows its own setting; network data stays while a site keeps its data.
	 *
	 * @group ms-required
	 * @covers TC-CORE-011e
	 */
	public function test_multisite_each_site_follows_its_own_setting(): void {
		global $wpdb;

		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}

		update_option( 'eorb_settings_general', array( 'delete_data_on_uninstall' => false ) );
		update_option( 'eorb_onboarding', array( 'completed_at' => '2026-12-01' ) );
		update_site_option( 'eorb_network_defaults', array( 'staging_domains' => array() ) );

		$site = (int) self::factory()->blog->create();
		switch_to_blog( $site );
		$site_prefix = $wpdb->prefix;
		update_option( Migrator::VERSION_OPTION, Schema::VERSION );
		update_option( 'eorb_settings_general', array( 'delete_data_on_uninstall' => true ) );
		update_option( 'eorb_onboarding', array( 'completed_at' => '2026-12-01' ) );
		restore_current_blog();

		Uninstaller::run();

		$main_prefix = $wpdb->get_blog_prefix( get_main_site_id() );
		$site_drops  = array_filter( $this->dropped, static fn( string $table ): bool => 0 === strpos( $table, $site_prefix . 'eorb_' ) );
		// The 46 schema tables (R74) and the redirects table, which Redirects drops itself (M9-T04).
		$site_tables = array_map( static fn( string $name ): string => $site_prefix . $name, array_merge( Schema::table_names(), array( RedirectsSchema::TABLE ) ) );
		$this->assertCount( 47, $site_tables );
		$this->assertEqualsCanonicalizing( $site_tables, array_values( $site_drops ), 'Site 2 drops its tables.' );
		foreach ( $this->dropped as $table ) {
			$this->assertStringStartsWith( $site_prefix, $table, 'Only site 2 tables are dropped.' );
		}
		$this->assertNotSame( $main_prefix, $site_prefix );

		$this->assertNotFalse( get_option( 'eorb_onboarding' ), 'Site 1 keeps its options.' );
		$this->assertNotFalse( get_option( Migrator::VERSION_OPTION ) );
		$this->assertNotNull( get_role( 'eorb_approver' ) );

		switch_to_blog( $site );
		wp_cache_flush();
		$this->assertFalse( get_option( 'eorb_onboarding' ), 'Site 2 options are gone.' );
		$this->assertFalse( get_option( 'eorb_settings_general' ) );
		restore_current_blog();

		$this->assertNotFalse( get_site_option( 'eorb_network_defaults' ), 'Network data stays while site 1 keeps its data.' );
	}
}
