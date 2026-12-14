<?php
/**
 * The Library module (key `library`): folders, labels, collections, rights and expiry,
 * duplicates, usage, the usage report and archive (EO-LIB-001…010).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Library;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Exports\ExportRepository;
use EditorialOrbit\Core\Exports\ExportService;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Labels\LabelTypeRegistry;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Modules\Library\Archive\ArchiveService;
use EditorialOrbit\Modules\Library\Assets\AssetMetaRepository;
use EditorialOrbit\Modules\Library\Collections\CollectionRepository;
use EditorialOrbit\Modules\Library\Collections\CollectionService;
use EditorialOrbit\Modules\Library\Duplicates\DuplicateService;
use EditorialOrbit\Modules\Library\Folders\FolderService;
use EditorialOrbit\Modules\Library\Folders\FolderTaxonomy;
use EditorialOrbit\Modules\Library\Folders\MediaModalFilters;
use EditorialOrbit\Modules\Library\Jobs\ExpiryCheckJob;
use EditorialOrbit\Modules\Library\Rest\AssetsController;
use EditorialOrbit\Modules\Library\Rest\CollectionsController;
use EditorialOrbit\Modules\Library\Rest\DuplicatesController;
use EditorialOrbit\Modules\Library\Rest\FoldersController;
use EditorialOrbit\Modules\Library\Rest\UsageReportController;
use EditorialOrbit\Modules\Library\Rights\NoExpiredAssetsRule;
use EditorialOrbit\Modules\Library\Rights\RightsService;
use EditorialOrbit\Modules\Library\Usage\UsageIndexer;
use EditorialOrbit\Modules\Library\Usage\UsageReport;
use EditorialOrbit\Modules\Library\Usage\UsageRepository;
use EditorialOrbit\Providers\ProviderRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Loaded by the module loader when `library` is on. Every Library feature is part of this one
 * module (ADR-024: no Pro split, R450). When the module is off nothing is hooked: the media
 * screens are WordPress's own, the routes are gone, and folders, collections, rights, hashes
 * and usage stay in the database (LIB rule 3).
 */
final class LibraryServiceProvider implements ServiceProvider {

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

		$container->singleton( AssetMetaRepository::class, static fn(): AssetMetaRepository => new AssetMetaRepository() );
		$container->singleton( UsageRepository::class, static fn(): UsageRepository => new UsageRepository() );
		$container->singleton( CollectionRepository::class, static fn(): CollectionRepository => new CollectionRepository() );
		$container->singleton( FolderService::class, static fn(): FolderService => new FolderService() );
		$container->singleton( RightsService::class, static fn( Container $c ): RightsService => new RightsService( $c->get( AssetMetaRepository::class ) ) );
		$container->singleton(
			MediaModalFilters::class,
			static fn( Container $c ): MediaModalFilters => new MediaModalFilters( $c->get( FolderService::class ), $c->get( AssetMetaRepository::class ) )
		);
		$container->singleton(
			AssetLabels::class,
			static fn( Container $c ): AssetLabels => new AssetLabels( $c->get( LabelTypeRegistry::class ), $c->get( AssetMetaRepository::class ) )
		);
		$container->singleton(
			ArchiveService::class,
			static fn( Container $c ): ArchiveService => new ArchiveService( $c->get( AssetMetaRepository::class ), $c->has( ActivityLogger::class ) ? $c->get( ActivityLogger::class ) : null )
		);
		$container->singleton(
			UsageIndexer::class,
			static fn( Container $c ): UsageIndexer => new UsageIndexer( $c->get( UsageRepository::class ), $c->get( JobScheduler::class ) )
		);
		$container->singleton(
			UsageReport::class,
			static fn( Container $c ): UsageReport => new UsageReport( $c->get( AssetMetaRepository::class ), $c->get( FolderService::class ) )
		);
		$container->singleton(
			DuplicateService::class,
			static fn( Container $c ): DuplicateService => new DuplicateService(
				$c->get( AssetMetaRepository::class ),
				$c->get( UsageRepository::class ),
				$c->get( JobScheduler::class ),
				$c->has( ActivityLogger::class ) ? $c->get( ActivityLogger::class ) : null
			)
		);
		$container->singleton(
			CollectionService::class,
			static fn( Container $c ): CollectionService => new CollectionService(
				$c->get( CollectionRepository::class ),
				$c->get( ExportService::class ),
				$c->get( ExportRepository::class ),
				$c->get( AssetMetaRepository::class ),
				$c->get( ProviderRegistry::class )
			)
		);
		$container->singleton(
			ExpiryCheckJob::class,
			static fn( Container $c ): ExpiryCheckJob => new ExpiryCheckJob(
				$c->get( AssetMetaRepository::class ),
				$c->get( UsageRepository::class ),
				$c->get( JobScheduler::class ),
				$c->has( Notifier::class ) ? $c->get( Notifier::class ) : null
			)
		);

		$container->singleton( FoldersController::class, static fn( Container $c ): FoldersController => new FoldersController( $c->get( FolderService::class ) ) );
		$container->singleton(
			AssetsController::class,
			static fn( Container $c ): AssetsController => new AssetsController(
				$c->get( FolderService::class ),
				$c->get( AssetMetaRepository::class ),
				$c->get( AssetLabels::class ),
				$c->get( RightsService::class ),
				$c->get( UsageRepository::class ),
				$c->get( ArchiveService::class )
			)
		);
		$container->singleton( CollectionsController::class, static fn( Container $c ): CollectionsController => new CollectionsController( $c->get( CollectionService::class ), $c->get( CollectionRepository::class ) ) );
		$container->singleton( DuplicatesController::class, static fn( Container $c ): DuplicatesController => new DuplicatesController( $c->get( DuplicateService::class ), $c->get( AssetMetaRepository::class ) ) );
		$container->singleton( UsageReportController::class, static fn( Container $c ): UsageReportController => new UsageReportController( $c->get( UsageReport::class ), $c->get( ExportService::class ) ) );
	}

	/**
	 * Hook everything.
	 */
	public function boot(): void {
		$c = $this->container();

		if ( did_action( 'init' ) ) {
			FolderTaxonomy::register();
		} else {
			add_action( 'init', array( FolderTaxonomy::class, 'register' ), 0 );
		}

		// The services need the database, so they hook in on `init` (or now, when it has run).
		if ( did_action( 'init' ) ) {
			$this->boot_services();
		} else {
			add_action( 'init', array( $this, 'boot_services' ), 1 );
		}

		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'eorb_checklist_rules', array( $this, 'checklist_rules' ) );
		add_action( 'deleted_post', array( $this, 'forget_attachment' ), 20 );
		add_action( 'wp_enqueue_media', array( $this, 'enqueue_media_folders' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_library_media' ) );
		add_action( 'load-upload.php', 'wp_enqueue_media' ); // The list view doesn't load the media scripts; the folder tree needs them.
		add_filter( 'wp_prepare_attachment_for_js', array( $this, 'attachment_js' ), 10, 2 );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_block_editor' ) );
		add_action( 'admin_init', array( $this, 'start_backfills' ) );
	}

	/**
	 * Hook the services (`init`).
	 */
	public function boot_services(): void {
		$c = $this->container();
		$c->get( MediaModalFilters::class )->boot();
		$c->get( AssetLabels::class )->boot();
		$c->get( UsageIndexer::class )->boot();
		$c->get( DuplicateService::class )->boot();
		$c->get( CollectionService::class )->boot();
		$c->get( ExpiryCheckJob::class )->boot();
		$c->get( ExportService::class )->register_type( 'asset_usage', $c->get( UsageReport::class ) );
	}

	/**
	 * Nothing to install: the tables come with the schema.
	 */
	public function activate(): void {}

	/**
	 * Data is kept when the module is off (LIB rule 3).
	 */
	public function deactivate(): void {}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$c = $this->container();
		foreach ( array( FoldersController::class, AssetsController::class, CollectionsController::class, DuplicatesController::class, UsageReportController::class ) as $controller ) {
			$c->get( $controller )->register_routes();
		}

		// The rights expiry on `/wp/v2/media`, for the expired-image badge and warning in both editors (EO-LIB-005, EO-LIB-010).
		register_rest_field(
			'attachment',
			'eorb_expiry',
			array(
				'get_callback' => array( $this, 'rest_expiry' ),
				'schema'       => array(
					'description' => __( 'Rights expiry of the file; null without an expiry date or without upload_files.', 'editorialorbit' ),
					'type'        => array( 'object', 'null' ),
					'context'     => array( 'view', 'edit' ),
					'readonly'    => true,
					'properties'  => array(
						'expires_on' => array( 'type' => 'string' ),
						'expired'    => array( 'type' => 'boolean' ),
						'state'      => array( 'type' => array( 'string', 'null' ) ),
						'days'       => array( 'type' => array( 'integer', 'null' ) ),
					),
				),
			)
		);
	}

	/**
	 * `eorb_expiry` on an attachment in `/wp/v2/media`: only people who can upload files see it.
	 *
	 * @param mixed $item Prepared attachment.
	 * @return array<string, mixed>|null
	 */
	public function rest_expiry( $item ): ?array {
		$id = is_array( $item ) && isset( $item['id'] ) ? (int) $item['id'] : 0;
		if ( $id <= 0 || ! current_user_can( 'upload_files' ) ) {
			return null;
		}

		return $this->container()->get( RightsService::class )->editor_expiry( $id );
	}

	/**
	 * `eorb_checklist_rules`: "No expired files" (EO-LIB-005).
	 *
	 * @param mixed $rules Rules.
	 * @return mixed
	 */
	public function checklist_rules( $rules ) {
		$rules                      = is_array( $rules ) ? $rules : array();
		$rules['no_expired_assets'] = NoExpiredAssetsRule::class;

		return $rules;
	}

	/**
	 * `deleted_post`: drop an attachment's Library row (after Storage queued its remote delete).
	 *
	 * @param mixed $post_id Post.
	 */
	public function forget_attachment( $post_id ): void {
		if ( is_numeric( $post_id ) && ! get_post( (int) $post_id ) ) {
			$this->container()->get( AssetMetaRepository::class )->delete( (int) $post_id );
		}
	}

	/**
	 * Start the one-off hashing and usage scans once, from an admin request.
	 */
	public function start_backfills(): void {
		if ( wp_doing_ajax() || ! current_user_can( 'upload_files' ) ) {
			return;
		}
		$this->container()->get( DuplicateService::class )->start_backfill();
		$this->container()->get( UsageIndexer::class )->start_scan();
	}

	/**
	 * The media frame on the Library screen (Collections › Add files, SCR-LIB-02), and the
	 * folder pane on the Media Library's list view, where WordPress doesn't call
	 * `wp_enqueue_media()` (SCR-LIB-06, TC-LIB-001).
	 *
	 * @param mixed $hook_suffix The admin page.
	 */
	public function enqueue_library_media( $hook_suffix = '' ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading the page slug only.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'eorb-library' === $page && current_user_can( 'upload_files' ) ) {
			wp_enqueue_media();
		}
		if ( 'upload.php' === $hook_suffix && ! did_action( 'wp_enqueue_media' ) ) {
			$this->enqueue_media_folders();
		}
	}

	/**
	 * `wp_prepare_attachment_for_js`: the file's folder, so the media grid can move files exactly,
	 * and its rights expiry (`eorb_expiry`), so the editors warn when an expired file is inserted
	 * (EO-LIB-005 AC3).
	 *
	 * @param mixed $response   Attachment data.
	 * @param mixed $attachment Attachment.
	 * @return mixed
	 */
	public function attachment_js( $response, $attachment ) {
		if ( is_array( $response ) && $attachment instanceof \WP_Post ) {
			$response['eorb_folder'] = $this->container()->get( FolderService::class )->folder_of( $attachment->ID );
			$response['eorb_expiry'] = $this->container()->get( RightsService::class )->editor_expiry( $attachment->ID );
		}

		return $response;
	}

	/**
	 * `enqueue_block_editor_assets`: the expired-image badge on Image blocks and the warning when an
	 * expired file is inserted (EO-LIB-005 AC3, EO-LIB-010, TC-LIB-005e).
	 */
	public function enqueue_block_editor(): void {
		if ( ! is_admin() || ! current_user_can( 'upload_files' ) ) {
			return;
		}
		$c = $this->container();
		if ( $c->has( AssetLoader::class ) ) {
			$c->get( AssetLoader::class )->enqueue_entry( 'library-editor' );
		}
	}

	/**
	 * `wp_enqueue_media`: the folder tree for the Media Library and every media modal (SCR-LIB-01, SCR-LIB-06).
	 */
	public function enqueue_media_folders(): void {
		if ( ! is_admin() || ! current_user_can( 'upload_files' ) ) {
			return;
		}
		$c = $this->container();
		if ( ! $c->has( AssetLoader::class ) || ! $c->get( AssetLoader::class )->enqueue_entry( 'media-folders' ) ) {
			return;
		}

		global $pagenow;
		wp_add_inline_script(
			'editorialorbit-media-folders',
			'window.editorialOrbitMediaFolders = ' . wp_json_encode(
				array(
					'canManage'  => current_user_can( 'eorb_manage_library' ),
					'canArchive' => current_user_can( 'eorb_archive_assets' ),
					'screen'     => 'upload.php' === $pagenow ? 'library' : 'modal',
					'mode'       => 'upload.php' === $pagenow ? get_user_option( 'media_library_mode' ) : 'grid',
					'libraryUrl' => admin_url( 'admin.php?page=eorb-library' ),
					'statuses'   => $c->get( AssetMetaRepository::class )->status_counts(
						current_datetime()->format( 'Y-m-d' ),
						current_datetime()->modify( '+' . MediaModalFilters::EXPIRING_DAYS . ' days' )->format( 'Y-m-d' )
					),
					'labels'     => array_map(
						static fn( $type ): array => array(
							'taxonomy' => $type->taxonomy,
							'name'     => $type->name,
						),
						$c->get( AssetLabels::class )->types()
					),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * The container, set by register().
	 *
	 * @throws \LogicException Before register().
	 */
	private function container(): Container {
		if ( null === $this->container ) {
			throw new \LogicException( 'LibraryServiceProvider::register() must run first.' );
		}

		return $this->container;
	}
}
