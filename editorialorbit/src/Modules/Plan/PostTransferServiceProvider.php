<?php
/**
 * Import and export of posts (EO-PLAN-042, SCR-SET-20): the `posts` export type (CSV and
 * WXR), the CSV import with its dry run and job, and their routes.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Exports\ExportService;
use EditorialOrbit\Core\Fields\FieldValues;
use EditorialOrbit\Core\Fields\TaskFields;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Labels\LabelTypeRegistry;
use EditorialOrbit\Core\Media\RemoteMediaFetcher;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;
use EditorialOrbit\Modules\Plan\Campaigns\TaskCampaigns;
use EditorialOrbit\Modules\Plan\Labels\TaskLabels;
use EditorialOrbit\Modules\Plan\Rest\PostTransferController;
use EditorialOrbit\Modules\Plan\Tasks\PostLinker;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskService;
use EditorialOrbit\Modules\Plan\Transfer\PostColumns;
use EditorialOrbit\Modules\Plan\Transfer\PostImporter;
use EditorialOrbit\Modules\Plan\Transfer\PostImportService;
use EditorialOrbit\Modules\Plan\Transfer\PostImportStore;
use EditorialOrbit\Modules\Plan\Transfer\PostsExport;

defined( 'ABSPATH' ) || exit;

/**
 * Added by PlanServiceProvider. Custom fields, campaigns, labels and images from links are
 * optional: each is looked up in the container when used, so a module that is off only hides
 * its columns.
 */
final class PostTransferServiceProvider implements ServiceProvider {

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

		$container->singleton(
			PostColumns::class,
			static fn( Container $c ): PostColumns => new PostColumns(
				static fn(): ?FieldValues => $opt( $c, FieldValues::class ),
				static fn(): array => $c->has( LabelTypeRegistry::class ) && $c->has( TaskLabels::class ) ? $c->get( TaskLabels::class )->types() : array(),
				static fn(): ?CampaignRepository => $opt( $c, CampaignRepository::class ),
				$c->get( TaskRepository::class )
			)
		);
		$container->singleton(
			PostsExport::class,
			static fn( Container $c ): PostsExport => new PostsExport( $c->get( PostColumns::class ), $c->get( TaskRepository::class ) )
		);
		$container->singleton( PostImportStore::class, static fn(): PostImportStore => new PostImportStore() );
		$container->singleton(
			PostImporter::class,
			static fn( Container $c ): PostImporter => new PostImporter(
				$c->get( PostColumns::class ),
				$c->get( TaskRepository::class ),
				$c->get( StatusRegistry::class ),
				$c->get( PostLinker::class ),
				$c->get( TaskService::class ),
				$c->get( ActivityLogger::class ),
				static fn(): ?TaskFields => $opt( $c, TaskFields::class ),
				static fn(): ?TaskCampaigns => $opt( $c, TaskCampaigns::class ),
				static fn(): ?RemoteMediaFetcher => $opt( $c, RemoteMediaFetcher::class )
			)
		);
		$container->singleton(
			PostImportService::class,
			static fn( Container $c ): PostImportService => new PostImportService(
				$c->get( PostImportStore::class ),
				$c->get( PostImporter::class ),
				$c->get( ActivityLogger::class ),
				static fn(): ?JobScheduler => $opt( $c, JobScheduler::class )
			)
		);
		$container->singleton(
			PostTransferController::class,
			static fn( Container $c ): PostTransferController => new PostTransferController(
				$c->get( PostColumns::class ),
				$c->get( PostsExport::class ),
				$c->get( PostImportService::class ),
				$c->get( PostImporter::class ),
				$c->get( ExportService::class ),
				$c->get( ActivityLogger::class )
			)
		);
	}

	/**
	 * Hook the routes, the job, the export type, the cleanup and the activity labels.
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( PostImportService::JOB, array( $this, 'run_job' ) );
		add_action( 'eorb_cleanup', array( $this, 'cleanup' ) );
		add_filter( 'eorb_activity_labels', array( $this, 'activity_labels' ) );

		$container = $this->container();
		if ( $container->has( ExportService::class ) ) {
			$container->get( ExportService::class )->register_type( PostsExport::TYPE, $container->get( PostsExport::class ) );
		}
	}

	/**
	 * Nothing to install.
	 */
	public function activate(): void {}

	/**
	 * Nothing to undo.
	 */
	public function deactivate(): void {}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$this->container()->get( PostTransferController::class )->register_routes();
	}

	/**
	 * `eorb_posts_import`.
	 *
	 * @param mixed $payload `{import_id}`.
	 */
	public function run_job( $payload ): void {
		$this->container()->get( PostImportService::class )->run_job( is_array( $payload ) ? $payload : array() );
	}

	/**
	 * Part of the daily `eorb_cleanup`: imports older than a week.
	 */
	public function cleanup(): void {
		$this->container()->get( PostImportService::class )->cleanup();
	}

	/**
	 * `eorb_activity_labels`.
	 *
	 * @param mixed $labels Action → label.
	 * @return mixed
	 */
	public function activity_labels( $labels ) {
		if ( ! is_array( $labels ) ) {
			return $labels;
		}

		return $labels + array(
			'post.imported'         => __( 'Imported a post from a spreadsheet', 'editorialorbit' ),
			'post_import.started'   => __( 'Started a posts import', 'editorialorbit' ),
			'post_import.finished'  => __( 'Finished a posts import', 'editorialorbit' ),
			'post_export.requested' => __( 'Exported posts', 'editorialorbit' ),
		);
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
