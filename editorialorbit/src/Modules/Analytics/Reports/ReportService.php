<?php
/**
 * Shared pieces of the Google reports: trends, post rows, sparklines and labels.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Reports;

use EditorialOrbit\Core\Refs;
use EditorialOrbit\Modules\Plan\Reports\OpsStatsService;
use EditorialOrbit\Modules\Plan\Reports\ReportFilters;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Base of OverviewService, ContentReportService, PostAnalyticsService, SearchService,
 * ConversionsService, AudienceService, CampaignAnalyticsService and AiReferralsService.
 *
 * @phpstan-import-type Sums from ReportsData
 */
abstract class ReportService {

	/**
	 * Build the service.
	 *
	 * @param ReportsData         $data  Reads.
	 * @param TaskRepository|null $tasks Tasks (for task links on post rows).
	 */
	public function __construct( protected ReportsData $data, protected ?TaskRepository $tasks = null ) {}

	/**
	 * Figures for this period and, when comparing, the previous one.
	 *
	 * @param ReportFilters $filters Filters.
	 * @param int           $user_id Reader.
	 * @param int|null      $post_id One post.
	 * @return array{0: array<string, int|float|null>, 1: array<string, int|float|null>|null}
	 */
	protected function figures_pair( ReportFilters $filters, int $user_id, ?int $post_id = null ): array {
		$current  = Compare::figures( $this->data->totals( $filters, $user_id, $post_id ) );
		$previous = $filters->previous();

		return array( $current, null === $previous ? null : Compare::figures( $this->data->totals( $previous, $user_id, $post_id ) ) );
	}

	/**
	 * A trend: one point per day, week or month with the chosen metrics, and the comparison
	 * period's values aligned point by point (`previous_*`).
	 *
	 * @param ReportFilters      $filters  Filters.
	 * @param int                $user_id  Reader.
	 * @param string             $interval `day`, `week` or `month`.
	 * @param array<int, string> $metrics  Figure keys.
	 * @param int|null           $post_id  One post.
	 * @return list<array<string, mixed>>
	 */
	protected function trend( ReportFilters $filters, int $user_id, string $interval, array $metrics, ?int $post_id = null ): array {
		$points   = self::bucketed( $this->data->per_day( $filters, $user_id, $post_id ), $filters, $interval );
		$previous = $filters->previous();
		$before   = null === $previous ? array() : array_values( self::bucketed( $this->data->per_day( $previous, $user_id, $post_id ), $previous, $interval ) );

		$out = array();
		$i   = 0;
		foreach ( $points as $date => $sums ) {
			$figures = Compare::figures( $sums );
			$point   = array( 'date' => $date );
			foreach ( $metrics as $metric ) {
				$point[ $metric ] = $figures[ $metric ] ?? null;
			}
			if ( isset( $before[ $i ] ) ) {
				$old = Compare::figures( $before[ $i ] );
				foreach ( $metrics as $metric ) {
					$point[ 'previous_' . $metric ] = $old[ $metric ] ?? null;
				}
			}
			$out[] = $point;
			++$i;
		}

		return $out;
	}

	/**
	 * Day sums folded into buckets over the whole range (empty buckets included).
	 *
	 * @param array<string, array> $per_day  Day => sums.
	 * @param ReportFilters        $filters  Range.
	 * @param string               $interval Interval.
	 * @phpstan-param array<string, Sums> $per_day
	 * @return array<string, Sums>
	 */
	public static function bucketed( array $per_day, ReportFilters $filters, string $interval ): array {
		$out = array();
		foreach ( $filters->each_day() as $day ) {
			$key = OpsStatsService::bucket( $day, $interval );
			$sum = $out[ $key ] ?? ReportsData::zero();
			if ( isset( $per_day[ $day ] ) ) {
				$sum = ReportsData::plus( $sum, $per_day[ $day ] );
			}
			$out[ $key ] = $sum;
		}

		return $out;
	}

	/**
	 * An interval parameter.
	 *
	 * @param mixed $value Value.
	 */
	public static function interval( $value ): string {
		return is_string( $value ) && in_array( $value, array( 'day', 'week', 'month' ), true ) ? $value : 'day';
	}

	/**
	 * Post facts for rows: `{post_id, title, url, type, published_at, edit_url, task}`.
	 *
	 * @param int $post_id Post.
	 * @return array<string, mixed>
	 */
	protected function post_info( int $post_id ): array {
		$post = get_post( $post_id );
		$task = null;
		if ( null !== $this->tasks && $post_id > 0 ) {
			$found = $this->tasks->find_by_post( $post_id );
			if ( null !== $found ) {
				$task = array(
					'id'  => $found->id,
					'ref' => Refs::task( $found->id ),
				);
			}
		}

		return array(
			'post_id'      => $post_id,
			'title'        => null === $post ? __( '(deleted post)', 'editorialorbit' ) : html_entity_decode( get_the_title( $post ), ENT_QUOTES ),
			'url'          => null === $post ? null : get_permalink( $post ),
			'type'         => null === $post ? null : $post->post_type,
			'published_at' => null === $post ? null : substr( $post->post_date, 0, 10 ),
			'task'         => $task,
		);
	}

	/**
	 * Daily page view (or click) values per post across the range, for sparklines.
	 *
	 * @param ReportFilters   $filters Filters.
	 * @param int             $user_id Reader.
	 * @param array<int, int> $ids     Posts.
	 * @param string          $metric  `pageviews` or `clicks`.
	 * @return array<int, list<int>>
	 */
	protected function sparklines( ReportFilters $filters, int $user_id, array $ids, string $metric = 'pageviews' ): array {
		$per = $this->data->per_post_day( $filters, $user_id, $ids );
		$out = array();
		foreach ( $ids as $id ) {
			$line = array();
			foreach ( $filters->each_day() as $day ) {
				$line[] = (int) ( $per[ $id ][ $day ][ $metric ] ?? 0 );
			}
			$out[ $id ] = $line;
		}

		return $out;
	}

	/**
	 * Share of a total, 0–1.
	 *
	 * @param int|float $part  Part.
	 * @param int|float $total Total.
	 */
	protected static function share( $part, $total ): ?float {
		return $total > 0 ? round( $part / $total, 4 ) : null;
	}
}
