<?php
/**
 * ActivityLogger with a fake repository: entry fields, sources, the System actor and the filter rule.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Activity;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Activity\ActivityRepository;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * EO-CORE-007.
 */
final class ActivityLoggerTest extends TestCase {

	/**
	 * Fake storage.
	 *
	 * @var FakeActivityRepository
	 */
	private FakeActivityRepository $repository;

	protected function set_up(): void {
		parent::set_up();

		$this->repository = new FakeActivityRepository();

		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\when( 'rest_get_authenticated_app_password' )->justReturn( null );
		Functions\when( 'esc_html' )->returnArg();
	}

	/**
	 * An entry has object action actor utc time and before after.
	 *
	 * @covers TC-CORE-007
	 */
	public function test_an_entry_has_object_action_actor_utc_time_and_before_after(): void {
		$id = ( new ActivityLogger( $this->repository ) )->log(
			'task.status_changed',
			'task',
			41,
			array(
				'before' => array( 'status' => 'draft' ),
				'after'  => array( 'status' => 'in-review' ),
			)
		);

		$this->assertSame( 1, $id );
		$row = $this->repository->rows[0];
		$this->assertSame( 'task', $row['object_type'] );
		$this->assertSame( 41, $row['object_id'] );
		$this->assertSame( 41, $row['task_id'], 'a task entry carries its own task_id' );
		$this->assertSame( 'task.status_changed', $row['action'] );
		$this->assertSame( 7, $row['actor_id'] );
		$this->assertSame( '{"status":"draft"}', $row['before_value'] );
		$this->assertSame( '{"status":"in-review"}', $row['after_value'] );
		$this->assertNull( $row['meta'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $row['created_at'] );
	}

	/**
	 * Stored in UTC whatever the site time zone (the History view converts for display).
	 *
	 * @covers TC-CORE-SEC-03
	 */
	public function test_created_at_is_utc(): void {
		$previous = date_default_timezone_get();
		date_default_timezone_set( 'Asia/Dhaka' ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- proving the clock ignores the PHP time zone.

		try {
			( new ActivityLogger( $this->repository ) )->log( 'team.created', 'team', 3 );
		} finally {
			date_default_timezone_set( $previous ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- restore.
		}

		$stored = strtotime( $this->repository->rows[0]['created_at'] . ' UTC' );
		$this->assertEqualsWithDelta( time(), $stored, 5 );
	}

	/**
	 * Source is detected or given.
	 * (TC-CORE-007b is covered by Integration\Core\Activity\ActivitySourceTest.)
	 */
	public function test_source_is_detected_or_given(): void {
		$logger = new ActivityLogger( $this->repository );

		$logger->log( 'team.updated', 'team', 3 );
		$logger->log( 'import.started', 'import', 9, array( 'source' => 'import' ) );
		$logger->log( 'team.updated', 'team', 3, array( 'source' => 'not-a-source' ) );

		$this->assertSame( 'ui', $this->repository->rows[0]['source'] );
		$this->assertSame( 'import', $this->repository->rows[1]['source'] );
		$this->assertSame( 'ui', $this->repository->rows[2]['source'], 'unknown sources fall back to detection' );
	}

	/**
	 * Cron is detected.
	 * (TC-CORE-007b is covered by Integration\Core\Activity\ActivitySourceTest.)
	 */
	public function test_cron_is_detected(): void {
		Functions\when( 'wp_doing_cron' )->justReturn( true );

		$this->assertSame( 'cron', ActivityLogger::detect_source() );
	}

	/**
	 * A system action has actor zero.
	 *
	 * @covers TC-CORE-007c
	 */
	public function test_a_system_action_has_actor_zero(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 0 );

		( new ActivityLogger( $this->repository ) )->log( 'step.started', 'run', 5, array( 'task_id' => 41 ) );

		$this->assertSame( 0, $this->repository->rows[0]['actor_id'] );
		$this->assertSame( 41, $this->repository->rows[0]['task_id'] );
	}

	/**
	 * The filter cannot drop a transition.
	 *
	 * @covers TC-CORE-007f
	 */
	public function test_the_filter_cannot_drop_a_transition(): void {
		Filters\expectApplied( 'eorb_activity_entry' )->once()->andReturn( false );

		$id = ( new ActivityLogger( $this->repository ) )->log( 'task.status_changed', 'task', 41 );

		$this->assertSame( 1, $id );
		$this->assertCount( 1, $this->repository->rows );
	}

	/**
	 * The filter can drop noise and cannot rewrite the action.
	 *
	 * @covers TC-CORE-007f
	 */
	public function test_the_filter_can_drop_noise_and_cannot_rewrite_the_action(): void {
		Filters\expectApplied( 'eorb_activity_entry' )->twice()->andReturn(
			false,
			array(
				'action'      => 'task.deleted',
				'actor_label' => 'Lumen bot',
			)
		);

		$logger = new ActivityLogger( $this->repository );

		$this->assertSame( 0, $logger->log( 'task.watched', 'task', 41 ) );
		$this->assertSame( array(), $this->repository->rows );

		$logger->log( 'task.watched', 'task', 41 );
		$this->assertSame( 'task.watched', $this->repository->rows[0]['action'] );
		$this->assertSame( 'Lumen bot', $this->repository->rows[0]['actor_label'] );
	}

	public function test_logged_action_fires_after_the_write(): void {
		Actions\expectDone( 'eorb_activity_logged' )->once()->with( 1, \Mockery::type( 'array' ) );

		( new ActivityLogger( $this->repository ) )->log( 'team.deleted', 'team', 3 );

		$this->assertCount( 1, $this->repository->rows );
	}

	public function test_a_repeated_source_event_is_written_once(): void {
		$logger = new ActivityLogger( $this->repository );

		$first  = $logger->log( 'hub.received', 'site', 2, array( 'source_event_id' => 'evt-1' ) );
		$second = $logger->log( 'hub.received', 'site', 2, array( 'source_event_id' => 'evt-1' ) );

		$this->assertSame( $first, $second );
		$this->assertCount( 1, $this->repository->rows );
	}

	public function test_invalid_action_names_are_refused(): void {
		Functions\expect( '_doing_it_wrong' )->once();

		$this->assertSame( 0, ( new ActivityLogger( $this->repository ) )->log( 'Not An Action', 'task', 1 ) );
		$this->assertSame( array(), $this->repository->rows );
	}

	public function test_transitions_are_the_status_and_workflow_actions(): void {
		$this->assertTrue( ActivityLogger::is_transition( 'step.approved' ) );
		$this->assertTrue( ActivityLogger::is_transition( 'gate.overridden' ) );
		$this->assertTrue( ActivityLogger::is_transition( 'task.status_changed' ) );
		$this->assertFalse( ActivityLogger::is_transition( 'task.watched' ) );
		$this->assertFalse( ActivityLogger::is_transition( 'team.created' ) );
	}
}

/**
 * Keeps rows in memory.
 */
final class FakeActivityRepository extends ActivityRepository {

	/**
	 * Inserted rows.
	 *
	 * @var list<array<string, string|int|null>>
	 */
	public array $rows = array();

	public function __construct() {
		// No database.
	}

	public function insert( array $row ): int {
		$this->rows[] = $row;

		return count( $this->rows );
	}

	public function find_id_by_source_event( string $source_event_id ): ?int {
		foreach ( $this->rows as $index => $row ) {
			if ( ( $row['source_event_id'] ?? null ) === $source_event_id ) {
				return $index + 1;
			}
		}

		return null;
	}
}
