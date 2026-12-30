<?php
/**
 * The one-off move of task field values from `eorb_field_values` to post meta (EO-SET-019,
 * R893): queued by schema version 4, run in batches on Action Scheduler.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Fields;

use EditorialOrbit\Core\Jobs\JobScheduler;

defined( 'ABSPATH' ) || exit;

/**
 * Each batch takes the next rows (by ID) of tasks that have a linked post and moves them
 * with FieldValues::move_one(): written to the post's custom field and the row removed, or
 * kept when the post already has a different value. A cursor (`after_id`) makes it end even
 * with kept rows, and running it again is harmless (a moved row is gone; a kept row is
 * checked again and kept again). Progress is in the `eorb_field_values_move` option, shown on
 * Settings › Fields & labels and in Site Health.
 */
class FieldValueMover {

	/**
	 * Job name (jobs.md §2).
	 */
	public const HOOK = 'eorb_field_values_move';

	/**
	 * Progress option.
	 */
	public const OPTION = 'eorb_field_values_move';

	/**
	 * Rows per batch.
	 */
	public const BATCH = 200;

	/**
	 * Seconds without a batch after which a queued or running move counts as stalled.
	 */
	public const STALE_SECONDS = 120;

	/**
	 * Build the mover.
	 *
	 * @param FieldValueRepository $rows   Stored rows.
	 * @param FieldValues          $values Moves one row.
	 * @param JobScheduler         $jobs   Action Scheduler.
	 */
	public function __construct( private FieldValueRepository $rows, private FieldValues $values, private JobScheduler $jobs ) {}

	/**
	 * Queue the move (schema version 4). Idempotent: a finished move is not started again
	 * (values it kept stay reported) and a running one keeps its progress.
	 *
	 * @param FieldValueRepository $rows Stored rows.
	 * @param JobScheduler         $jobs Action Scheduler.
	 */
	public static function queue( FieldValueRepository $rows, JobScheduler $jobs ): void {
		$status = self::status_option();
		if ( 'done' === $status['state'] ) {
			return;
		}
		if ( in_array( $status['state'], array( 'queued', 'running' ), true ) ) {
			// The next batch has its own payload, so ask for the hook: never two chains at once.
			if ( ! $jobs->has_pending( self::HOOK ) && ! $jobs->has_running( self::HOOK ) ) {
				$jobs->enqueue_async( self::HOOK, array(), 'core' );
			}
			return;
		}

		$total = $rows->count_linked_task_rows();

		self::save(
			array(
				'state'       => 0 === $total ? 'done' : 'queued',
				'total'       => $total,
				'moved'       => 0,
				'kept'        => 0,
				'after_id'    => 0,
				'started_at'  => gmdate( 'Y-m-d H:i:s' ),
				'finished_at' => 0 === $total ? gmdate( 'Y-m-d H:i:s' ) : null,
			)
		);
		if ( $total > 0 ) {
			$jobs->enqueue_async( self::HOOK, array(), 'core' );
		}
	}

	/**
	 * Run one batch; queue the next while rows are left.
	 *
	 * @param mixed $payload Job argument (unused).
	 */
	public function run( $payload = array() ): void {
		unset( $payload );
		$status = self::status_option();
		if ( 'done' === $status['state'] && 0 === $this->rows->count_linked_task_rows( $status['after_id'] ) ) {
			return;
		}

		$batch = $this->rows->linked_task_rows( $status['after_id'], self::BATCH );
		foreach ( $batch as $row ) {
			$result = $this->values->move_one( $row['field_id'], $row['task_id'], $row['post_id'], $row['value'] );
			if ( 'moved' === $result ) {
				++$status['moved'];
			} elseif ( 'kept' === $result ) {
				++$status['kept'];
			}
			$status['after_id'] = $row['id'];
			$this->values->forget( 'task', $row['task_id'] );
		}

		$more            = count( $batch ) >= self::BATCH;
		$status['state'] = $more ? 'running' : 'done';
		if ( ! $more ) {
			$status['finished_at'] = gmdate( 'Y-m-d H:i:s' );
		}
		self::save( $status );

		if ( $more ) {
			$this->jobs->schedule_single( time() + 5, self::HOOK, array( 'after_id' => $status['after_id'] ), 'core', false );
		}
	}

	/**
	 * `admin_init`: queue the move again when its chain of batches broke (a batch failed or
	 * its action was lost), so it never stays "running" for good. Free while the move is done
	 * or never started (the option is autoloaded only while the move is active) and while
	 * batches keep coming; otherwise one or two indexed Action Scheduler queries.
	 */
	public function resume(): void {
		$all = wp_load_alloptions();
		if ( ! isset( $all[ self::OPTION ] ) ) {
			return;
		}

		$status = self::status_option();
		if ( ! in_array( $status['state'], array( 'queued', 'running' ), true ) || $status['touched_at'] > time() - self::STALE_SECONDS ) {
			return;
		}
		if ( $this->jobs->has_pending( self::HOOK ) || $this->jobs->has_running( self::HOOK ) ) {
			return;
		}

		$this->jobs->enqueue_async( self::HOOK, array( 'after_id' => $status['after_id'] ), 'core' );
		self::save( $status );
	}

	/**
	 * Progress: `{state: none|queued|running|done, total, moved, kept, left, started_at, finished_at}`.
	 *
	 * @return array<string, mixed>
	 */
	public function status(): array {
		$status         = self::status_option();
		$status['left'] = 'done' === $status['state'] || 'none' === $status['state'] ? 0 : $this->rows->count_linked_task_rows( $status['after_id'] );

		return $status;
	}

	/**
	 * Store the progress, stamped now. Autoloaded only while the move is active, so resume()
	 * reads it for free then and a finished move costs nothing on later requests.
	 *
	 * @param array<string, mixed> $status Progress.
	 */
	private static function save( array $status ): void {
		$status['touched_at'] = time();
		update_option( self::OPTION, $status, 'done' !== $status['state'] );
	}

	/**
	 * The stored progress, with defaults.
	 *
	 * @return array{state: string, total: int, moved: int, kept: int, after_id: int, started_at: string|null, finished_at: string|null, touched_at: int}
	 */
	private static function status_option(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		return array(
			'state'       => in_array( $stored['state'] ?? null, array( 'queued', 'running', 'done' ), true ) ? (string) $stored['state'] : 'none',
			'total'       => (int) ( $stored['total'] ?? 0 ),
			'moved'       => (int) ( $stored['moved'] ?? 0 ),
			'kept'        => (int) ( $stored['kept'] ?? 0 ),
			'after_id'    => (int) ( $stored['after_id'] ?? 0 ),
			'started_at'  => is_string( $stored['started_at'] ?? null ) ? $stored['started_at'] : null,
			'finished_at' => is_string( $stored['finished_at'] ?? null ) ? $stored['finished_at'] : null,
			'touched_at'  => (int) ( $stored['touched_at'] ?? 0 ),
		);
	}
}
