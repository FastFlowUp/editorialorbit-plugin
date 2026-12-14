<?php
/**
 * A self-chaining batch with a progress state option (bulk offload, copy back).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Storage\Jobs;

use EditorialOrbit\Core\Jobs\JobScheduler;

defined( 'ABSPATH' ) || exit;

/**
 * State `{state: idle|running|paused|done, after_id, done, failed, total, started_at, eta}`.
 * Pause stops after the current batch; resume continues from `after_id`, so nothing is
 * processed twice (EO-STO-006, EO-STO-009).
 */
abstract class BatchJob {

	public const MODULE = 'storage';
	public const BATCH  = 25;

	/**
	 * Build it.
	 *
	 * @param JobScheduler $jobs Jobs.
	 */
	public function __construct( protected JobScheduler $jobs ) {}

	/**
	 * Job hook.
	 */
	abstract protected function hook(): string;

	/**
	 * State option name.
	 */
	abstract protected function option(): string;

	/**
	 * IDs to process after a cursor.
	 *
	 * @param int $after_id Cursor.
	 * @param int $limit    Batch size.
	 * @return list<int>
	 */
	abstract protected function candidates( int $after_id, int $limit ): array;

	/**
	 * How many are left in total.
	 */
	abstract protected function remaining_total(): int;

	/**
	 * Process one ID; true when it worked.
	 *
	 * @param int $id ID.
	 */
	abstract protected function process( int $id ): bool;

	/**
	 * Called when the run finishes.
	 *
	 * @param array<string, mixed> $state Final state.
	 */
	protected function finished( array $state ): void {
		unset( $state );
	}

	/**
	 * Current state with progress numbers.
	 *
	 * @return array{state: string, done: int, remaining: int, failed: int, eta_seconds: int|null, after_id: int}
	 */
	public function status(): array {
		$state     = $this->read();
		$remaining = in_array( $state['state'], array( 'running', 'paused' ), true ) ? max( 0, (int) $state['total'] - (int) $state['done'] - (int) $state['failed'] ) : 0;
		$elapsed   = max( 1, time() - (int) $state['started_at'] );
		$eta       = 'running' === $state['state'] && (int) $state['done'] > 0 ? (int) round( $elapsed / (int) $state['done'] * $remaining ) : null;

		return array(
			'state'       => (string) $state['state'],
			'done'        => (int) $state['done'],
			'remaining'   => $remaining,
			'failed'      => (int) $state['failed'],
			'eta_seconds' => $eta,
			'after_id'    => (int) $state['after_id'],
		);
	}

	/**
	 * Start, pause, resume or cancel.
	 *
	 * @param string $action `start`, `pause`, `resume`, `cancel`.
	 * @return array<string, mixed> The status.
	 */
	public function act( string $action ): array {
		$state = $this->read();
		switch ( $action ) {
			case 'start':
				if ( 'running' !== $state['state'] ) {
					$this->begin( array() );
				}
				break;
			case 'pause':
				if ( 'running' === $state['state'] ) {
					$this->write( array( 'state' => 'paused' ) );
				}
				break;
			case 'resume':
				if ( 'paused' === $state['state'] ) {
					$this->write( array( 'state' => 'running' ) );
					$this->enqueue( (int) $state['after_id'] );
				}
				break;
			case 'cancel':
				$this->write( array( 'state' => 'idle' ) );
				$this->jobs->unschedule_matching( $this->hook(), array(), self::MODULE );
				break;
		}

		return $this->status();
	}

	/**
	 * Start a fresh run.
	 *
	 * @param array<string, mixed> $extra Extra state keys.
	 */
	protected function begin( array $extra ): void {
		update_option(
			$this->option(),
			array(
				'state'      => 'running',
				'after_id'   => 0,
				'done'       => 0,
				'failed'     => 0,
				'total'      => $this->remaining_total(),
				'started_at' => time(),
			) + $extra,
			false
		);
		$this->enqueue( 0 );
	}

	/**
	 * Run one batch, then chain while running.
	 *
	 * @param mixed $payload `{after_id, batch}`.
	 */
	public function run( $payload ): void {
		$state = $this->read();
		if ( 'running' !== $state['state'] ) {
			return;
		}

		$batch = is_array( $payload ) && isset( $payload['batch'] ) ? max( 1, min( 500, (int) $payload['batch'] ) ) : self::BATCH;
		$after = is_array( $payload ) && isset( $payload['after_id'] ) ? (int) $payload['after_id'] : (int) $state['after_id'];
		$ids   = $this->candidates( $after, $batch );

		$done   = 0;
		$failed = 0;
		foreach ( $ids as $id ) {
			if ( $this->process( $id ) ) {
				++$done;
			} else {
				++$failed;
			}
			$after = $id;
		}

		$state = $this->read();
		$next  = array(
			'after_id' => $after,
			'done'     => (int) $state['done'] + $done,
			'failed'   => (int) $state['failed'] + $failed,
		);

		if ( count( $ids ) < $batch ) {
			$next['state'] = 'running' === $state['state'] ? 'done' : $state['state'];
			$this->write( $next );
			if ( 'done' === $next['state'] ) {
				$this->finished( array_merge( $state, $next ) );
			}
			return;
		}

		$this->write( $next );
		if ( 'running' === $state['state'] ) {
			$this->enqueue( $after, $batch );
		}
	}

	/**
	 * Run batches synchronously until done (WP-CLI).
	 *
	 * @param int           $batch    Batch size.
	 * @param callable|null $progress `fn( array $status )` after each batch.
	 * @return array<string, mixed> Final status.
	 */
	public function run_all( int $batch, ?callable $progress = null ): array {
		if ( 'running' !== $this->read()['state'] ) {
			$this->begin( array() );
		}
		$this->jobs->unschedule_matching( $this->hook(), array(), self::MODULE );

		for ( $guard = 0; $guard < 100000; $guard++ ) {
			$state = $this->read();
			if ( 'running' !== $state['state'] ) {
				break;
			}
			$this->run(
				array(
					'after_id' => (int) $state['after_id'],
					'batch'    => $batch,
				)
			);
			$this->jobs->unschedule_matching( $this->hook(), array(), self::MODULE );
			if ( null !== $progress ) {
				$progress( $this->status() );
			}
		}

		return $this->status();
	}

	/**
	 * Queue the next batch.
	 *
	 * @param int $after_id Cursor.
	 * @param int $batch    Batch size.
	 */
	protected function enqueue( int $after_id, int $batch = self::BATCH ): void {
		$this->jobs->schedule_single(
			time(),
			$this->hook(),
			array(
				'after_id' => $after_id,
				'batch'    => $batch,
			),
			self::MODULE,
			false
		);
	}

	/**
	 * The state.
	 *
	 * @return array<string, mixed>
	 */
	protected function read(): array {
		$state = get_option( $this->option(), array() );

		return ( is_array( $state ) ? $state : array() ) + array(
			'state'      => 'idle',
			'after_id'   => 0,
			'done'       => 0,
			'failed'     => 0,
			'total'      => 0,
			'started_at' => time(),
		);
	}

	/**
	 * Merge keys into the state.
	 *
	 * @param array<string, mixed> $changes Keys.
	 */
	protected function write( array $changes ): void {
		update_option( $this->option(), array_merge( $this->read(), $changes ), false );
	}
}
