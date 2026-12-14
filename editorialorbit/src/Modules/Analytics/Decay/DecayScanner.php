<?php
/**
 * The weekly losing-traffic scan (analytics.md §11, EO-ANA-024).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Decay;

use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\Rest\UserPreferences;
use EditorialOrbit\Modules\Analytics\AnalyticsSettings;
use EditorialOrbit\Modules\Plan\Reports\ReportFilters;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Support\Dates;

defined( 'ABSPATH' ) || exit;

/**
 * Compares the last complete window (ending today − 3, Search Console's lag) with the one
 * before, by Search Console clicks and GA4 page views, for published posts at least
 * `min_age_days` old. Same 28 days last year make a drop "Seasonal". Reads stored metrics only.
 *
 * @phpstan-import-type DecayRow from DecayRepository
 */
class DecayScanner {

	public const STATE = 'eorb_state_decay';

	/**
	 * Build the scanner.
	 *
	 * @param DecayRepository     $repository Rows and sums.
	 * @param AnalyticsSettings   $settings   Thresholds.
	 * @param Notifier|null       $notifier   Notifications.
	 * @param TaskRepository|null $tasks      Tasks (refresh task status, the post's task).
	 */
	public function __construct( private DecayRepository $repository, private AnalyticsSettings $settings, private ?Notifier $notifier = null, private ?TaskRepository $tasks = null ) {}

	/**
	 * The windows for a day: `now`, `before`, and last year's `ly_now`, `ly_before` (364 days back).
	 *
	 * @param string $today       Today, `Y-m-d`.
	 * @param int    $window_days Window length.
	 * @return array{now: array{0: string, 1: string}, before: array{0: string, 1: string}, ly_now: array{0: string, 1: string}, ly_before: array{0: string, 1: string}}
	 */
	public static function windows( string $today, int $window_days = 28 ): array {
		$now_to      = ReportFilters::shift( $today, -3 );
		$now_from    = ReportFilters::shift( $now_to, -( $window_days - 1 ) );
		$before_to   = ReportFilters::shift( $now_from, -1 );
		$before_from = ReportFilters::shift( $before_to, -( $window_days - 1 ) );

		return array(
			'now'       => array( $now_from, $now_to ),
			'before'    => array( $before_from, $before_to ),
			'ly_now'    => array( ReportFilters::shift( $now_from, -364 ), ReportFilters::shift( $now_to, -364 ) ),
			'ly_before' => array( ReportFilters::shift( $before_from, -364 ), ReportFilters::shift( $before_to, -364 ) ),
		);
	}

	/**
	 * The rule for one post (analytics.md §11.3), as a pure function.
	 *
	 * @param array<string, float> $s   Sums: `now_clicks`, `before_clicks`, `now_views`, `before_views`, and `ly_*` with `ly_now_weeks`, `ly_before_weeks`.
	 * @param array<string, mixed> $cfg Thresholds (AnalyticsSettings::decay()).
	 * @return array{flag: bool, seasonal: bool, flagged_on: string, change_pct: float, clicks_flag: bool, views_flag: bool}
	 */
	public static function evaluate( array $s, array $cfg ): array {
		$drop   = (int) $cfg['drop_pct'] / 100;
		$cb     = (float) ( $s['before_clicks'] ?? 0 );
		$cn     = (float) ( $s['now_clicks'] ?? 0 );
		$vb     = (float) ( $s['before_views'] ?? 0 );
		$vn     = (float) ( $s['now_views'] ?? 0 );
		$c_pct  = $cb > 0 ? ( $cb - $cn ) / $cb : 0.0;
		$v_pct  = $vb > 0 ? ( $vb - $vn ) / $vb : 0.0;
		$clicks = $cb >= (int) $cfg['min_clicks'] && ( $cb - $cn ) >= (int) $cfg['min_click_drop'] && $c_pct >= $drop;
		$views  = $vb >= (int) $cfg['min_views'] && ( $vb - $vn ) >= (int) $cfg['min_view_drop'] && $v_pct >= $drop;

		$on     = $clicks && ( ! $views || $c_pct >= $v_pct ) ? 'clicks' : ( $views ? 'views' : 'clicks' );
		$change = 'clicks' === $on ? $c_pct : $v_pct;
		$flag   = $clicks || $views;

		$seasonal = false;
		$window   = (int) $cfg['window_days'];
		$weeks    = (int) ceil( $window / 7 );
		if ( $flag && (float) ( $s['ly_now_weeks'] ?? 0 ) >= $weeks && (float) ( $s['ly_before_weeks'] ?? 0 ) >= $weeks ) {
			$lb     = (float) ( 'clicks' === $on ? ( $s['ly_before_clicks'] ?? 0 ) : ( $s['ly_before_views'] ?? 0 ) );
			$ln     = (float) ( 'clicks' === $on ? ( $s['ly_now_clicks'] ?? 0 ) : ( $s['ly_now_views'] ?? 0 ) );
			$ly_pct = $lb > 0 ? ( $lb - $ln ) / $lb : 0.0;
			if ( $ly_pct >= $drop ) {
				$seasonal = true;
				if ( $change - $ly_pct < (int) $cfg['seasonal_margin_pts'] / 100 ) {
					$flag = false;
				}
			}
		}

		return array(
			'flag'        => $flag,
			'seasonal'    => $seasonal,
			'flagged_on'  => $on,
			'change_pct'  => round( -$change * 100, 2 ),
			'clicks_flag' => $clicks,
			'views_flag'  => $views,
		);
	}

	/**
	 * Run the whole scan now (job, "Check now", WP-CLI, tests).
	 *
	 * @param string|null $today   Today.
	 * @param string      $trigger `schedule` or `manual`.
	 * @return array{status: string, flagged: int, new: list<int>, scanned: int}
	 */
	public function scan( ?string $today = null, string $trigger = 'schedule' ): array {
		$today = $today ?? ReportFilters::today();
		$cfg   = $this->settings->decay();
		$win   = self::windows( $today, $cfg['window_days'] );
		$first = $this->repository->first_day();

		if ( null === $first || $first > $win['before'][0] ) {
			$this->remember(
				array(
					'last_scan_at' => Dates::now_utc(),
					'last_status'  => 'not_enough_data',
					'trigger'      => $trigger,
				)
			);
			return array(
				'status'  => 'not_enough_data',
				'flagged' => 0,
				'new'     => array(),
				'scanned' => 0,
			);
		}

		$cutoff     = ReportFilters::shift( $today, -$cfg['min_age_days'] ) . ' 23:59:59';
		$after      = 0;
		$new        = array();
		$flagged    = 0;
		$scanned    = 0;
		$batch_size = 0;
		do {
			$ids = $this->repository->candidates( $win['before'][0], $win['now'][1], $cutoff, $after );
			if ( array() === $ids ) {
				break;
			}
			$batch_size                    = count( $ids );
			$after                         = (int) end( $ids );
			$scanned                      += count( $ids );
			[ $batch_new, $batch_flagged ] = $this->scan_batch( $ids, $win, $cfg, $today );
			$new                           = array_merge( $new, $batch_new );
			$flagged                      += $batch_flagged;
		} while ( 500 === $batch_size );

		$this->remember(
			array(
				'last_scan_at' => Dates::now_utc(),
				'last_status'  => 'done',
				'trigger'      => $trigger,
				'flagged'      => $flagged,
				'new'          => count( $new ),
			)
		);
		if ( array() !== $new && $cfg['notify'] ) {
			$this->notify( $new );
		}

		return array(
			'status'  => 'done',
			'flagged' => $flagged,
			'new'     => $new,
			'scanned' => $scanned,
		);
	}

	/**
	 * Scan one batch of posts.
	 *
	 * @param array<int, int>                            $ids   Posts.
	 * @param array<string, array{0: string, 1: string}> $win   Windows.
	 * @param array<string, mixed>                       $cfg   Thresholds.
	 * @param string                                     $today Today.
	 * @return array{0: list<int>, 1: int} Newly flagged decay row IDs and the number open after the batch.
	 */
	public function scan_batch( array $ids, array $win, array $cfg, string $today ): array {
		$sums    = $this->repository->window_sums( $ids, $win );
		$new     = array();
		$flagged = 0;
		$now     = Dates::now_utc();

		foreach ( $ids as $post_id ) {
			$s        = $sums[ $post_id ] ?? array();
			$existing = $this->repository->active_for( $post_id );

			if ( null !== $existing && 'dismissed' === $existing['status'] && ( null === $existing['dismissed_until'] || $existing['dismissed_until'] > $now ) ) {
				continue; // Dismissed for good or for now (TC-ANA-025g).
			}
			if ( null !== $existing && 'refresh_planned' === $existing['status'] && ! $this->refresh_published( $existing ) ) {
				continue; // An open refresh task (TC-ANA-025g).
			}

			$result  = self::evaluate( $s, $cfg );
			$figures = array(
				'clicks_before'   => (int) ( $s['before_clicks'] ?? 0 ),
				'clicks_now'      => (int) ( $s['now_clicks'] ?? 0 ),
				'views_before'    => (int) ( $s['before_views'] ?? 0 ),
				'views_now'       => (int) ( $s['now_views'] ?? 0 ),
				'position_before' => ( $s['before_impressions'] ?? 0 ) > 0 ? round( $s['before_weight'] / $s['before_impressions'], 2 ) : null,
				'position_now'    => ( $s['now_impressions'] ?? 0 ) > 0 ? round( $s['now_weight'] / $s['now_impressions'], 2 ) : null,
				'last_scan_at'    => $now,
				'window_days'     => (int) $cfg['window_days'],
			);

			if ( null !== $existing && in_array( $existing['status'], array( 'open', 'refresh_planned' ), true ) ) {
				// Recovery: 90% of the "before" figure two scans in a row.
				$base      = 'views' === $existing['flagged_on'] ? $existing['views_before'] : $existing['clicks_before'];
				$current   = 'views' === $existing['flagged_on'] ? $figures['views_now'] : $figures['clicks_now'];
				$recovered = $base > 0 && $current >= 0.9 * $base;
				$streak    = $recovered ? $existing['recovered_streak'] + 1 : 0;
				$changes   = array(
					'recovered_streak' => $streak,
					'last_scan_at'     => $now,
				);
				if ( $streak >= 2 ) {
					$changes['status'] = 'recovered';
				} elseif ( 'open' === $existing['status'] && $result['flag'] ) {
					$changes += $figures + array(
						'change_pct' => $result['change_pct'],
						'flagged_on' => $result['flagged_on'],
						'seasonal'   => $result['seasonal'] ? 1 : 0,
						'queries'    => $this->repository->lost_queries( $post_id, $win['before'], $win['now'] ),
					);
				} elseif ( 'refresh_planned' === $existing['status'] && ! $recovered && $this->weeks_since_refresh( $existing ) >= 8 ) {
					$changes['status'] = 'open';
				}
				$this->repository->update( $existing['id'], $changes );
				if ( 'open' === ( $changes['status'] ?? $existing['status'] ) ) {
					++$flagged;
				}
				continue;
			}

			if ( ! $result['flag'] && ! $result['seasonal'] ) {
				if ( null !== $existing && in_array( $existing['status'], array( 'seasonal', 'dismissed' ), true ) ) {
					$this->repository->update(
						$existing['id'],
						array(
							'status'       => 'recovered',
							'last_scan_at' => $now,
						)
					);
				}
				continue;
			}

			$row = $figures + array(
				'post_id'    => $post_id,
				'task_id'    => $this->task_of( $post_id ),
				'status'     => $result['flag'] ? 'open' : 'seasonal',
				'flagged_on' => $result['flagged_on'],
				'change_pct' => $result['change_pct'],
				'seasonal'   => $result['seasonal'] ? 1 : 0,
				'queries'    => $this->repository->lost_queries( $post_id, $win['before'], $win['now'] ),
			);
			if ( null !== $existing ) {
				$this->repository->update( $existing['id'], $row + array( 'dismissed_until' => null ) );
				$id = $existing['id'];
			} else {
				$id = $this->repository->insert( $row );
			}
			if ( $result['flag'] ) {
				++$flagged;
				$new[] = $id;
				/**
				 * Fires when the scan flags a post as losing traffic.
				 *
				 * @param int                  $post_id  Post.
				 * @param array<string, mixed> $evidence The figures.
				 */
				do_action( 'eorb_decay_detected', $post_id, $row );
			}
		}
		unset( $today );

		return array( $new, $flagged );
	}

	/**
	 * One `posts_losing_traffic` notification per opted-in reader (Authors only when they
	 * switched it on themselves, TC-ANA-024i).
	 *
	 * @param array<int, int> $new New decay row IDs.
	 */
	private function notify( array $new ): void { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.newFound -- descriptive parameter name.
		if ( null === $this->notifier ) {
			return;
		}
		$recipients = array();
		foreach ( $this->notifier->users_with_capability( 'eorb_view_analytics' ) as $user_id ) {
			$user  = get_userdata( $user_id );
			$roles = false === $user ? array() : (array) $user->roles;
			if ( array( 'author' ) === array_values( $roles ) ) {
				$prefs = get_user_meta( $user_id, UserPreferences::NOTIFICATIONS_KEY, true );
				$prefs = is_string( $prefs ) ? json_decode( $prefs, true ) : $prefs;
				if ( ! is_array( $prefs ) || empty( $prefs['posts_losing_traffic']['in_app'] ) ) {
					continue;
				}
			}
			$recipients[] = $user_id;
		}

		$top  = null;
		$rows = array_filter( array_map( fn( int $id ): ?array => $this->repository->find( $id ), $new ) );
		foreach ( $rows as $row ) {
			if ( null === $top || $row['change_pct'] < $top['change_pct'] ) {
				$top = $row;
			}
		}

		$this->notifier->notify(
			'posts_losing_traffic',
			$recipients,
			array(
				'actor_id'    => 0,
				'object_type' => 'analytics',
				'capability'  => 'eorb_view_analytics',
				'link'        => 'admin.php?page=eorb-reports&tab=losing-traffic',
				'vars'        => array(
					'n'      => (string) count( $new ),
					'post'   => null === $top ? '' : html_entity_decode( get_the_title( $top['post_id'] ), ENT_QUOTES ),
					'change' => null === $top ? '' : number_format_i18n( $top['change_pct'], 0 ) . '%',
				),
			)
		);
	}

	/**
	 * Whether a refresh task has been published (its post is checked for recovery from then).
	 *
	 * @param array $row Row.
	 * @phpstan-param DecayRow $row
	 */
	private function refresh_published( array $row ): bool {
		if ( null === $row['refresh_task_id'] || null === $this->tasks ) {
			return false;
		}
		$task = $this->tasks->get( $row['refresh_task_id'] );

		return null !== $task && null !== $task->published_at && 'published' === $task->status;
	}

	/**
	 * Weeks since the refresh task was published.
	 *
	 * @param array $row Row.
	 * @phpstan-param DecayRow $row
	 */
	private function weeks_since_refresh( array $row ): int {
		$task = null === $row['refresh_task_id'] || null === $this->tasks ? null : $this->tasks->get( $row['refresh_task_id'] );
		if ( null === $task || null === $task->published_at ) {
			return 0;
		}

		return (int) floor( ( time() - (int) strtotime( $task->published_at . ' UTC' ) ) / WEEK_IN_SECONDS );
	}

	/**
	 * The task that owns a post, if any.
	 *
	 * @param int $post_id Post.
	 */
	private function task_of( int $post_id ): ?int {
		$task = null === $this->tasks ? null : $this->tasks->find_by_post( $post_id );

		return null === $task ? null : $task->id;
	}

	/**
	 * Keep scan facts (Settings and the report show the last scan).
	 *
	 * @param array<string, mixed> $facts Facts.
	 */
	private function remember( array $facts ): void {
		$state = get_option( self::STATE, array() );
		update_option( self::STATE, array_merge( is_array( $state ) ? $state : array(), $facts ), false );
	}

	/**
	 * The last scan's facts.
	 *
	 * @return array<string, mixed>
	 */
	public function last(): array {
		$state = get_option( self::STATE, array() );

		return is_array( $state ) ? $state : array();
	}
}
