<?php
/**
 * `eorb_state_analytics` (runs, back-fill progress, health) and `eorb_analytics_sync_log`
 * (last 50 runs) (jobs.md, EO-ANA-004, EO-ANA-005, EO-ANA-010).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Plain options, not autoloaded. A run is `{id, source, trigger, started_at, queue[], done[],
 * rows, matched, unmatched, errors[], status}`; `days.{source}` lists the days fetched at least
 * once, so a back-fill resumes from the last completed day (TC-ANA-005g).
 */
class SyncState {

	public const OPTION     = 'eorb_state_analytics';
	public const LOG_OPTION = 'eorb_analytics_sync_log';
	public const LOG_KEEP   = 50;

	/**
	 * A run older than this is treated as stuck and no longer blocks a new one.
	 */
	public const STALE_SECONDS = 4 * HOUR_IN_SECONDS;

	/**
	 * The whole state.
	 *
	 * @return array<string, mixed>
	 */
	public function all(): array {
		$state = get_option( self::OPTION, array() );

		return array_merge(
			array(
				'running'              => array(),
				'runs'                 => array(),
				'days'                 => array(),
				'last'                 => array(),
				'consecutive_failures' => 0,
				'needs_reconnect'      => false,
				'reconnect_notified'   => false,
				'archive'              => array( 'last_error' => null ),
			),
			is_array( $state ) ? $state : array()
		);
	}

	/**
	 * Save keys of the state.
	 *
	 * @param array<string, mixed> $changes Keys to replace.
	 */
	public function put( array $changes ): void {
		update_option( self::OPTION, array_merge( $this->all(), $changes ), false );
	}

	/**
	 * The running run ID of a source (null when none or stale).
	 *
	 * @param string $source Source.
	 */
	public function running( string $source ): ?string {
		$state = $this->all();
		$id    = $state['running'][ $source ] ?? null;
		if ( ! is_string( $id ) ) {
			return null;
		}
		$run = $this->run( $id );
		if ( null === $run || ( time() - (int) ( $run['started_ts'] ?? 0 ) ) > self::STALE_SECONDS ) {
			return null;
		}

		return $id;
	}

	/**
	 * A run.
	 *
	 * @param string $id Run ID.
	 * @return array<string, mixed>|null
	 */
	public function run( string $id ): ?array {
		$runs = $this->all()['runs'];

		return is_array( $runs ) && isset( $runs[ $id ] ) && is_array( $runs[ $id ] ) ? $runs[ $id ] : null;
	}

	/**
	 * Save a run (and mark it running for its source while it isn't finished).
	 *
	 * @param array<string, mixed> $run Run.
	 */
	public function save_run( array $run ): void {
		$state                       = $this->all();
		$runs                        = is_array( $state['runs'] ) ? $state['runs'] : array();
		$runs[ (string) $run['id'] ] = $run;
		$running                     = is_array( $state['running'] ) ? $state['running'] : array();
		if ( 'running' === ( $run['status'] ?? '' ) ) {
			$running[ (string) $run['source'] ] = (string) $run['id'];
		} elseif ( ( $running[ (string) $run['source'] ] ?? null ) === $run['id'] ) {
			unset( $running[ (string) $run['source'] ] );
		}
		// Keep the last few runs only.
		if ( count( $runs ) > 6 ) {
			uasort( $runs, static fn( $a, $b ): int => ( (int) ( $a['started_ts'] ?? 0 ) ) <=> ( (int) ( $b['started_ts'] ?? 0 ) ) );
			$runs = array_slice( $runs, -6, null, true );
		}
		$this->put(
			array(
				'runs'    => $runs,
				'running' => $running,
			)
		);
	}

	/**
	 * Days fetched at least once for a source.
	 *
	 * @param string $source Source.
	 * @return list<string>
	 */
	public function done_days( string $source ): array {
		$days = $this->all()['days'][ $source ] ?? array();

		return is_array( $days ) ? array_values( array_map( 'strval', $days ) ) : array();
	}

	/**
	 * Mark a day fetched.
	 *
	 * @param string $source Source.
	 * @param string $date   Day.
	 */
	public function mark_day( string $source, string $date ): void {
		$state = $this->all();
		$days  = is_array( $state['days'] ) ? $state['days'] : array();
		$list  = is_array( $days[ $source ] ?? null ) ? $days[ $source ] : array();
		if ( ! in_array( $date, $list, true ) ) {
			$list[] = $date;
			rsort( $list );
			$days[ $source ] = array_slice( $list, 0, 500 );
			$this->put( array( 'days' => $days ) );
		}
	}

	/**
	 * Append a run summary to the log (newest first, keep 50).
	 *
	 * @param array<string, mixed> $entry `{at, source, trigger, days, rows, matched, duration, status, error}`.
	 */
	public function log( array $entry ): void {
		$log = get_option( self::LOG_OPTION, array() );
		$log = is_array( $log ) ? $log : array();
		array_unshift( $log, $entry );
		update_option( self::LOG_OPTION, array_slice( $log, 0, self::LOG_KEEP ), false );
	}

	/**
	 * The log, newest first.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function entries(): array {
		$log = get_option( self::LOG_OPTION, array() );

		return is_array( $log ) ? array_values( array_filter( $log, 'is_array' ) ) : array();
	}

	/**
	 * Forget runs and progress (disconnect keeps metrics, not progress).
	 */
	public function reset(): void {
		delete_option( self::OPTION );
	}
}
