<?php
/**
 * Scheduled and incremental sync (EO-ANA-004, 005, 006, 010, 023, 026; jobs.md "Analytics").
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Sync;

use Closure;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Modules\Analytics\AnalyticsSettings;
use EditorialOrbit\Modules\Analytics\DimsRepository;
use EditorialOrbit\Modules\Analytics\Google\GoogleError;
use EditorialOrbit\Modules\Analytics\MetricsRepository;
use EditorialOrbit\Modules\Analytics\Provider\MetricsProvider;
use EditorialOrbit\Modules\Analytics\Provider\QueryResult;
use EditorialOrbit\Modules\Analytics\UrlMatcher;
use EditorialOrbit\Modules\Plan\Reports\ReportFilters;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * A run covers one source: the re-fetch window (GA4 today − 2 … today, Search Console
 * today − 5 … today − 1) plus any back-fill days never fetched, newest first. Each day runs
 * the base query, then the dimension queries; a day's progress is kept so a retry resumes at
 * the failed query. Google errors: 429/5xx/quota retry (1 min, 5 min, 30 min, 2 h); a refused
 * credential stops syncing with `needs_reconnect` and one notification (EO-ANA-010).
 *
 * @phpstan-import-type Metrics from MetricsRepository
 */
class SyncService {

	public const SOURCES = array( 'ga4', 'gsc' );

	/**
	 * Seconds to wait before each retry (TC-ANA-005f).
	 */
	public const BACKOFF = array( 60, 300, 1800, 7200 );

	/**
	 * Failures in a row that notify admins (TC-ANA-010c).
	 */
	public const FAILURE_ALERT = 3;

	/**
	 * Build the service.
	 *
	 * @param AnalyticsSettings $settings Settings.
	 * @param Closure           $provider Returns the MetricsProvider in use.
	 * @param MetricsRepository $metrics  Daily aggregates.
	 * @param DimsRepository    $dims     Breakdown rows.
	 * @param SyncState         $state    State and log.
	 * @param Notifier|null     $notifier Admin alerts.
	 * @param Archive|null      $archive  Raw JSON archive (needs Storage & CDN).
	 * @phpstan-param Closure(): MetricsProvider $provider
	 */
	public function __construct(
		private AnalyticsSettings $settings,
		private Closure $provider,
		private MetricsRepository $metrics,
		private DimsRepository $dims,
		private SyncState $state,
		private ?Notifier $notifier = null,
		private ?Archive $archive = null
	) {}

	/**
	 * The provider in use.
	 */
	public function provider(): MetricsProvider {
		return ( $this->provider )();
	}

	/**
	 * The run of a source that is going now, or null.
	 *
	 * @param string $source Source.
	 */
	public function running( string $source ): ?string {
		return $this->state->running( $source );
	}

	/**
	 * Queries of a day, in order: the base query, then the breakdowns.
	 *
	 * @param string $source Source.
	 * @return list<string>
	 */
	public function queries( string $source ): array {
		if ( 'gsc' === $source ) {
			return array( 'base', 'query' );
		}
		$provider = $this->provider();
		$extra    = method_exists( $provider, 'ga4_dimension_queries' ) ? array_keys( (array) $provider->ga4_dimension_queries() ) : array( 'channel', 'new_vs_returning', 'scroll', 'event', 'ai_source' );

		return array_values( array_merge( array( 'base' ), array_map( 'strval', $extra ) ) );
	}

	/**
	 * Days a run fetches, newest first: the re-fetch window, then back-fill days not yet fetched.
	 *
	 * @param string      $source Source.
	 * @param string|null $today  Today (`Y-m-d`, site time).
	 * @return list<string>
	 */
	public function window( string $source, ?string $today = null ): array {
		$today = $today ?? ReportFilters::today();
		if ( 'gsc' === $source ) {
			$refetch = $this->settings->int( 'refetch_days_gsc', 1, 14 );
			$newest  = ReportFilters::shift( $today, -1 );
		} else {
			$refetch = $this->settings->int( 'refetch_days_ga4', 1, 14 );
			$newest  = $today;
		}

		$days = array();
		for ( $i = 0; $i < $refetch; $i++ ) {
			$days[] = ReportFilters::shift( $newest, -$i );
		}

		$backfill = $this->settings->int( 'backfill_days', 1, 480 );
		$done     = array_flip( $this->state->done_days( $source ) );
		for ( $i = $refetch; $i < $backfill; $i++ ) {
			$day = ReportFilters::shift( $newest, -$i );
			if ( ! isset( $done[ $day ] ) ) {
				$days[] = $day;
			}
		}

		return $days;
	}

	/**
	 * Start a run for a source. Null when nothing starts: not configured, waiting for a
	 * reconnect, or a run of the source is already going (TC-ANA-005h).
	 *
	 * @param string      $source  Source.
	 * @param string      $trigger `schedule` or `manual`.
	 * @param string|null $today   Today.
	 */
	public function start( string $source, string $trigger = 'schedule', ?string $today = null ): ?string {
		$state = $this->state->all();
		if ( ! empty( $state['needs_reconnect'] ) || ! $this->provider()->can_sync( $source ) || null !== $this->state->running( $source ) ) {
			return null;
		}

		$run = array(
			'id'         => $source . '-' . gmdate( 'YmdHis' ) . '-' . wp_generate_password( 4, false, false ),
			'source'     => $source,
			'trigger'    => $trigger,
			'provider'   => $this->provider()->key(),
			'started_ts' => time(),
			'queue'      => $this->window( $source, $today ),
			'done'       => array(),
			'progress'   => array(),
			'rows'       => 0,
			'matched'    => 0,
			'unmatched'  => 0,
			'status'     => 'running',
			'error'      => null,
			'quota_low'  => false,
		);
		$this->state->save_run( $run );

		return (string) $run['id'];
	}

	/**
	 * The next day a run should fetch, or null when its queue is empty.
	 *
	 * @param string $run_id Run.
	 */
	public function next_day( string $run_id ): ?string {
		$run = $this->state->run( $run_id );
		if ( null === $run || 'running' !== $run['status'] ) {
			return null;
		}
		$queue = (array) $run['queue'];

		return array() === $queue ? null : (string) reset( $queue );
	}

	/**
	 * Fetch and store one day (base query, then the breakdowns), resuming at the first query not
	 * done yet.
	 *
	 * @param string $run_id Run.
	 * @param string $date   Day.
	 * @return string `done`, `retry` (try the same day again later), `reconnect` or `failed`.
	 */
	public function process_day( string $run_id, string $date ): string {
		$run = $this->state->run( $run_id );
		if ( null === $run || 'running' !== $run['status'] ) {
			return 'failed';
		}
		$source    = (string) $run['source'];
		$hostnames = $this->settings->hostnames();
		$matcher   = new UrlMatcher( $hostnames );
		$queries   = $this->queries( $source );
		$progress  = (int) ( $run['progress'][ $date ] ?? 0 );
		$raw       = array();

		$total = count( $queries );
		for ( $i = $progress; $i < $total; $i++ ) {
			$query = $queries[ $i ];
			try {
				$result = $this->provider()->fetch( $source, $date, $query, $hostnames );
			} catch ( GoogleError $error ) {
				$run['error'] = $error->getMessage();
				$this->state->save_run( $run );
				if ( $error->reconnect ) {
					$this->needs_reconnect( $error->getMessage() );
					return 'reconnect';
				}

				return $error->is_retryable() ? 'retry' : 'failed';
			} catch ( Throwable $error ) {
				$run['error'] = $error->getMessage();
				$this->state->save_run( $run );

				return 'failed';
			}

			[ $rows, $matched, $unmatched ] = $this->store( $source, $date, $query, $result, $matcher );
			if ( 'base' === $query ) {
				$run['rows']      += $rows;
				$run['matched']   += $matched;
				$run['unmatched'] += $unmatched;
			}
			if ( $result->quota_low ) {
				$run['quota_low'] = true;
			}
			$raw[ $query ]            = array(
				'request'   => $result->request,
				'responses' => $result->responses,
			);
			$run['progress'][ $date ] = $i + 1;
			$this->state->save_run( $run );
		}

		unset( $run['progress'][ $date ] );
		$run['queue']  = array_values( array_diff( (array) $run['queue'], array( $date ) ) );
		$run['done'][] = $date;
		$run['error']  = null;
		if ( ! empty( $run['quota_low'] ) ) {
			$run['queue'] = array(); // Quota nearly used: stop here, the next run resumes (analytics.md §4).
		}
		$this->state->save_run( $run );
		$this->state->mark_day( $source, $date );

		if ( null !== $this->archive && array() !== $raw ) {
			$this->archive->queue( $source, $date, $raw );
		}

		return 'done';
	}

	/**
	 * Close a run: log it, count failures, notify after three in a row (EO-ANA-010).
	 *
	 * @param string      $run_id Run.
	 * @param string|null $error  Why it stopped early.
	 */
	public function finalize( string $run_id, ?string $error = null ): void {
		$run = $this->state->run( $run_id );
		if ( null === $run || 'running' !== $run['status'] ) {
			return;
		}
		$error         = $error ?? ( is_string( $run['error'] ?? null ) ? $run['error'] : null );
		$failed        = null !== $error;
		$run['status'] = $failed ? 'failed' : 'success';
		$run['error']  = $error;
		$this->state->save_run( $run );

		$at    = gmdate( 'Y-m-d H:i:s' );
		$entry = array(
			'at'       => $at,
			'source'   => $run['source'],
			'trigger'  => $run['trigger'],
			'days'     => count( (array) $run['done'] ),
			'rows'     => (int) $run['rows'],
			'matched'  => (int) $run['matched'],
			'duration' => max( 0, time() - (int) $run['started_ts'] ),
			'status'   => $failed ? 'failed' : ( empty( $run['quota_low'] ) ? 'success' : 'quota_low' ),
			'error'    => $error,
		);
		$this->state->log( $entry );

		$state                           = $this->state->all();
		$last                            = is_array( $state['last'] ) ? $state['last'] : array();
		$last[ (string) $run['source'] ] = $entry;
		$failures                        = $failed ? (int) $state['consecutive_failures'] + 1 : 0;
		$this->state->put(
			array(
				'last'                 => $last,
				'consecutive_failures' => $failures,
			)
		);

		if ( $failed && self::FAILURE_ALERT === $failures && null !== $this->notifier ) {
			$this->notifier->notify(
				'sync_failing',
				$this->notifier->users_with_capability( 'eorb_manage_integrations' ),
				array(
					'actor_id'    => 0,
					'object_type' => 'analytics',
					'capability'  => 'eorb_manage_integrations',
					'link'        => 'admin.php?page=eorb-settings&tab=analytics',
					'vars'        => array( 'details' => (string) $error ),
				)
			);
		}

		/**
		 * Fires after an analytics sync run ends.
		 *
		 * @param array<string, mixed> $entry The log entry.
		 */
		do_action( 'eorb_analytics_synced', $entry );
	}

	/**
	 * Run a whole sync now, in this request (WP-CLI, tests): every day, retrying a failing day
	 * up to four times without waiting.
	 *
	 * @param string      $source  Source.
	 * @param string      $trigger Trigger.
	 * @param string|null $today   Today.
	 * @return string|null The run ID, or null when nothing started.
	 */
	public function run_inline( string $source, string $trigger = 'manual', ?string $today = null ): ?string {
		$run_id = $this->start( $source, $trigger, $today );
		if ( null === $run_id ) {
			return null;
		}

		$attempts = 0;
		while ( null !== ( $date = $this->next_day( $run_id ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- walk the queue.
			$result = $this->process_day( $run_id, $date );
			if ( 'done' === $result ) {
				$attempts = 0;
				continue;
			}
			if ( 'retry' === $result && $attempts < count( self::BACKOFF ) ) {
				++$attempts;
				continue;
			}
			break;
		}
		if ( null !== $this->archive ) {
			$this->archive->flush();
		}
		$this->finalize( $run_id );

		return $run_id;
	}

	/**
	 * Credentials stopped working: stop syncing and tell admins once (TC-ANA-010).
	 *
	 * @param string $message Google's message.
	 */
	public function needs_reconnect( string $message ): void {
		$state = $this->state->all();
		$this->state->put( array( 'needs_reconnect' => true ) );
		if ( ! empty( $state['reconnect_notified'] ) || null === $this->notifier ) {
			return;
		}
		$this->notifier->notify(
			'google_reconnect',
			$this->notifier->users_with_capability( 'eorb_manage_integrations' ),
			array(
				'actor_id'    => 0,
				'object_type' => 'analytics',
				'capability'  => 'eorb_manage_integrations',
				'link'        => 'admin.php?page=eorb-settings&tab=analytics',
				'vars'        => array(
					'time'    => wp_date( (string) get_option( 'time_format', 'H:i' ) ),
					'details' => $message,
				),
			)
		);
		$this->state->put( array( 'reconnect_notified' => true ) );
	}

	/**
	 * Match and store one query's rows.
	 *
	 * @param string      $source  Source.
	 * @param string      $date    Day.
	 * @param string      $query   Query.
	 * @param QueryResult $result  Rows.
	 * @param UrlMatcher  $matcher Matcher.
	 * @return array{0: int, 1: int, 2: int} Rows, matched rows, unmatched rows.
	 */
	private function store( string $source, string $date, string $query, QueryResult $result, UrlMatcher $matcher ): array {
		$matched   = 0;
		$unmatched = 0;

		if ( 'base' === $query ) {
			$by_post = array();
			$by_host = array();
			foreach ( $result->rows as $row ) {
				$post_id = $matcher->match( (string) $row['url'], $source );
				0 === $post_id ? ++$unmatched : ++$matched;
				$by_post[ $post_id ] = self::add( $by_post[ $post_id ] ?? MetricsRepository::zero(), $row );
				if ( $post_id > 0 ) {
					$host                         = strtolower( (string) wp_parse_url( (string) $row['url'], PHP_URL_HOST ) );
					$host                         = (string) preg_replace( '/^www\./', '', $host );
					$by_host[ $post_id ][ $host ] = self::add( $by_host[ $post_id ][ $host ] ?? MetricsRepository::zero(), $row );
				}
			}
			$this->metrics->replace_day( $source, $date, $by_post );
			// Per-site figures only for posts read on more than one site that day (EO-ANA-012).
			$this->dims->replace_day( $source, $date, 'host', array_filter( $by_host, static fn( array $hosts ): bool => count( $hosts ) > 1 ) );

			return array( count( $result->rows ), $matched, $unmatched );
		}

		$by_post = array();
		foreach ( $result->rows as $row ) {
			$post_id = $matcher->match( (string) $row['url'], $source );
			$value   = sanitize_text_field( (string) ( $row['value'] ?? '' ) );
			if ( '' === $value ) {
				continue;
			}
			$by_post[ $post_id ][ $value ] = self::add( $by_post[ $post_id ][ $value ] ?? MetricsRepository::zero(), $row );
		}

		if ( 'query' === $query ) {
			$by_post = self::top_queries( $by_post, $this->query_limit() );
		}

		$this->dims->replace_day( $source, $date, $query, $by_post );

		return array( count( $result->rows ), 0, 0 );
	}

	/**
	 * Queries kept per post per day (default 25, `gsc_queries_per_post`, filter `eorb_gsc_query_limit`).
	 */
	public function query_limit(): int {
		/**
		 * Filters how many Search Console queries are kept per post per day.
		 *
		 * @param int $limit Limit.
		 */
		return max( 1, (int) apply_filters( 'eorb_gsc_query_limit', $this->settings->int( 'gsc_queries_per_post', 5, 100 ) ) );
	}

	/**
	 * Keep the top N queries per post (clicks, then impressions); sum the rest as `(other)`.
	 *
	 * @param array<int, array<string, Metrics>> $by_post Post => query => metrics.
	 * @param int                                $limit   N.
	 * @return array<int, array<string, Metrics>>
	 */
	public static function top_queries( array $by_post, int $limit ): array {
		foreach ( $by_post as $post_id => $queries ) {
			uksort(
				$queries,
				static function ( $a, $b ) use ( $queries ): int {
					return array( $queries[ $b ]['clicks'], $queries[ $b ]['impressions'], (string) $a ) <=> array( $queries[ $a ]['clicks'], $queries[ $a ]['impressions'], (string) $b );
				}
			);
			if ( count( $queries ) <= $limit ) {
				$by_post[ $post_id ] = $queries;
				continue;
			}
			$kept  = array_slice( $queries, 0, $limit, true );
			$other = MetricsRepository::zero();
			foreach ( array_slice( $queries, $limit, null, true ) as $metrics ) {
				$other               = self::add(
					$other,
					array(
						'pageviews'          => $metrics['pageviews'],
						'users'              => $metrics['users'],
						'engagement_seconds' => $metrics['engagement_seconds'],
						'key_events'         => $metrics['key_events'],
						'sessions'           => $metrics['sessions'],
						'engaged_sessions'   => $metrics['engaged_sessions'],
						'clicks'             => $metrics['clicks'],
						'impressions'        => $metrics['impressions'],
						'position'           => $metrics['impressions'] > 0 ? $metrics['position_weight'] / $metrics['impressions'] : 0,
					)
				);
				$other['url_count'] += $metrics['url_count'] - 1;
			}
			$kept[ \EditorialOrbit\Modules\Analytics\DimsRepository::OTHER_QUERY ] = $other;
			$by_post[ $post_id ] = $kept;
		}

		return $by_post;
	}

	/**
	 * Add a row's metrics to a sum.
	 *
	 * @param array                $sum Sum.
	 * @param array<string, mixed> $row Row.
	 * @phpstan-param Metrics $sum
	 * @return Metrics
	 */
	private static function add( array $sum, array $row ): array {
		$impressions                = (int) ( $row['impressions'] ?? 0 );
		$sum['pageviews']          += (int) ( $row['pageviews'] ?? 0 );
		$sum['users']              += (int) ( $row['users'] ?? 0 );
		$sum['engagement_seconds'] += (int) ( $row['engagement_seconds'] ?? 0 );
		$sum['key_events']         += (float) ( $row['key_events'] ?? 0 );
		$sum['sessions']           += (int) ( $row['sessions'] ?? 0 );
		$sum['engaged_sessions']   += (int) ( $row['engaged_sessions'] ?? 0 );
		$sum['clicks']             += (int) ( $row['clicks'] ?? 0 );
		$sum['impressions']        += $impressions;
		$sum['position_weight']    += (float) ( $row['position'] ?? 0 ) * $impressions;
		++$sum['url_count'];

		return $sum;
	}
}
