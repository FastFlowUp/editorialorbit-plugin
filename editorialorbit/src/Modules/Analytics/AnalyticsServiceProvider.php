<?php
/**
 * The Reports module (key `analytics`, shown as "Reports" in Settings › Modules): the Reports
 * screen, Team (operations) reports, and Google Analytics and Search Console reports with the
 * site's own Google connection or EditorialOrbit Cloud (M4, R480, R482).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics;

defined( 'ABSPATH' ) || exit;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Exports\ExportService;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Labels\LabelTypeRepository;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\Security\Crypto;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Settings\SettingsRegistry;
use EditorialOrbit\Modules\Analytics\Google\Ga4Client;
use EditorialOrbit\Modules\Analytics\Google\GoogleAuth;
use EditorialOrbit\Modules\Analytics\Google\GoogleHttp;
use EditorialOrbit\Modules\Analytics\Google\OAuthClient;
use EditorialOrbit\Modules\Analytics\Google\SearchConsoleClient;
use EditorialOrbit\Modules\Analytics\Google\ServiceAccountAuth;
use EditorialOrbit\Modules\Analytics\Google\TokenCache;
use EditorialOrbit\Modules\Analytics\Provider\CloudReportsProvider;
use EditorialOrbit\Modules\Analytics\Provider\GoogleProvider;
use EditorialOrbit\Modules\Analytics\Provider\MetricsProvider;
use EditorialOrbit\Core\Fields\FieldRepository;
use EditorialOrbit\Core\Fields\FieldValueRepository;
use EditorialOrbit\Core\Fields\FieldValues;
use EditorialOrbit\Core\Labels\ObjectTermsRepository;
use EditorialOrbit\Modules\Analytics\Decay\DecayRepository;
use EditorialOrbit\Modules\Analytics\Decay\DecayScanner;
use EditorialOrbit\Modules\Analytics\Decay\RefreshTaskFactory;
use EditorialOrbit\Modules\Analytics\Rest\DecayController;
use EditorialOrbit\Modules\Briefs\BriefRepository;
use EditorialOrbit\Modules\Plan\Links\TaskLinkRepository;
use EditorialOrbit\Modules\Plan\Templates\TemplateService;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;
use EditorialOrbit\Modules\Analytics\Reports\AiReferralsService;
use EditorialOrbit\Modules\Analytics\Reports\BuilderRepository;
use EditorialOrbit\Modules\Analytics\Reports\ReportBuilder;
use EditorialOrbit\Modules\Analytics\Reports\SavedReports;
use EditorialOrbit\Modules\Analytics\Rest\SavedReportsController;
use EditorialOrbit\Modules\Analytics\Reports\AudienceService;
use EditorialOrbit\Modules\Analytics\Reports\CampaignAnalyticsService;
use EditorialOrbit\Modules\Analytics\Reports\ContentReportExport;
use EditorialOrbit\Modules\Analytics\Reports\ContentReportService;
use EditorialOrbit\Modules\Analytics\Reports\ConversionsService;
use EditorialOrbit\Modules\Analytics\Reports\OverviewService;
use EditorialOrbit\Modules\Analytics\Reports\PostAnalyticsService;
use EditorialOrbit\Modules\Analytics\Reports\ReportsData;
use EditorialOrbit\Modules\Analytics\Reports\SearchService;
use EditorialOrbit\Modules\Analytics\Rest\AnalyticsController;
use EditorialOrbit\Modules\Analytics\Rest\ReportsController as GoogleReportsController;
use EditorialOrbit\Modules\Analytics\Sync\Archive;
use EditorialOrbit\Modules\Analytics\Sync\SyncJobs;
use EditorialOrbit\Modules\Analytics\Sync\SyncService;
use EditorialOrbit\Modules\Analytics\Sync\SyncState;
use EditorialOrbit\Modules\Plan\Reports\OpsChartExport;
use EditorialOrbit\Modules\Plan\Reports\OpsChartTemplates;
use EditorialOrbit\Modules\Plan\Reports\OpsReportsRepository;
use EditorialOrbit\Modules\Plan\Reports\OpsStatsService;
use EditorialOrbit\Modules\Plan\Reports\QuestionCharts;
use EditorialOrbit\Modules\Plan\Rest\ReportsController;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Sites\Targets\PublishTargetRepository;
use EditorialOrbit\Providers\Contracts\StorageProvider;
use EditorialOrbit\Providers\ProviderRegistry;
use Throwable;

/**
 * Turning the module off removes its routes, screen, settings tab and jobs (group
 * `editorialorbit-analytics`) and keeps `eorb_metrics_daily` (ANA rule 7).
 */
final class AnalyticsServiceProvider implements ServiceProvider {

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Register the services.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;
		$opt             = static fn( Container $c, string $id ) => $c->has( $id ) ? $c->get( $id ) : null;
		$module_on       = static fn( Container $c, string $key ): bool => ! $c->has( ModuleLoader::class ) || $c->get( ModuleLoader::class )->is_effective( $key );

		// Team (operations) reports: EditorialOrbit's own data only.
		$container->singleton( OpsReportsRepository::class, static fn(): OpsReportsRepository => new OpsReportsRepository() );
		$container->singleton( OpsStatsService::class, static fn( Container $c ): OpsStatsService => new OpsStatsService( $c->get( OpsReportsRepository::class ), $module_on( $c, 'workflows' ) ) );
		$container->singleton(
			OpsChartTemplates::class,
			static fn( Container $c ): OpsChartTemplates => new OpsChartTemplates(
				$c->get( OpsReportsRepository::class ),
				$c->get( OpsStatsService::class ),
				$module_on( $c, 'plan_pro' ),
				$c->get( AnalyticsSettings::class )->is_configured(),
				$module_on( $c, 'workflows' )
			)
		);
		$container->singleton( QuestionCharts::class, static fn( Container $c ): QuestionCharts => new QuestionCharts( $c->get( OpsReportsRepository::class ), $c->get( LabelTypeRepository::class ) ) );
		$container->singleton(
			ReportsController::class,
			static fn( Container $c ): ReportsController => new ReportsController(
				$c->get( OpsStatsService::class ),
				$c->get( OpsChartTemplates::class ),
				$c->get( QuestionCharts::class ),
				$c->get( ExportService::class )
			)
		);

		// Google connection and sync.
		$container->singleton( AnalyticsSettings::class, static fn(): AnalyticsSettings => new AnalyticsSettings() );
		$container->singleton( GoogleHttp::class, static fn(): GoogleHttp => new GoogleHttp() );
		$container->singleton( TokenCache::class, static fn(): TokenCache => new TokenCache( new Crypto() ) );
		$container->singleton( OAuthClient::class, static fn( Container $c ): OAuthClient => new OAuthClient( $c->get( GoogleHttp::class ) ) );
		$container->singleton( ServiceAccountAuth::class, static fn( Container $c ): ServiceAccountAuth => new ServiceAccountAuth( $c->get( GoogleHttp::class ) ) );
		$container->singleton(
			GoogleAuth::class,
			static fn( Container $c ): GoogleAuth => new GoogleAuth( $c->get( AnalyticsSettings::class ), $c->get( OAuthClient::class ), $c->get( ServiceAccountAuth::class ), $c->get( TokenCache::class ) )
		);
		$container->singleton( Ga4Client::class, static fn( Container $c ): Ga4Client => new Ga4Client( $c->get( GoogleHttp::class ), $c->get( GoogleAuth::class ) ) );
		$container->singleton( SearchConsoleClient::class, static fn( Container $c ): SearchConsoleClient => new SearchConsoleClient( $c->get( GoogleHttp::class ), $c->get( GoogleAuth::class ) ) );
		$container->singleton( AiReferrers::class, static fn(): AiReferrers => new AiReferrers() );
		$container->singleton(
			GoogleProvider::class,
			static fn( Container $c ): GoogleProvider => new GoogleProvider( $c->get( AnalyticsSettings::class ), $c->get( Ga4Client::class ), $c->get( SearchConsoleClient::class ), $c->get( AiReferrers::class ) )
		);
		$container->singleton( CloudReportsProvider::class, static fn(): CloudReportsProvider => new CloudReportsProvider() );
		$container->singleton( MetricsRepository::class, static fn(): MetricsRepository => new MetricsRepository() );
		$container->singleton( DimsRepository::class, static fn(): DimsRepository => new DimsRepository() );
		$container->singleton( SyncState::class, static fn(): SyncState => new SyncState() );
		$container->singleton(
			Archive::class,
			static fn( Container $c ): Archive => new Archive(
				$c->get( AnalyticsSettings::class ),
				$c->get( SyncState::class ),
				static function () use ( $c, $module_on ): ?StorageProvider {
					if ( ! $module_on( $c, 'storage' ) || ! $c->has( ProviderRegistry::class ) ) {
						return null;
					}
					try {
						return $c->get( ProviderRegistry::class )->active_storage();
					} catch ( Throwable $error ) {
						return null;
					}
				},
				$opt( $c, JobScheduler::class )
			)
		);
		$container->singleton(
			SyncService::class,
			static fn( Container $c ): SyncService => new SyncService(
				$c->get( AnalyticsSettings::class ),
				static fn(): MetricsProvider => self::provider_for( $c ),
				$c->get( MetricsRepository::class ),
				$c->get( DimsRepository::class ),
				$c->get( SyncState::class ),
				$opt( $c, Notifier::class ),
				$c->get( Archive::class )
			)
		);
		$container->singleton(
			SyncJobs::class,
			static fn( Container $c ): SyncJobs => new SyncJobs( $c->get( SyncService::class ), $c->get( AnalyticsSettings::class ), $c->get( JobScheduler::class ) )
		);
		$container->singleton(
			ConnectionService::class,
			static fn( Container $c ): ConnectionService => new ConnectionService(
				$c->get( AnalyticsSettings::class ),
				$c->get( OAuthClient::class ),
				$c->get( Ga4Client::class ),
				$c->get( SearchConsoleClient::class ),
				$c->get( TokenCache::class ),
				$c->get( SyncState::class ),
				$c->has( JobScheduler::class ) ? $c->get( SyncJobs::class ) : null,
				$opt( $c, ActivityLogger::class )
			)
		);
		$container->singleton(
			AnalyticsController::class,
			static fn( Container $c ): AnalyticsController => new AnalyticsController(
				$c->get( AnalyticsSettings::class ),
				$c->get( ConnectionService::class ),
				$c->get( SyncState::class ),
				$c->get( SyncJobs::class ),
				$c->get( Archive::class )
			)
		);
		// Google reports.
		$tasks = static fn( Container $c ): ?TaskRepository => $c->has( TaskRepository::class ) ? $c->get( TaskRepository::class ) : null;
		$types = static fn( Container $c ): ?LabelTypeRepository => $c->has( LabelTypeRepository::class ) ? $c->get( LabelTypeRepository::class ) : null;
		$container->singleton( ReportsData::class, static fn(): ReportsData => new ReportsData() );
		$container->singleton( OverviewService::class, static fn( Container $c ): OverviewService => new OverviewService( $c->get( ReportsData::class ), $tasks( $c ), $types( $c ) ) );
		$container->singleton( ContentReportService::class, static fn( Container $c ): ContentReportService => new ContentReportService( $c->get( ReportsData::class ), $tasks( $c ), $types( $c ) ) );
		$container->singleton( PostAnalyticsService::class, static fn( Container $c ): PostAnalyticsService => new PostAnalyticsService( $c->get( ReportsData::class ), $c->get( OverviewService::class ), $c->get( AnalyticsSettings::class ), $c->get( AiReferrers::class ), $tasks( $c ) ) );
		$container->singleton( SearchService::class, static fn( Container $c ): SearchService => new SearchService( $c->get( ReportsData::class ), $tasks( $c ) ) );
		$container->singleton( ConversionsService::class, static fn( Container $c ): ConversionsService => new ConversionsService( $c->get( ReportsData::class ), $c->get( AnalyticsSettings::class ), $tasks( $c ) ) );
		$container->singleton( AudienceService::class, static fn( Container $c ): AudienceService => new AudienceService( $c->get( ReportsData::class ), $c->get( OverviewService::class ), $tasks( $c ) ) );
		$container->singleton( AiReferralsService::class, static fn( Container $c ): AiReferralsService => new AiReferralsService( $c->get( ReportsData::class ), $c->get( AiReferrers::class ), $tasks( $c ) ) );
		$container->singleton(
			CampaignAnalyticsService::class,
			static fn( Container $c ): CampaignAnalyticsService => new CampaignAnalyticsService( $c->get( ReportsData::class ), $c->get( OpsStatsService::class ), $c->get( OverviewService::class ), $c->get( ConversionsService::class ), $c->get( AnalyticsSettings::class ), $tasks( $c ) )
		);
		// Losing traffic (R54a).
		$container->singleton( DecayRepository::class, static fn(): DecayRepository => new DecayRepository() );
		$container->singleton( DecayScanner::class, static fn( Container $c ): DecayScanner => new DecayScanner( $c->get( DecayRepository::class ), $c->get( AnalyticsSettings::class ), $opt( $c, Notifier::class ), $tasks( $c ) ) );
		$container->singleton(
			RefreshTaskFactory::class,
			static fn( Container $c ): RefreshTaskFactory => new RefreshTaskFactory(
				$c->get( DecayRepository::class ),
				$c->get( AnalyticsSettings::class ),
				$c->get( TaskRepository::class ),
				$opt( $c, ContentRepository::class ),
				$opt( $c, BriefRepository::class ),
				$opt( $c, TaskLinkRepository::class ),
				$opt( $c, TemplateService::class ),
				$opt( $c, ActivityLogger::class )
			)
		);
		$container->singleton(
			DecayController::class,
			static fn( Container $c ): DecayController => new DecayController(
				$c->get( DecayRepository::class ),
				$c->get( DecayScanner::class ),
				$c->get( RefreshTaskFactory::class ),
				$c->get( TaskRepository::class ),
				$opt( $c, JobScheduler::class ),
				$opt( $c, ActivityLogger::class ),
				$opt( $c, ObjectTermsRepository::class ),
				static fn( int $task_id ): array => $c->has( PublishTargetRepository::class )
					? array_map( static fn( $target ): int => (int) $target->site_id, $c->get( PublishTargetRepository::class )->for_task( $task_id ) )
					: array()
			)
		);
		$container->singleton( SavedReports::class, static fn(): SavedReports => new SavedReports() );
		$container->singleton(
			ReportBuilder::class,
			static fn( Container $c ): ReportBuilder => new ReportBuilder( new BuilderRepository(), $types( $c ), $opt( $c, ObjectTermsRepository::class ), $opt( $c, FieldRepository::class ), $opt( $c, FieldValueRepository::class ), $opt( $c, FieldValues::class ) )
		);
		$container->singleton(
			SavedReportsController::class,
			static fn( Container $c ): SavedReportsController => new SavedReportsController( $c->get( SavedReports::class ), $c->get( ReportBuilder::class ), $c->get( ExportService::class ) )
		);
		$container->singleton(
			GoogleReportsController::class,
			static fn( Container $c ): GoogleReportsController => new GoogleReportsController(
				$c->get( AnalyticsSettings::class ),
				$c->get( OverviewService::class ),
				$c->get( ContentReportService::class ),
				$c->get( PostAnalyticsService::class ),
				$c->get( SearchService::class ),
				$c->get( ConversionsService::class ),
				$c->get( AudienceService::class ),
				$c->get( CampaignAnalyticsService::class ),
				$c->get( AiReferralsService::class ),
				$opt( $c, ExportService::class )
			)
		);
	}

	/**
	 * The provider in use: Cloud when chosen and the site is connected to it, else Google.
	 *
	 * @param Container $c Container.
	 */
	public static function provider_for( Container $c ): MetricsProvider {
		$cloud = $c->get( CloudReportsProvider::class );
		if ( 'cloud' === $c->get( AnalyticsSettings::class )->provider() && $cloud->can_sync( 'ga4' ) ) {
			return $cloud;
		}

		return $c->get( GoogleProvider::class );
	}

	/**
	 * Hooks only.
	 */
	public function boot(): void {
		$c = $this->container();
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'admin_post_eorb_google_oauth_callback', array( $this, 'oauth_callback' ) );
		add_action( 'eorb_settings_saved', array( $this, 'settings_saved' ), 10, 3 );
		add_action( 'admin_init', array( $this, 'keep_scheduled' ) );
		add_action( Archive::JOB, array( $this, 'job_archive' ) );
		add_filter( 'eorb_task_rest_response', array( $this, 'task_metrics' ), 30, 3 );
		add_filter( 'eorb_notification_event_types', array( $this, 'event_types' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'reports_boot' ), 20 );
		add_filter( 'eorb_dashboard_summary', array( $this, 'dashboard_summary' ) );
		add_filter( 'post_row_actions', array( $this, 'row_action' ), 20, 2 );
		add_filter( 'page_row_actions', array( $this, 'row_action' ), 20, 2 );
		add_action( DecayController::SCAN_JOB, array( $this, 'job_decay_scan' ) );
		add_action( DecayController::SCAN_JOB . '_now', array( $this, 'job_decay_scan' ) );

		if ( $c->has( JobScheduler::class ) ) {
			$c->get( SyncJobs::class )->register();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			\WP_CLI::add_command( 'editorialorbit analytics', new Cli\AnalyticsCommand( fn(): Container => $this->container() ) );
		}

		if ( $c->has( ExportService::class ) ) {
			$c->get( ExportService::class )->register_type( ReportsController::EXPORT_TYPE, new OpsChartExport( $c->get( OpsChartTemplates::class ) ) );
			$c->get( ExportService::class )->register_type( GoogleReportsController::CONTENT_EXPORT, new ContentReportExport( $c->get( ContentReportService::class ) ) );
			$c->get( ExportService::class )->register_type( ReportBuilder::TYPE, $c->get( ReportBuilder::class ) );
		}

		if ( $c->has( SettingsRegistry::class ) ) {
			$c->get( SettingsRegistry::class )->add_schema(
				new AnalyticsTab(
					static fn( string $kind, string $value ): ?string => $c->get( ConnectionService::class )->probe( $kind, $value ),
					static fn(): bool => $c->get( Archive::class )->available()
				)
			);
		}
	}

	/**
	 * Schedule the syncs when configured.
	 */
	public function activate(): void {
		if ( $this->container()->has( JobScheduler::class ) ) {
			$this->container()->get( SyncJobs::class )->schedule();
		}
	}

	/**
	 * Nothing: the module switcher removes the group's jobs.
	 */
	public function deactivate(): void {
	}

	/**
	 * `rest_api_init`.
	 */
	public function register_routes(): void {
		$c = $this->container();
		$c->get( ReportsController::class )->register_routes();
		$c->get( AnalyticsController::class )->register_routes();
		$c->get( GoogleReportsController::class )->register_routes();
		$c->get( SavedReportsController::class )->register_routes();
		$c->get( DecayController::class )->register_routes();
	}

	/**
	 * Keep the weekly losing-traffic scan (Monday 04:00 site time) scheduled while it's on and a
	 * provider is set up; remove it otherwise (TC-ANA-024g, 024k).
	 *
	 * @param bool $replace Drop the current schedule first.
	 */
	public function schedule_decay( bool $replace = false ): void {
		$jobs = $this->container()->has( JobScheduler::class ) ? $this->container()->get( JobScheduler::class ) : null;
		if ( null === $jobs || ! $jobs->is_ready() ) {
			return;
		}
		$settings = $this->container()->get( AnalyticsSettings::class );
		$on       = $settings->decay()['enabled'] && $settings->is_configured();
		if ( $replace || ! $on ) {
			as_unschedule_all_actions( DecayController::SCAN_JOB );
		}
		if ( ! $on || false !== as_has_scheduled_action( DecayController::SCAN_JOB ) ) {
			return;
		}
		$next = ( new \DateTimeImmutable( 'next monday 04:00', wp_timezone() ) )->getTimestamp();
		as_schedule_recurring_action( $next, WEEK_IN_SECONDS, DecayController::SCAN_JOB, array( array( 'trigger' => 'schedule' ) ), JobScheduler::group( 'analytics' ), true );
	}

	/**
	 * `eorb_decay_scan` and `eorb_decay_scan_now`.
	 *
	 * @param mixed $payload Payload.
	 */
	public function job_decay_scan( $payload = array() ): void {
		$trigger = is_array( $payload ) && 'manual' === ( $payload['trigger'] ?? '' ) ? 'manual' : 'schedule';
		$this->container()->get( DecayScanner::class )->scan( null, $trigger );
	}

	/**
	 * `post_row_actions` / `page_row_actions`: "Analytics" on published posts opens Post
	 * analytics (EO-ANA-012).
	 *
	 * @param mixed $actions Actions.
	 * @param mixed $post    Post.
	 * @return mixed
	 */
	public function row_action( $actions, $post = null ) {
		if ( ! is_array( $actions ) || ! $post instanceof \WP_Post || 'publish' !== $post->post_status || ! current_user_can( 'eorb_view_analytics' ) ) {
			return $actions;
		}
		$actions['eorb_analytics'] = sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'admin.php?page=eorb-reports&tab=post&post_id=' . $post->ID ) ),
			esc_html__( 'Analytics', 'editorialorbit' )
		);

		return $actions;
	}

	/**
	 * `eorb_dashboard_summary`: last 7 days' page views and clicks against the 7 before, the
	 * top 5 posts and when data last updated (EO-ANA-009). Null without Google.
	 *
	 * @param mixed $summary Summary.
	 * @return mixed
	 */
	public function dashboard_summary( $summary ) {
		$c = $this->container();
		if ( ! is_array( $summary ) || ! $c->get( AnalyticsSettings::class )->is_configured() || ! current_user_can( 'eorb_view_analytics' ) ) {
			return $summary;
		}
		$today   = \EditorialOrbit\Modules\Plan\Reports\ReportFilters::today();
		$filters = new \EditorialOrbit\Modules\Plan\Reports\ReportFilters( \EditorialOrbit\Modules\Plan\Reports\ReportFilters::shift( $today, -6 ), $today, 'previous' );
		$data    = $c->get( ReportsData::class );
		$user    = get_current_user_id();
		$now     = $data->totals( $filters, $user );
		$before  = $data->totals( $filters->previous() ?? $filters->with_range( \EditorialOrbit\Modules\Plan\Reports\ReportFilters::shift( $today, -13 ), \EditorialOrbit\Modules\Plan\Reports\ReportFilters::shift( $today, -7 ) ), $user );
		$top     = array();
		foreach ( $data->by_post( $filters, $user, 'pageviews', 'desc', 5 ) as $row ) {
			$post  = get_post( $row['post_id'] );
			$top[] = array(
				'post_id'   => $row['post_id'],
				'title'     => null === $post ? '' : html_entity_decode( get_the_title( $post ), ENT_QUOTES ),
				'pageviews' => $row['sums']['pageviews'],
				'url'       => admin_url( 'admin.php?page=eorb-reports&tab=post&post_id=' . $row['post_id'] ),
			);
		}
		$state = $c->get( SyncState::class )->all();
		$last  = null;
		$stat  = null;
		foreach ( (array) $state['last'] as $entry ) {
			if ( is_array( $entry ) && is_string( $entry['at'] ?? null ) && ( null === $last || $entry['at'] > $last ) ) {
				$last = $entry['at'];
				$stat = $entry['status'] ?? null;
			}
		}
		$summary['analytics'] = array(
			'pageviews_7d'     => $now['pageviews'],
			'pageviews_change' => \EditorialOrbit\Modules\Analytics\Reports\Compare::delta( $now['pageviews'], $before['pageviews'] ),
			'clicks_7d'        => $now['clicks'],
			'clicks_change'    => \EditorialOrbit\Modules\Analytics\Reports\Compare::delta( $now['clicks'], $before['clicks'] ),
			'top_posts'        => $top,
			'last_synced_at'   => null === $last ? null : \EditorialOrbit\Support\Dates::to_iso( $last ),
			'last_status'      => $stat,
			'settings_url'     => admin_url( 'admin.php?page=eorb-settings&tab=analytics' ),
		);

		return $summary;
	}

	/**
	 * `admin_enqueue_scripts`: the Reports screen's own boot data (`window.eorbReports`).
	 */
	public function reports_boot(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading the page slug only.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'eorb-reports' !== $page || ! wp_script_is( 'editorialorbit-reports', 'enqueued' ) ) {
			return;
		}
		wp_add_inline_script( 'editorialorbit-reports', 'window.eorbReports = ' . wp_json_encode( $this->reports_boot_data() ) . ';', 'before' );
	}

	/**
	 * What the Reports screen needs before its first request.
	 *
	 * @return array<string, mixed>
	 */
	public function reports_boot_data(): array {
		$c        = $this->container();
		$settings = $c->get( AnalyticsSettings::class );
		$state    = $c->get( SyncState::class )->all();
		$last     = null;
		foreach ( (array) $state['last'] as $entry ) {
			if ( is_array( $entry ) && is_string( $entry['at'] ?? null ) && ( null === $last || $entry['at'] > $last ) ) {
				$last = $entry['at'];
			}
		}
		$open = 0;
		try {
			$open = $c->get( DecayRepository::class )->counts()['open'];
		} catch ( Throwable $error ) {
			unset( $error );
		}

		return array(
			'configured'     => $settings->is_configured(),
			'connected'      => $settings->is_connected(),
			'provider'       => $settings->provider(),
			'needsReconnect' => ! empty( $state['needs_reconnect'] ),
			'canManage'      => current_user_can( 'eorb_manage_integrations' ),
			'settingsUrl'    => admin_url( 'admin.php?page=eorb-settings&tab=analytics' ),
			'lastUpdated'    => null === $last ? null : \EditorialOrbit\Support\Dates::to_iso( $last ),
			'compareDefault' => $settings->get( 'compare_default' ),
			'losingTraffic'  => $open,
		);
	}

	/**
	 * `eorb_notification_event_types`: the weekly `posts_losing_traffic` notification
	 * (notifications.md §3, EO-ANA-024). Its own switch, in-app and email on by default; Authors
	 * get it only once they switch it on themselves.
	 *
	 * @param mixed $types Event types.
	 * @return mixed
	 */
	public function event_types( $types ) {
		if ( ! is_array( $types ) ) {
			return $types;
		}
		$types['posts_losing_traffic'] = array(
			'label'          => __( 'Posts are losing traffic', 'editorialorbit' ),
			'default_in_app' => true,
			'default_email'  => true,
			'group'          => 'user',
			'email_locked'   => false,
			'preference_key' => 'posts_losing_traffic',
			'in_app'         => __( '{n} posts are losing traffic', 'editorialorbit' ),
			'subject'        => __( '{n} posts are losing traffic', 'editorialorbit' ),
			'body'           => __( 'The biggest drop is "{post}" ({change}). See the list and plan refreshes.', 'editorialorbit' ),
			'button'         => __( 'Open Losing traffic', 'editorialorbit' ),
		);

		return $types;
	}

	/**
	 * `eorb_task_rest_response`: the task page's Analytics summary (`metrics`, last 28 days
	 * against the previous 28) on `GET /tasks/{id}` or with `include[]=metrics` (EO-ANA-008).
	 *
	 * @param mixed $data    Task shape.
	 * @param mixed $task    Task.
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public function task_metrics( $data, $task = null, $request = null ) {
		if ( ! is_array( $data ) || ! $task instanceof Task || null === $task->post_id || ! current_user_can( 'eorb_view_analytics' ) ) {
			return $data;
		}
		$single  = $request instanceof \WP_REST_Request && 1 === preg_match( '#/tasks/\d+$#', $request->get_route() ) && 'GET' === $request->get_method();
		$include = $request instanceof \WP_REST_Request ? (array) $request->get_param( 'include' ) : array();
		if ( ! $single && ! in_array( 'metrics', $include, true ) ) {
			return $data;
		}
		try {
			$data['metrics'] = $this->container()->get( ContentReportService::class )->summary( (int) $task->post_id, get_current_user_id() );
		} catch ( Throwable $error ) {
			unset( $error );
		}

		return $data;
	}

	/**
	 * `admin_init`: keep the recurring syncs in place (they come back after the module is
	 * switched on again, TC-ANA-004f).
	 */
	public function keep_scheduled(): void {
		if ( $this->container()->has( JobScheduler::class ) && wp_doing_ajax() === false ) {
			$this->container()->get( SyncJobs::class )->schedule();
			$this->schedule_decay();
		}
	}

	/**
	 * `eorb_settings_saved`: a new frequency or property replaces the schedule (EO-ANA-004).
	 *
	 * @param string             $tab     Tab.
	 * @param array<int, string> $changed Changed keys.
	 * @param int                $user_id User.
	 */
	public function settings_saved( $tab, $changed = array(), $user_id = 0 ): void {
		unset( $user_id );
		if ( 'analytics' !== $tab || ! is_array( $changed ) || ! $this->container()->has( JobScheduler::class ) ) {
			return;
		}
		if ( array() !== array_intersect( $changed, array( 'frequency', 'ga4_property', 'gsc_site', 'provider' ) ) ) {
			$this->container()->get( SyncJobs::class )->schedule( true );
		}
		if ( array() !== array_intersect( $changed, array( 'decay', 'ga4_property', 'gsc_site', 'provider' ) ) ) {
			$this->schedule_decay( true );
		}
	}

	/**
	 * `admin-post.php?action=eorb_google_oauth_callback`: Google's redirect after consent.
	 */
	public function oauth_callback(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the signed `state` (HMAC, user, 10 minutes) is the CSRF check of an OAuth redirect.
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$error = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$result = '' !== $error
			? __( 'Google sign-in was cancelled.', 'editorialorbit' )
			: $this->container()->get( ConnectionService::class )->finish_oauth( get_current_user_id(), $code, $state );

		$url = admin_url( 'admin.php?page=eorb-settings&tab=analytics' );
		$url = null === $result ? add_query_arg( 'google', 'connected', $url ) : add_query_arg( 'google_error', rawurlencode( $result ), $url );

		/**
		 * Filters where the OAuth callback sends the person (tests stop the redirect here).
		 *
		 * @param string      $url    Destination.
		 * @param string|null $result Null when connected, else the reason.
		 */
		$url = (string) apply_filters( 'eorb_google_oauth_redirect', $url, $result );
		if ( '' === $url ) {
			return;
		}
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * `eorb_analytics_archive`.
	 *
	 * @param mixed $payload Payload.
	 */
	public function job_archive( $payload = array() ): void {
		if ( is_array( $payload ) ) {
			$this->container()->get( Archive::class )->write( $payload );
		}
	}

	/**
	 * The container.
	 */
	private function container(): Container {
		if ( null === $this->container ) {
			$this->container = \EditorialOrbit\Plugin::instance()->container();
		}

		return $this->container;
	}
}
