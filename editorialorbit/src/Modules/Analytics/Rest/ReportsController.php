<?php
/**
 * Google report routes (rest-api.md §9): overview, content, post, search, goals, audience,
 * campaign and AI assistants.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Rest;

use EditorialOrbit\Core\Exports\ExportService;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Analytics\AnalyticsSettings;
use EditorialOrbit\Modules\Analytics\Reports\AiReferralsService;
use EditorialOrbit\Modules\Analytics\Reports\AudienceService;
use EditorialOrbit\Modules\Analytics\Reports\CampaignAnalyticsService;
use EditorialOrbit\Modules\Analytics\Reports\ContentReportService;
use EditorialOrbit\Modules\Analytics\Reports\ConversionsService;
use EditorialOrbit\Modules\Analytics\Reports\OverviewService;
use EditorialOrbit\Modules\Analytics\Reports\PostAnalyticsService;
use EditorialOrbit\Modules\Analytics\Reports\ReportService;
use EditorialOrbit\Modules\Analytics\Reports\SearchService;
use EditorialOrbit\Modules\Plan\Reports\ReportFilters;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Every route needs `eorb_view_analytics`; rows are limited to posts the reader can read
 * (ANA rule 6). Ranges default to the last 28 days and compare as Settings › Analytics says.
 */
final class ReportsController extends RestController {

	public const CONTENT_EXPORT = 'content_report';

	/**
	 * Build the controller.
	 *
	 * @param AnalyticsSettings        $settings    Settings.
	 * @param OverviewService          $overview    Overview.
	 * @param ContentReportService     $content     Content performance.
	 * @param PostAnalyticsService     $post        Post analytics.
	 * @param SearchService            $search      Search.
	 * @param ConversionsService       $conversions Goals.
	 * @param AudienceService          $audience    Audience.
	 * @param CampaignAnalyticsService $campaign    Campaign tab.
	 * @param AiReferralsService       $ai          AI assistants.
	 * @param ExportService|null       $exports     CSV exports.
	 */
	public function __construct(
		private AnalyticsSettings $settings,
		private OverviewService $overview,
		private ContentReportService $content,
		private PostAnalyticsService $post,
		private SearchService $search,
		private ConversionsService $conversions,
		private AudienceService $audience,
		private CampaignAnalyticsService $campaign,
		private AiReferralsService $ai,
		private ?ExportService $exports = null
	) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$read = array( $this, 'can_view' );
		foreach ( array(
			'/reports/overview'               => array( WP_REST_Server::READABLE, 'overview', $read ),
			'/reports/content'                => array( WP_REST_Server::READABLE, 'content', $read ),
			'/reports/content/export'         => array( WP_REST_Server::CREATABLE, 'content_export', $read ),
			'/reports/posts/(?P<post_id>\d+)' => array( WP_REST_Server::READABLE, 'post', array( $this, 'can_view_post' ) ),
			'/reports/search'                 => array( WP_REST_Server::READABLE, 'search', $read ),
			'/reports/search/queries'         => array( WP_REST_Server::READABLE, 'search_queries', $read ),
			'/reports/conversions'            => array( WP_REST_Server::READABLE, 'conversions', $read ),
			'/reports/audience'               => array( WP_REST_Server::READABLE, 'audience', $read ),
			'/reports/campaigns/(?P<id>\d+)'  => array( WP_REST_Server::READABLE, 'campaign', $read ),
			'/analytics/ai-referrals'         => array( WP_REST_Server::READABLE, 'ai_referrals', $read ),
		) as $path => [ $methods, $callback, $permission ] ) {
			register_rest_route(
				self::NAMESPACE,
				$path,
				array(
					'methods'             => $methods,
					'callback'            => array( $this, $callback ),
					'permission_callback' => $permission,
				)
			);
		}
	}

	/**
	 * `eorb_view_analytics`.
	 *
	 * @return true|WP_Error
	 */
	public function can_view() {
		return $this->authorize( 'eorb_view_analytics' );
	}

	/**
	 * `eorb_view_analytics` + `read_post` (404 when the post can't be read, TC-ANA-012c).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function can_view_post( WP_REST_Request $request ) {
		$allowed = $this->authorize( 'eorb_view_analytics' );
		if ( true !== $allowed ) {
			return $allowed;
		}
		$post = get_post( (int) $request['post_id'] );
		if ( null === $post ) {
			return $this->not_found();
		}
		$readable = 'private' === $post->post_status
			? current_user_can( 'read_private_posts' ) || get_current_user_id() === (int) $post->post_author
			: current_user_can( 'read_post', $post->ID );

		return $readable ? true : $this->not_found();
	}

	/**
	 * Filters from a request, with the site's default comparison.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private function filters( WP_REST_Request $request ): ReportFilters {
		$compare = $this->settings->get( 'compare_default' );

		return ReportFilters::from_params( $request->get_params(), 28, is_string( $compare ) ? $compare : 'previous' );
	}

	/**
	 * `GET /reports/overview`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function overview( WP_REST_Request $request ) {
		return $this->respond(
			fn(): array => $this->overview->report( $this->filters( $request ), get_current_user_id(), ReportService::interval( $request['interval'] ), sanitize_key( (string) ( $request['label_type'] ?? '' ) ) )
		);
	}

	/**
	 * `GET /reports/content`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function content( WP_REST_Request $request ) {
		return $this->respond(
			fn(): array => $this->content->report( $this->filters( $request ), get_current_user_id(), ContentReportService::options( $request->get_params() ) )
		);
	}

	/**
	 * `POST /reports/content/export` → `202 {export_id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function content_export( WP_REST_Request $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				if ( null === $this->exports ) {
					throw new RestError( 'eorb_not_found', __( 'This export isn\'t available.', 'editorialorbit' ), 404 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON error.
				}
				$filters = $this->filters( $request );
				$options = ContentReportService::options( $request->get_params() + array( 'per_page' => 100 ) );
				$id      = $this->exports->request(
					get_current_user_id(),
					self::CONTENT_EXPORT,
					array(
						'filters' => $filters->to_array() + array(
							'from' => $filters->from,
							'to'   => $filters->to,
						),
						'options' => $options,
					),
					__( 'Content performance', 'editorialorbit' )
				);

				return new WP_REST_Response( array( 'export_id' => $id ), 202 );
			}
		);
	}

	/**
	 * `GET /reports/posts/{post_id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function post( WP_REST_Request $request ) {
		return $this->respond(
			fn(): array => $this->post->report( (int) $request['post_id'], $this->filters( $request ), get_current_user_id(), ReportService::interval( $request['interval'] ) )
		);
	}

	/**
	 * `GET /reports/search`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function search( WP_REST_Request $request ) {
		return $this->respond( fn(): array => $this->search->report( $this->filters( $request ), get_current_user_id(), ReportService::interval( $request['interval'] ) ) );
	}

	/**
	 * `GET /reports/search/queries?query=`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function search_queries( WP_REST_Request $request ) {
		$query = is_string( $request['query'] ) ? trim( $request['query'] ) : '';
		if ( '' === $query ) {
			return $this->invalid_params( array( 'query' => __( 'Choose a search query.', 'editorialorbit' ) ) );
		}

		return $this->respond( fn(): array => $this->search->posts_for_query( $query, $this->filters( $request ), get_current_user_id() ) );
	}

	/**
	 * `GET /reports/conversions`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function conversions( WP_REST_Request $request ) {
		return $this->respond( fn(): array => $this->conversions->report( $this->filters( $request ), get_current_user_id() ) );
	}

	/**
	 * `GET /reports/audience`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function audience( WP_REST_Request $request ) {
		$interval = is_string( $request['interval'] ) ? ReportService::interval( $request['interval'] ) : 'week';

		return $this->respond( fn(): array => $this->audience->report( $this->filters( $request ), get_current_user_id(), $interval ) );
	}

	/**
	 * `GET /reports/campaigns/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function campaign( WP_REST_Request $request ) {
		$id = (int) $request['id'];
		if ( ! current_user_can( 'eorb_view_plan' ) || ! current_user_can( 'eorb_view_campaign', $id ) ) {
			return $this->not_found();
		}
		$include = null === $request['include_sub_campaigns'] || (bool) rest_sanitize_boolean( is_scalar( $request['include_sub_campaigns'] ) ? (string) $request['include_sub_campaigns'] : '' );

		return $this->respond( fn(): array => $this->campaign->report( $id, $this->filters( $request ), get_current_user_id(), $include ) );
	}

	/**
	 * `GET /analytics/ai-referrals`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function ai_referrals( WP_REST_Request $request ) {
		$group   = 'post' === $request['group'] ? 'post' : 'assistant';
		$post_id = (int) ( $request['post_id'] ?? 0 );
		if ( $post_id > 0 && ! current_user_can( 'read_post', $post_id ) ) {
			return $this->not_found();
		}

		return $this->respond( fn(): array => $this->ai->report( $this->filters( $request ), get_current_user_id(), $group, $post_id > 0 ? $post_id : null, ReportService::interval( $request['interval'] ) ) );
	}
}
