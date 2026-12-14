<?php
/**
 * The "Lumen" demo seed (M1-T02): `wp eo-test seed` is idempotent and `--reset` removes only
 * what the seed made.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Seed;

use DateTimeImmutable;
use EditorialOrbit\Core\Activity\ActivityServiceProvider;
use EditorialOrbit\Core\Labels\LabelsServiceProvider;
use EditorialOrbit\Core\Notifications\NotificationsServiceProvider;
use EditorialOrbit\Core\Teams\TeamsServiceProvider;
use EditorialOrbit\Modules\Briefs\BriefsServiceProvider;
use EditorialOrbit\Modules\Plan\Comments\CommentsServiceProvider;
use EditorialOrbit\Modules\Plan\TaskExtrasServiceProvider;
use EditorialOrbit\Tests\Integration\Core\Activity\ActivityControllerTest;
use EditorialOrbit\Tests\Integration\Modules\Workflows\WorkflowsTestCase;
use EditorialOrbit\Tests\Seed\SeedLedger;
use EditorialOrbit\Tests\Seed\SeedRepository;
use EditorialOrbit\Tests\Seed\SeedRest;
use EditorialOrbit\Tests\Seed\Seeder;

/**
 * Seeds the demo profile twice on the Free plugin (Pro isn't loaded here, so no campaigns or
 * multi-step workflows), then resets it.
 *
 * @covers TC-CORE-001g
 */
final class DemoSeedTest extends WorkflowsTestCase {

	/**
	 * The test accounts the demo profile acts as (environments.md §4).
	 */
	private const ACCOUNTS = array(
		'editor1'   => 'editor',
		'maya'      => 'editor',
		'approver1' => 'eorb_approver',
		'author1'   => 'author',
		'aisha'     => 'author',
		'multi1'    => 'author',
	);

	/**
	 * Accounts this test made, removed again in tear_down.
	 *
	 * @var list<int>
	 */
	private array $made_users = array();

	/**
	 * A task that was there before the seed.
	 *
	 * @var int
	 */
	private int $own_task = 0;

	public function set_up(): void {
		parent::set_up();

		$seed = WP_CONTENT_DIR . '/eo-mocks/seed/bootstrap.php';
		if ( ! is_readable( $seed ) || ! is_readable( WP_CONTENT_DIR . '/eo-fixtures/seed/demo.json' ) ) {
			$this->markTestSkipped( 'The seed runs in wp-env, where tests/mocks and tests/fixtures are mapped into wp-content.' );
		}
		require_once $seed;

		ActivityControllerTest::boot_providers(
			array(
				ActivityServiceProvider::class,
				NotificationsServiceProvider::class,
				TeamsServiceProvider::class,
				LabelsServiceProvider::class,
				CommentsServiceProvider::class,
				TaskExtrasServiceProvider::class,
				BriefsServiceProvider::class,
			)
		);
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();

		if ( ! get_user_by( 'login', 'admin' ) ) {
			$this->made_users[] = self::factory()->user->create(
				array(
					'user_login' => 'admin',
					'role'       => 'administrator',
				)
			);
		}
		foreach ( self::ACCOUNTS as $login => $role ) {
			if ( ! get_user_by( 'login', $login ) ) {
				$this->made_users[] = self::factory()->user->create(
					array(
						'user_login' => $login,
						'role'       => $role,
					)
				);
			}
		}
		delete_option( SeedLedger::OPTION );
	}

	public function tear_down(): void {
		global $wpdb;

		// Services commit their own transactions, so leave the test database as it was.
		$this->seeder()->reset();
		if ( $this->own_task > 0 ) {
			( new SeedRepository() )->delete_task( $this->own_task );
		}
		foreach ( $this->made_users as $user_id ) {
			wp_delete_user( $user_id );
		}
		$wpdb->query( 'COMMIT' );

		parent::tear_down();
	}

	public function test_seeding_twice_makes_nothing_twice_and_reset_removes_only_seed_data(): void {
		$this->own_task = (int) $this->rest()->call( 'maya', 'POST', '/tasks', array( 'title' => 'Not seed data' ) )['id'];
		$before         = $this->table_counts();
		$today          = new DateTimeImmutable( 'now', wp_timezone() );

		$first = $this->seeder()->seed( 'demo', $today );
		$this->assertSame( 22, $first['task']['created'] );
		$this->assertSame( 2, $first['team']['created'] + $first['team']['kept'] );
		$this->assertSame( 6, $first['label']['created'] + $first['label']['kept'] );
		$this->assertSame( 6, $first['campaign']['created'], 'Campaigns are part of the one plugin.' );
		$this->assertSame( 2, $first['workflow']['created'], 'So are multi-step workflows.' );

		$seeded = $this->table_counts();
		$this->assertSame( $this->every_status(), $this->seeded_statuses() );
		$this->assertGreaterThan( $before['eorb_comments'], $seeded['eorb_comments'] );
		$this->assertGreaterThan( $before['eorb_briefs'], $seeded['eorb_briefs'] );

		$second = $this->seeder()->seed( 'demo', $today );
		foreach ( $second as $type => $counts ) {
			$this->assertSame( 0, $counts['created'], "The second run made a {$type} again." );
		}
		$this->assertSame( 22, $second['task']['kept'] );
		$this->assertSame( $seeded, $this->table_counts(), 'The second run changed the data.' );

		$this->seeder()->reset();
		$after = $this->table_counts();
		foreach ( array( 'eorb_tasks', 'eorb_briefs', 'eorb_comments', 'eorb_workflow_runs', 'eorb_task_links', 'eorb_object_terms', 'seed_posts' ) as $table ) {
			$this->assertSame( $before[ $table ], $after[ $table ], "Reset left seed rows in {$table}." );
		}
		$this->assertNotNull( $this->repository()->get( $this->own_task ), 'Reset removed a task the seed did not make.' );
		$this->assertFalse( get_option( SeedLedger::OPTION ) );
	}

	/**
	 * A seeder over the mapped fixtures.
	 */
	private function seeder(): Seeder {
		return new Seeder( new SeedLedger(), $this->rest(), Seeder::default_fixtures() );
	}

	/**
	 * The REST caller.
	 */
	private function rest(): SeedRest {
		return new SeedRest();
	}

	/**
	 * Statuses of the seeded tasks, as the task page shows them (Needs changes included).
	 *
	 * @return list<string>
	 */
	private function seeded_statuses(): array {
		$statuses = array();
		foreach ( ( new SeedLedger() )->of_type( 'task' ) as $item ) {
			$task       = $this->rest()->call( 'admin', 'GET', '/tasks/' . $item['id'] );
			$statuses[] = (string) $task['status_label'];
		}
		$statuses = array_values( array_unique( $statuses ) );
		sort( $statuses );

		return $statuses;
	}

	/**
	 * Every status the demo covers.
	 *
	 * @return list<string>
	 */
	private function every_status(): array {
		$statuses = array( 'Approved', 'Draft', 'In review', 'Legal check', 'Needs changes', 'Published', 'Scheduled' );
		sort( $statuses );

		return $statuses;
	}

	/**
	 * Row counts of the tables the seed writes to, and the posts it tagged.
	 *
	 * @return array<string, int>
	 */
	private function table_counts(): array {
		global $wpdb;

		$counts = array();
		foreach ( array( 'eorb_tasks', 'eorb_briefs', 'eorb_comments', 'eorb_workflow_runs', 'eorb_step_runs', 'eorb_task_links', 'eorb_object_terms', 'eorb_contents', 'eorb_teams' ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
			$counts[ $table ] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . $table ) );
		}
		// Deleting a campaign is a soft delete that keeps its labels for Undo, so campaign rows
		// stay after a reset: count the labels of other objects only.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$counts['eorb_object_terms'] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE object_type <> %s', $wpdb->prefix . 'eorb_object_terms', 'campaign' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$counts['seed_posts'] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE meta_key = %s', $wpdb->postmeta, SeedLedger::POST_META ) );

		return $counts;
	}
}
