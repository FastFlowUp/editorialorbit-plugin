<?php
/**
 * `wp editorialorbit tasks backfill`: the batch loop (R230).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\Plan\Tasks;

use Brain\Monkey\Functions;
use EditorialOrbit\Modules\Plan\Tasks\Cli\TasksCommand;
use EditorialOrbit\Modules\Plan\Tasks\TaskBackfill;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * Batches run from the last post ID of the one before, until a batch comes back short.
 */
final class TasksCommandTest extends TestCase {

	/**
	 * Three batches of 2, 2 and 1 posts: totals add up and the cursor moves on.
	 *
	 * @covers TC-WF-018h
	 */
	public function test_batches_run_until_a_short_one(): void {
		Functions\expect( 'wp_cache_flush_runtime' )->times( 3 );
		$cursors  = array();
		$results  = array(
			array(
				'posts'   => 2,
				'created' => 2,
				'skipped' => 0,
				'last_id' => 10,
			),
			array(
				'posts'   => 2,
				'created' => 1,
				'skipped' => 1,
				'last_id' => 14,
			),
			array(
				'posts'   => 1,
				'created' => 1,
				'skipped' => 0,
				'last_id' => 20,
			),
		);
		$backfill = $this->createMock( TaskBackfill::class );
		$backfill->expects( $this->exactly( 3 ) )->method( 'run_batch' )->willReturnCallback(
			function ( array $types, int $after_id, int $limit ) use ( &$cursors, &$results ): array {
				$this->assertSame( array( 'post' ), $types );
				$this->assertSame( 2, $limit );
				$cursors[] = $after_id;

				return (array) array_shift( $results );
			}
		);

		$totals = TasksCommand::run( $backfill, array( 'post' ), 2 );

		$this->assertSame(
			array(
				'created' => 4,
				'skipped' => 1,
				'batches' => 3,
			),
			$totals
		);
		$this->assertSame( array( 0, 10, 14 ), $cursors );
	}

	/**
	 * Nothing to do: no batch is counted.
	 *
	 * @covers TC-WF-018h
	 */
	public function test_no_posts_no_batches(): void {
		$backfill = $this->createMock( TaskBackfill::class );
		$backfill->expects( $this->once() )->method( 'run_batch' )->willReturn(
			array(
				'posts'   => 0,
				'created' => 0,
				'skipped' => 0,
				'last_id' => 0,
			)
		);

		$this->assertSame(
			array(
				'created' => 0,
				'skipped' => 0,
				'batches' => 0,
			),
			TasksCommand::run( $backfill, array( 'post' ), 100 )
		);
	}
}
