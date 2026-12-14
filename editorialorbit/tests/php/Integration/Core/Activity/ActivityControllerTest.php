<?php
/**
 * GET /activity against WordPress: per-object rules, paging, the System actor, no write routes.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Activity;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Activity\ActivityServiceProvider;
use EditorialOrbit\Core\Capabilities\Lookups\CampaignLookup;
use EditorialOrbit\Core\Capabilities\Lookups\NullTaskLookup;
use EditorialOrbit\Core\Capabilities\Lookups\StepAssignment;
use EditorialOrbit\Core\Capabilities\Lookups\TaskFacts;
use EditorialOrbit\Core\Capabilities\Lookups\TaskLookup;
use EditorialOrbit\Core\Capabilities\Lookups\TeamMembership;
use EditorialOrbit\Core\Capabilities\MetaCaps;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Teams\TeamService;
use EditorialOrbit\Core\Teams\TeamsServiceProvider;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Core\Rest\RestTestCase;
use WP_REST_Request;

/**
 * EO-CORE-007, EO-CORE-008 (back end of More › History).
 */
final class ActivityControllerTest extends RestTestCase {

	/**
	 * Fake tasks by ID.
	 *
	 * @var array<int, TaskFacts>
	 */
	public static array $tasks = array();

	/**
	 * Task creator and assignee (Author).
	 *
	 * @var int
	 */
	private int $writer;

	public function set_up(): void {
		parent::set_up();
		self::boot_providers( array( ActivityServiceProvider::class, TeamsServiceProvider::class ) );

		$this->writer = self::factory()->user->create( array( 'role' => 'author' ) );
		self::$tasks  = array(
			41 => new TaskFacts(
				41,
				$this->writer,
				null,
				$this->writer,
				new StepAssignment( null, null, 'eorb_approver', false, true ),
				array( new StepAssignment( null, null, 'eorb_approver', false, true ) )
			),
		);

		$container = Plugin::instance()->container();
		$container->singleton(
			TaskLookup::class,
			static fn(): TaskLookup => new class() implements TaskLookup {
				public function find( int $id ): ?TaskFacts {
					return ActivityControllerTest::$tasks[ $id ] ?? null;
				}
			}
		);
		self::rebind_meta_caps( $container );

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();
	}

	public function tear_down(): void {
		$container = Plugin::instance()->container();
		$container->singleton( TaskLookup::class, static fn(): TaskLookup => new NullTaskLookup() );
		self::rebind_meta_caps( $container );
		parent::tear_down();
	}

	/**
	 * Add each provider once, and boot it again in every test (the test case resets hooks).
	 *
	 * @param string[] $classes Provider classes.
	 * @phpstan-param list<class-string<ServiceProvider>> $classes
	 */
	public static function boot_providers( array $classes ): void {
		foreach ( $classes as $class ) {
			$existing = null;
			foreach ( Plugin::instance()->providers() as $provider ) {
				if ( $provider instanceof $class ) {
					$existing = $provider;
				}
			}
			if ( null === $existing ) {
				Plugin::instance()->add_provider( new $class() );
			} else {
				$existing->boot();
			}
		}
	}

	/**
	 * Rebuild MetaCaps so it sees the current lookups.
	 *
	 * @param Container $container The plugin container.
	 */
	public static function rebind_meta_caps( Container $container ): void {
		$container->singleton(
			MetaCaps::class,
			static fn( Container $c ): MetaCaps => new MetaCaps(
				$c->get( TaskLookup::class ),
				$c->get( CampaignLookup::class ),
				$c->get( TeamMembership::class )
			)
		);
	}

	private function logger(): ActivityLogger {
		return Plugin::instance()->container()->get( ActivityLogger::class );
	}

	/**
	 * An approver reads a visible tasks history.
	 *
	 * @covers TC-CORE-008d
	 */
	public function test_an_approver_reads_a_visible_tasks_history(): void {
		$this->logger()->log( 'task.created', 'task', 41 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'eorb_approver' ) ) );

		$response = $this->call(
			'GET',
			'/activity',
			array(
				'object_type' => 'task',
				'object_id'   => 41,
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 1, $response->get_data() );
		$entry = $response->get_data()[0];
		$this->assertSame(
			array( 'id', 'action', 'label', 'actor', 'source', 'before', 'after', 'meta', 'created_at' ),
			array_keys( $entry )
		);
		$this->assertSame( 'task.created', $entry['action'] );
		$this->assertSame( 'Created the task', $entry['label'] );
		$this->assertMatchesRegularExpression( '/\+00:00$/', (string) $entry['created_at'] );
	}

	/**
	 * An author who isnt on the task gets the same 404 as for a task that doesn't exist (R300).
	 *
	 * @covers TC-CORE-008c
	 */
	public function test_an_author_who_isnt_on_the_task_is_refused(): void {
		$this->logger()->log( 'task.created', 'task', 41 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );

		$response = $this->call(
			'GET',
			'/activity',
			array(
				'object_type' => 'task',
				'object_id'   => 41,
			)
		);

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'eorb_not_found', $response->get_data()['code'] );

		$missing = $this->call(
			'GET',
			'/activity',
			array(
				'object_type' => 'task',
				'object_id'   => 999999,
			)
		);
		$this->assertSame( $missing->get_status(), $response->get_status() );
		$this->assertSame( $missing->get_data(), $response->get_data() );
	}

	/**
	 * Own tasks: the creator and assignee (an Author) reads the history.
	 *
	 * @covers TC-CORE-008c
	 */
	public function test_the_tasks_own_writer_reads_its_history(): void {
		$this->logger()->log( 'task.created', 'task', 41 );
		wp_set_current_user( $this->writer );

		$this->assertTrue( current_user_can( 'eorb_view_task_activity', 41 ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- meta capability mapped by ActivityAccess.
		$response = $this->call(
			'GET',
			'/activity',
			array(
				'object_type' => 'task',
				'object_id'   => 41,
			)
		);
		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * Signed out gets 401.
	 *
	 * @covers TC-CORE-008e
	 */
	public function test_signed_out_gets_401(): void {
		wp_set_current_user( 0 );

		$response = $this->call(
			'GET',
			'/activity',
			array(
				'object_type' => 'task',
				'object_id'   => 41,
			)
		);

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'rest_forbidden', $response->get_data()['code'] );
	}

	public function test_a_missing_object_is_404_and_missing_params_400(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$missing = $this->call(
			'GET',
			'/activity',
			array(
				'object_type' => 'task',
				'object_id'   => 999,
			)
		);
		$this->assertSame( 404, $missing->get_status() );
		$this->assertSame( 'eorb_not_found', $missing->get_data()['code'] );

		$this->assertSame( 400, $this->call( 'GET', '/activity' )->get_status() );
		$this->assertSame(
			400,
			$this->call(
				'GET',
				'/activity',
				array(
					'object_type' => 'workflow',
					'object_id'   => 1,
				)
			)->get_status()
		);
	}

	/**
	 * Back end of "the next 20 load": 25 entries, newest first, page 2 holds the oldest 5.
	 *
	 * @covers TC-CORE-008b
	 */
	public function test_entries_page_by_20_newest_first(): void {
		for ( $i = 1; $i <= 25; $i++ ) {
			$this->logger()->log( 'comment.created', 'comment', $i, array( 'task_id' => 41 ) );
		}
		wp_set_current_user( $this->writer );

		$first  = $this->call(
			'GET',
			'/activity',
			array(
				'object_type' => 'task',
				'object_id'   => 41,
			)
		);
		$second = $this->call(
			'GET',
			'/activity',
			array(
				'object_type' => 'task',
				'object_id'   => 41,
				'page'        => 2,
				'per_page'    => 20,
			)
		);

		$this->assertCount( 20, $first->get_data() );
		$this->assertCount( 5, $second->get_data() );
		$this->assertSame( '25', $first->get_headers()['X-WP-Total'] );
		$this->assertSame( '2', $first->get_headers()['X-WP-TotalPages'] );

		$ids = array_merge( wp_list_pluck( $first->get_data(), 'id' ), wp_list_pluck( $second->get_data(), 'id' ) );
		$this->assertSame( array_values( array_unique( $ids ) ), $ids, 'no duplicates' );
		$sorted = $ids;
		rsort( $sorted );
		$this->assertSame( $sorted, $ids, 'newest first' );
	}

	/**
	 * A system entry shows the system actor.
	 *
	 * @covers TC-CORE-007c
	 */
	public function test_a_system_entry_shows_the_system_actor(): void {
		wp_set_current_user( 0 );
		$this->logger()->log( 'step.started', 'run', 88, array( 'task_id' => 41 ) );
		wp_set_current_user( $this->writer );

		$entry = $this->call(
			'GET',
			'/activity',
			array(
				'object_type' => 'task',
				'object_id'   => 41,
			)
		)->get_data()[0];

		$this->assertSame( array( 'label' => 'System' ), $entry['actor'] );
	}

	/**
	 * An entry is stored with every field.
	 *
	 * @covers TC-CORE-007
	 */
	public function test_an_entry_is_stored_with_every_field(): void {
		global $wpdb;

		$actor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $actor );
		$id = $this->logger()->log(
			'task.rescheduled',
			'task',
			41,
			array(
				'before' => array( 'planned_at' => '2026-11-12T09:00:00Z' ),
				'after'  => array( 'planned_at' => '2026-11-14T09:00:00Z' ),
			)
		);

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $wpdb->prefix . 'eorb_activity', $id ), ARRAY_A );
		$this->assertSame( 'task', $row['object_type'] );
		$this->assertSame( '41', $row['object_id'] );
		$this->assertSame( '41', $row['task_id'] );
		$this->assertSame( (string) $actor, $row['actor_id'] );
		$this->assertSame( 'ui', $row['source'] );
		$this->assertSame( '{"planned_at":"2026-11-12T09:00:00Z"}', $row['before_value'] );
		$this->assertEqualsWithDelta( time(), strtotime( $row['created_at'] . ' UTC' ), 5 );
	}

	/**
	 * There is no route to change or delete entries.
	 *
	 * @covers TC-CORE-007d
	 */
	public function test_there_is_no_route_to_change_or_delete_entries(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = $this->logger()->log( 'task.created', 'task', 41 );

		foreach ( array( 'PATCH', 'PUT', 'DELETE', 'POST' ) as $method ) {
			foreach ( array( '/activity', '/activity/' . $id ) as $path ) {
				$response = rest_get_server()->dispatch( new WP_REST_Request( $method, '/editorialorbit/v1' . $path ) );
				$this->assertSame( 404, $response->get_status(), "$method $path" );
				$this->assertSame( 'rest_no_route', $response->get_data()['code'], "$method $path" );
			}
		}
		$this->assertSame( 404, $this->call( 'GET', '/activity/' . $id )->get_status() );
	}

	public function test_team_history_is_readable_with_view_plan(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$team = Plugin::instance()->container()->get( TeamService::class )->create( 'History team', '', array() );

		wp_set_current_user( $this->writer );
		$response = $this->call(
			'GET',
			'/activity',
			array(
				'object_type' => 'team',
				'object_id'   => $team->id,
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'team.created' ), wp_list_pluck( $response->get_data(), 'action' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame(
			403,
			$this->call(
				'GET',
				'/activity',
				array(
					'object_type' => 'team',
					'object_id'   => $team->id,
				)
			)->get_status()
		);
	}
}
