<?php
/**
 * `eorb_empty_tasks_cleanup`: the cut-off and the check before each delete (R231).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\Plan\Tasks;

use Brain\Monkey\Functions;
use EditorialOrbit\Modules\Plan\Tasks\Jobs\EmptyTasksCleanupJob;
use EditorialOrbit\Modules\Plan\Tasks\TaskMaintenanceRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Tests\Unit\TestCase;
use WP_Post;

/**
 * Tasks created more than 7 days ago are looked at; each is checked again (task and post)
 * right before it goes; the task is deleted before its post.
 */
final class EmptyTasksCleanupJobTest extends TestCase {

	private const NOW = 1764979200; // 2025-12-06 00:00:00 UTC.

	protected function set_up(): void {
		parent::set_up();
		defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress core constant.
		if ( ! class_exists( WP_Post::class ) ) {
			require_once dirname( __DIR__, 2 ) . '/Workflows/Fixtures/WpPost.php';
		}
		Functions\when( 'clean_post_cache' )->justReturn( null );
	}

	/**
	 * Task 1 still empty → deleted with its draft; task 2 touched since the list was read →
	 * kept; task 3's post got text → kept. The next batch finds nothing deleted and stops.
	 *
	 * @covers TC-WF-018k
	 */
	public function test_each_task_is_checked_again_before_it_goes(): void {
		$cutoff  = gmdate( 'Y-m-d H:i:s', self::NOW - 7 * 86400 );
		$deleted = array();
		$order   = array();

		$repository = $this->createMock( TaskMaintenanceRepository::class );
		$repository->method( 'empty_add_new_tasks' )->willReturnCallback(
			function ( string $before, int $limit, ?int $task_id = null ) use ( $cutoff ): array {
				$this->assertSame( $cutoff, $before );
				if ( null === $task_id ) {
					static $calls = 0;
					++$calls;
					return 1 === $calls ? array(
						array(
							'task_id' => 1,
							'post_id' => 11,
						),
						array(
							'task_id' => 2,
							'post_id' => 12,
						),
						array(
							'task_id' => 3,
							'post_id' => 13,
						),
					) : array(
						array(
							'task_id' => 2,
							'post_id' => 12,
						),
					);
				}
				$this->assertSame( 1, $limit );

				return 2 === $task_id ? array() : array(
					array(
						'task_id' => $task_id,
						'post_id' => $task_id + 10,
					),
				);
			}
		);
		$repository->method( 'delete_task' )->willReturnCallback(
			function ( int $task_id ) use ( &$deleted, &$order ): void {
				$deleted[] = $task_id;
				$order[]   = 'task ' . $task_id;
			}
		);

		Functions\when( 'get_post' )->alias(
			static fn( int $id ): WP_Post => new WP_Post(
				(object) array(
					'ID'           => $id,
					'post_status'  => 'draft',
					'post_title'   => '',
					'post_content' => 13 === $id ? 'Notes.' : '',
					'post_excerpt' => '',
				)
			)
		);
		Functions\expect( 'wp_delete_post' )->once()->with( 11, true )->andReturnUsing(
			static function () use ( &$order ): bool {
				$order[] = 'post 11';
				return true;
			}
		);

		$job = new EmptyTasksCleanupJob( $repository, $this->createMock( TaskRepository::class ) );

		$this->assertSame( 1, $job->run( array(), self::NOW ) );
		$this->assertSame( array( 1 ), $deleted );
		$this->assertSame( array( 'task 1', 'post 11' ), $order, 'The task goes first, so the post unlinks nothing.' );
	}

	/**
	 * The job's schedule: daily at 03:10, in the Workflows group, after 7 days.
	 *
	 * @covers TC-WF-018k
	 */
	public function test_schedule_constants(): void {
		$this->assertSame( 'eorb_empty_tasks_cleanup', EmptyTasksCleanupJob::HOOK );
		$this->assertSame( '03:10', EmptyTasksCleanupJob::TIME );
		$this->assertSame( 'workflows', EmptyTasksCleanupJob::MODULE );
		$this->assertSame( 7, EmptyTasksCleanupJob::DAYS );
	}
}
