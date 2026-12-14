<?php
/**
 * `eorb_content_sync_retry` (M1-T86, EO-WF-028).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\Workflows\Editor;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Editor\Content;
use EditorialOrbit\Modules\Workflows\Editor\ContentService;
use EditorialOrbit\Modules\Workflows\Editor\Jobs\ContentSyncRetryJob;
use EditorialOrbit\Tests\Unit\TestCase;
use RuntimeException;

/**
 * Retries after 2 min, 10 min and 1 h, one pending retry per task (unique = false plus
 * unschedule_matching), cancelled by a good sync; exits when synced or detached.
 *
 * @covers TC-WF-028d
 */
final class ContentSyncRetryJobTest extends TestCase {

	/**
	 * Scheduled retries: [timestamp, payload, unique].
	 *
	 * @var list<array{0: int, 1: array<string, mixed>, 2: bool}>
	 */
	private array $scheduled = array();

	/**
	 * Cancelled filters.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $cancelled = array();

	/**
	 * Content returned by the service.
	 *
	 * @var Content|null
	 */
	private ?Content $content = null;

	/**
	 * What resync() does.
	 *
	 * @var callable|null
	 */
	private $resync = null;

	/**
	 * The job with recording fakes.
	 */
	private function job(): ContentSyncRetryJob {
		$scheduler = $this->createMock( JobScheduler::class );
		$scheduler->method( 'schedule_single' )->willReturnCallback(
			function ( int $timestamp, string $hook, array $payload, string $module, bool $unique ): void {
				$this->assertSame( ContentSyncRetryJob::HOOK, $hook );
				$this->assertSame( 'workflows', $module );
				$this->scheduled[] = array( $timestamp, $payload, $unique );
			}
		);
		$scheduler->method( 'unschedule_matching' )->willReturnCallback(
			function ( string $hook, array $filter ): int {
				$this->assertSame( ContentSyncRetryJob::HOOK, $hook );
				$this->cancelled[] = $filter;
				return 1;
			}
		);

		$service = $this->createMock( ContentService::class );
		$service->method( 'find' )->willReturnCallback( fn(): ?Content => $this->content );
		$service->method( 'resync' )->willReturnCallback(
			function () {
				return ( $this->resync )();
			}
		);

		$tasks = $this->createMock( TaskRepository::class );
		$tasks->method( 'get' )->willReturn(
			Task::from_row(
				array(
					'id'      => 7,
					'post_id' => 70,
					'title'   => 'T',
				)
			)
		);

		return new ContentSyncRetryJob( $service, $tasks, $scheduler );
	}

	/**
	 * A content row.
	 *
	 * @param string      $state    Sync state.
	 * @param string|null $detached Detached at.
	 */
	private static function content( string $state, ?string $detached = null ): Content {
		return Content::from_row(
			array(
				'id'          => 3,
				'task_id'     => 7,
				'sync_state'  => $state,
				'detached_at' => $detached,
			)
		);
	}

	/**
	 * A sync result.
	 *
	 * @param string $state Sync state.
	 * @return array<string, mixed>
	 */
	private static function result( string $state ): array {
		return array(
			'sync_state' => $state,
			'synced_at'  => null,
			'written'    => false,
			'warnings'   => array(),
			'error'      => 'x',
		);
	}

	public function test_a_failed_save_queues_the_first_retry_in_two_minutes(): void {
		$before = time();
		$this->job()->sync_failed( self::content( Content::SYNC_ERROR ) );

		$this->assertSame( array( array( 'task_id' => 7 ) ), $this->cancelled, 'The pending retry of the task is replaced.' );
		$this->assertCount( 1, $this->scheduled );
		$this->assertSame(
			array(
				'task_id' => 7,
				'attempt' => 1,
			),
			$this->scheduled[0][1]
		);
		$this->assertFalse( $this->scheduled[0][2], 'Per-task jobs are not unique per hook.' );
		$this->assertGreaterThanOrEqual( $before + 120, $this->scheduled[0][0] );
		$this->assertLessThanOrEqual( time() + 120, $this->scheduled[0][0] );
	}

	public function test_failed_retries_back_off_then_stop_after_the_third(): void {
		$job           = $this->job();
		$this->content = self::content( Content::SYNC_ERROR );
		$this->resync  = function () use ( $job ): array {
			$job->sync_failed( self::content( Content::SYNC_ERROR ) ); // ContentSync fires the action.
			return self::result( Content::SYNC_ERROR );
		};

		$delays = array();
		foreach ( array( 1, 2, 3 ) as $attempt ) {
			$this->scheduled = array();
			$before          = time();
			$this->assertSame(
				ContentSyncRetryJob::FAILED,
				$job->run(
					array(
						'task_id' => 7,
						'attempt' => $attempt,
					)
				)
			);
			if ( 3 === $attempt ) {
				$this->assertSame( array(), $this->scheduled, 'No retry after the third.' );
				continue;
			}
			$this->assertSame( $attempt + 1, $this->scheduled[0][1]['attempt'] );
			$delays[] = $this->scheduled[0][0] - $before;
		}

		$this->assertEqualsWithDelta( 600, $delays[0], 2 );
		$this->assertEqualsWithDelta( 3600, $delays[1], 2 );
	}

	public function test_a_good_retry_returns_synced(): void {
		$this->content = self::content( Content::SYNC_ERROR );
		$this->resync  = static fn(): array => self::result( Content::SYNC_OK );

		$this->assertSame(
			ContentSyncRetryJob::SYNCED,
			$this->job()->run(
				array(
					'task_id' => 7,
					'attempt' => 1,
				)
			)
		);
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_exits_when_synced_detached_or_missing(): void {
		$this->resync = function (): array {
			$this->fail( 'Nothing should be written.' );
		};

		$this->content = self::content( Content::SYNC_OK );
		$this->assertSame( ContentSyncRetryJob::SKIPPED, $this->job()->run( array( 'task_id' => 7 ) ) );

		$this->content = self::content( Content::SYNC_ERROR, '2026-12-01 10:00:00' );
		$this->assertSame( ContentSyncRetryJob::SKIPPED, $this->job()->run( array( 'task_id' => 7 ) ) );

		$this->content = null;
		$this->assertSame( ContentSyncRetryJob::SKIPPED, $this->job()->run( array( 'task_id' => 7 ) ) );
	}

	public function test_detached_while_running_is_skipped_and_an_exception_queues_the_next(): void {
		$this->content = self::content( Content::SYNC_ERROR );

		$this->resync = static function (): array {
			throw new RestError( 'eorb_detached', 'Detached.', 409 );
		};
		$this->assertSame(
			ContentSyncRetryJob::SKIPPED,
			$this->job()->run(
				array(
					'task_id' => 7,
					'attempt' => 1,
				)
			)
		);
		$this->assertSame( array(), $this->scheduled );

		$this->resync = static function (): array {
			throw new RuntimeException( 'Database went away.' );
		};
		$this->assertSame(
			ContentSyncRetryJob::FAILED,
			$this->job()->run(
				array(
					'task_id' => 7,
					'attempt' => 1,
				)
			)
		);
		$this->assertSame( 2, $this->scheduled[0][1]['attempt'] );
	}

	public function test_a_good_sync_cancels_the_pending_retry_only_after_an_error(): void {
		$job = $this->job();

		$job->synced( self::content( Content::SYNC_PENDING ) );
		$this->assertSame( array(), $this->cancelled );

		$job->synced( self::content( Content::SYNC_ERROR ) );
		$this->assertSame( array( array( 'task_id' => 7 ) ), $this->cancelled );
	}
}
