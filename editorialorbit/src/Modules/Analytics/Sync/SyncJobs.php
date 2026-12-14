<?php
/**
 * The analytics jobs in Action Scheduler (jobs.md "Analytics", EO-ANA-004, EO-ANA-005).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Sync;

use DateTimeImmutable;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Modules\Analytics\AnalyticsSettings;

defined( 'ABSPATH' ) || exit;

/**
 * `eorb_analytics_sync_ga4` at 00:15, 06:15, 12:15, 18:15 site time by default and
 * `eorb_analytics_sync_gsc` 30 minutes later; each starts a run and chains
 * `eorb_analytics_sync_chunk` day by day (newest first), then `eorb_analytics_finalize`.
 * Group `editorialorbit-analytics`, so turning the module off removes them all.
 */
class SyncJobs {

	public const GA4      = 'eorb_analytics_sync_ga4';
	public const GSC      = 'eorb_analytics_sync_gsc';
	public const CHUNK    = 'eorb_analytics_sync_chunk';
	public const FINALIZE = 'eorb_analytics_finalize';
	public const GROUP    = 'analytics';

	/**
	 * Build the jobs.
	 *
	 * @param SyncService       $sync     Sync.
	 * @param AnalyticsSettings $settings Settings.
	 * @param JobScheduler      $jobs     Scheduler.
	 */
	public function __construct( private SyncService $sync, private AnalyticsSettings $settings, private JobScheduler $jobs ) {}

	/**
	 * Hook the job callbacks.
	 */
	public function register(): void {
		add_action( self::GA4, array( $this, 'orchestrate_ga4' ) );
		add_action( self::GSC, array( $this, 'orchestrate_gsc' ) );
		add_action( self::CHUNK, array( $this, 'chunk' ) );
		add_action( self::FINALIZE, array( $this, 'finalize' ) );
	}

	/**
	 * Keep the two recurring syncs scheduled at the right frequency (only when configured).
	 *
	 * @param bool $replace Whether to drop the current schedule first (frequency changed).
	 */
	public function schedule( bool $replace = false ): void {
		if ( ! $this->jobs->is_ready() ) {
			return;
		}
		if ( $replace || ! $this->settings->is_configured() ) {
			$this->unschedule();
		}
		if ( ! $this->settings->is_configured() ) {
			return;
		}

		$interval = (int) ( DAY_IN_SECONDS / $this->settings->frequency() );
		foreach ( array(
			self::GA4 => 15,
			self::GSC => 45,
		) as $hook => $minute ) {
			if ( false !== as_has_scheduled_action( $hook ) ) {
				continue;
			}
			as_schedule_recurring_action( $this->first_run( $minute, $interval ), $interval, $hook, array( array( 'trigger' => 'schedule' ) ), JobScheduler::group( self::GROUP ), true );
		}
	}

	/**
	 * Remove the recurring syncs.
	 */
	public function unschedule(): void {
		if ( ! $this->jobs->is_ready() ) {
			return;
		}
		as_unschedule_all_actions( self::GA4 );
		as_unschedule_all_actions( self::GSC );
	}

	/**
	 * The next slot at `HH:{minute}` site time on the interval grid from midnight.
	 *
	 * @param int      $minute   Minutes past the slot hour (15 for GA4, 45 for Search Console).
	 * @param int      $interval Seconds between runs.
	 * @param int|null $now      Now.
	 */
	public function first_run( int $minute, int $interval, ?int $now = null ): int {
		$now      = $now ?? time();
		$midnight = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( wp_timezone() )->setTime( 0, $minute );
		$slot     = $midnight->getTimestamp();
		while ( $slot <= $now ) {
			$slot += $interval;
		}

		return $slot;
	}

	/**
	 * "Update now" (`POST /analytics/sync`): queue the orchestrators unless a run is going.
	 *
	 * @param array<int, string> $sources Sources.
	 * @return bool Whether anything was queued.
	 */
	public function sync_now( array $sources ): bool {
		$queued = false;
		foreach ( $sources as $source ) {
			if ( null !== $this->sync->running( $source ) || $this->manual_pending( $source ) ) {
				continue;
			}
			$this->jobs->enqueue_async( 'ga4' === $source ? self::GA4 : self::GSC, array( 'trigger' => 'manual' ), self::GROUP );
			$queued = true;
		}

		return $queued;
	}

	/**
	 * Whether an "Update now" sync is waiting to start for either source (the button stays
	 * busy until it runs, TC-ANA-004c).
	 */
	public function manual_queued(): bool {
		return $this->manual_pending( 'ga4' ) || $this->manual_pending( 'gsc' );
	}

	/**
	 * Whether a manual sync of the source is already waiting.
	 *
	 * @param string $source Source.
	 */
	private function manual_pending( string $source ): bool {
		return array() !== $this->jobs->pending( 'ga4' === $source ? self::GA4 : self::GSC, array( 'trigger' => 'manual' ), self::GROUP );
	}

	/**
	 * `eorb_analytics_sync_ga4`.
	 *
	 * @param mixed $payload `{trigger}`.
	 */
	public function orchestrate_ga4( $payload = array() ): void {
		$this->orchestrate( 'ga4', $payload );
	}

	/**
	 * `eorb_analytics_sync_gsc`.
	 *
	 * @param mixed $payload `{trigger}`.
	 */
	public function orchestrate_gsc( $payload = array() ): void {
		$this->orchestrate( 'gsc', $payload );
	}

	/**
	 * Start a run and queue its first day.
	 *
	 * @param string $source  Source.
	 * @param mixed  $payload Payload.
	 */
	private function orchestrate( string $source, $payload ): void {
		$trigger = is_array( $payload ) && 'manual' === ( $payload['trigger'] ?? '' ) ? 'manual' : 'schedule';
		$run_id  = $this->sync->start( $source, $trigger );
		if ( null === $run_id ) {
			return;
		}
		$this->queue_next( $run_id );
	}

	/**
	 * `eorb_analytics_sync_chunk`: one day.
	 *
	 * @param mixed $payload `{run_id, source, date, attempt}`.
	 */
	public function chunk( $payload = array() ): void {
		if ( ! is_array( $payload ) || ! is_string( $payload['run_id'] ?? null ) || ! is_string( $payload['date'] ?? null ) ) {
			return;
		}
		$run_id  = $payload['run_id'];
		$attempt = (int) ( $payload['attempt'] ?? 0 );
		$result  = $this->sync->process_day( $run_id, $payload['date'] );

		if ( 'done' === $result ) {
			$this->queue_next( $run_id );
			return;
		}
		if ( 'retry' === $result && $attempt < count( SyncService::BACKOFF ) ) {
			$this->jobs->schedule_single(
				time() + SyncService::BACKOFF[ $attempt ],
				self::CHUNK,
				array(
					'run_id'  => $run_id,
					'source'  => (string) ( $payload['source'] ?? '' ),
					'date'    => $payload['date'],
					'attempt' => $attempt + 1,
				),
				self::GROUP,
				false
			);
			return;
		}
		$this->jobs->enqueue_async( self::FINALIZE, array( 'run_id' => $run_id ), self::GROUP );
	}

	/**
	 * `eorb_analytics_finalize`.
	 *
	 * @param mixed $payload `{run_id}`.
	 */
	public function finalize( $payload = array() ): void {
		if ( is_array( $payload ) && is_string( $payload['run_id'] ?? null ) ) {
			$this->sync->finalize( $payload['run_id'] );
		}
	}

	/**
	 * Queue the run's next day, or its finalize step.
	 *
	 * @param string $run_id Run.
	 */
	private function queue_next( string $run_id ): void {
		$date = $this->sync->next_day( $run_id );
		if ( null === $date ) {
			$this->jobs->enqueue_async( self::FINALIZE, array( 'run_id' => $run_id ), self::GROUP );
			return;
		}
		$this->jobs->schedule_single(
			time(),
			self::CHUNK,
			array(
				'run_id'  => $run_id,
				'source'  => substr( $run_id, 0, 3 ),
				'date'    => $date,
				'attempt' => 0,
			),
			self::GROUP,
			false
		);
	}
}
