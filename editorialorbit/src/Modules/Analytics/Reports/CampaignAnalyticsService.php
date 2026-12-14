<?php
/**
 * The campaign page's Analytics tab (SCR-ANA-08, EO-ANA-017): Team (operations) and
 * Performance, rolled up across sub-campaigns by default.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Reports;

use EditorialOrbit\Modules\Analytics\AnalyticsSettings;
use EditorialOrbit\Modules\Plan\Reports\OpsStatsService;
use EditorialOrbit\Modules\Plan\Reports\ReportFilters;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;

defined( 'ABSPATH' ) || exit;

/**
 * `GET /reports/campaigns/{id}`. "This campaign only" sets `include_sub_campaigns=false`.
 */
class CampaignAnalyticsService extends ReportService {

	/**
	 * Build the service.
	 *
	 * @param ReportsData         $data        Reads.
	 * @param OpsStatsService     $ops         Team figures.
	 * @param OverviewService     $overview    Channels.
	 * @param ConversionsService  $conversions Goals.
	 * @param AnalyticsSettings   $settings    Whether Google is set up.
	 * @param TaskRepository|null $tasks       Tasks.
	 */
	public function __construct( ReportsData $data, private OpsStatsService $ops, private OverviewService $overview, private ConversionsService $conversions, private AnalyticsSettings $settings, ?TaskRepository $tasks = null ) {
		parent::__construct( $data, $tasks );
	}

	/**
	 * The report.
	 *
	 * @param int           $campaign_id Campaign.
	 * @param ReportFilters $filters     Range (campaign filters are set here).
	 * @param int           $user_id     Reader.
	 * @param bool          $include_sub Roll up sub-campaigns.
	 * @return array<string, mixed>
	 */
	public function report( int $campaign_id, ReportFilters $filters, int $user_id, bool $include_sub = true ): array {
		$scoped                 = $filters->with_campaigns( array( $campaign_id ), $include_sub );
		[ $current, $previous ] = $this->figures_pair( $scoped, $user_id );

		$top = array();
		foreach ( $this->data->by_post( $scoped, $user_id, 'pageviews', 'desc', 5 ) as $row ) {
			$top[] = $this->post_info( $row['post_id'] ) + array(
				'pageviews' => $row['sums']['pageviews'],
				'clicks'    => $row['sums']['clicks'],
			);
		}

		return array(
			'campaign_id'           => $campaign_id,
			'include_sub_campaigns' => $include_sub,
			'operations'            => $this->ops->report( $scoped ),
			'performance'           => array(
				'connected'   => $this->settings->is_configured(),
				'totals'      => Compare::kpis( array( 'pageviews', 'users', 'attention_seconds', 'key_events', 'clicks', 'impressions' ), $current, $previous ),
				'trend'       => $this->trend( $scoped, $user_id, 'day', array( 'pageviews', 'clicks' ) ),
				'top_posts'   => $top,
				'channels'    => $this->overview->channels( $scoped, $user_id, $scoped->previous() ),
				'conversions' => $this->conversions->report( $scoped, $user_id, 3 )['events'],
				'has_data'    => $current['pageviews'] > 0 || $current['clicks'] > 0,
			),
		);
	}
}
