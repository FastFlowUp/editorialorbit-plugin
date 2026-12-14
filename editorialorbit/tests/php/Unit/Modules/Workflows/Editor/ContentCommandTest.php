<?php
/**
 * `wp editorialorbit content sync` (M1-T86, EO-WF-028), with a stand-in for WP-CLI.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\Workflows\Editor;

use Brain\Monkey\Functions;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Editor\Cli\ContentCommand;
use EditorialOrbit\Modules\Workflows\Editor\Content;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;
use EditorialOrbit\Modules\Workflows\Editor\ContentService;
use EditorialOrbit\Modules\Workflows\Editor\DetachService;
use EditorialOrbit\Tests\Unit\TestCase;
use RuntimeException;
use WP_CLI;

require_once dirname( __DIR__, 3 ) . '/Core/Cli/Fixtures/wp-cli.php';

/**
 * `--task` or `--all-errors`; one failure doesn't stop the rest, and the command fails at the end.
 * `content detach <task> --reason=…` moves a post to WordPress through DetachService (M1-T90).
 *
 * @covers TC-WF-028d
 * @covers TC-WF-031f
 */
final class ContentCommandTest extends TestCase {

	/**
	 * Task IDs resynced.
	 *
	 * @var list<int>
	 */
	private array $synced = array();

	protected function set_up(): void {
		parent::set_up();
		WP_CLI::$lines = array();
		Functions\when( 'WP_CLI\Utils\format_items' )->justReturn( null );
	}

	/**
	 * The command over tasks 1 (syncs), 2 (fails), 3 (detached) and 4 (no post).
	 *
	 * @param DetachService|null $detach The detach service.
	 */
	private function command( ?DetachService $detach = null ): ContentCommand {
		$service = $this->createMock( ContentService::class );
		$service->method( 'resync' )->willReturnCallback(
			function ( Task $task ): array {
				$this->synced[] = $task->id;
				if ( 3 === $task->id ) {
					throw new RestError( 'eorb_detached', 'Detached.', 409 );
				}
				return array(
					'sync_state' => 2 === $task->id ? Content::SYNC_ERROR : Content::SYNC_OK,
					'synced_at'  => null,
					'written'    => true,
					'warnings'   => array(),
					'error'      => 2 === $task->id ? 'Broken.' : null,
				);
			}
		);

		$contents = $this->createMock( ContentRepository::class );
		$contents->method( 'task_ids_in_sync_state' )->with( 'error' )->willReturn( array( 2, 3 ) );

		$tasks = $this->createMock( TaskRepository::class );
		$tasks->method( 'get' )->willReturnCallback(
			static fn( int $id ): Task => Task::from_row(
				array(
					'id'      => $id,
					'post_id' => 4 === $id ? null : $id * 10,
					'title'   => 'T',
				)
			)
		);

		return new ContentCommand( $service, $contents, $tasks, null === $detach ? null : static fn(): DetachService => $detach );
	}

	public function test_one_task_syncs(): void {
		$this->command()->sync( array(), array( 'task' => '1' ) );

		$this->assertSame( array( 1 ), $this->synced );
		$this->assertSame( 'success: Synced 1.', end( WP_CLI::$lines ) );
	}

	public function test_all_errors_keeps_going_and_fails_at_the_end(): void {
		try {
			$this->command()->sync( array(), array( 'all-errors' => true ) );
			$this->fail( 'Expected an error.' );
		} catch ( RuntimeException $error ) {
			$this->assertSame( '2 of 2 could not be synced.', $error->getMessage() );
		}

		$this->assertSame( array( 2, 3 ), $this->synced );
	}

	public function test_rows_name_the_reason(): void {
		$rows = $this->command()->sync_tasks( array( 1, 2, 3, 4 ) );

		$this->assertSame( array( 'ok', 'error', 'eorb_detached', 'no_post' ), array_column( $rows, 'sync_state' ) );
		$this->assertSame( 'Broken.', $rows[1]['message'] );
		$this->assertSame( array( 1, 2, 3 ), $this->synced, 'A task without a post is not synced.' );
	}

	public function test_detach_moves_the_post_with_the_reason(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		$detach = $this->createMock( DetachService::class );
		$detach->expects( $this->once() )
			->method( 'detach' )
			->with( $this->callback( static fn( Task $task ): bool => 5 === $task->id ), 'Needs a custom layout.', 7 )
			->willReturn( array() );

		$this->command( $detach )->detach( array( '5' ), array( 'reason' => 'Needs a custom layout.' ) );

		$this->assertSame( 'success: Task 5\'s post is edited in WordPress now.', end( WP_CLI::$lines ) );
	}

	public function test_detach_fails_with_the_refusal(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		$detach = $this->createMock( DetachService::class );
		$detach->method( 'detach' )->willThrowException( new RestError( 'eorb_reason_required', 'Add a reason of 10 to 5,000 characters.', 400 ) );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Add a reason of 10 to 5,000 characters.' );
		$this->command( $detach )->detach( array( '5' ), array( 'reason' => 'Short' ) );
	}

	public function test_needs_exactly_one_of_task_or_all_errors(): void {
		$this->expectException( RuntimeException::class );
		$this->command()->sync( array(), array() );
	}
}
