<?php
/**
 * The Image optimisation module (key `images`, default off; R60, ADR-021).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Images;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Settings\SettingsRegistry;
use EditorialOrbit\Modules\Images\Bulk\BulkOptimiser;
use EditorialOrbit\Modules\Images\Cli\ImagesCommand;
use EditorialOrbit\Modules\Images\Delivery\PictureFilter;
use EditorialOrbit\Modules\Images\Presets\FocalCarry;
use EditorialOrbit\Modules\Images\Presets\FocalCrop;
use EditorialOrbit\Modules\Images\Presets\PresetRegistry;
use EditorialOrbit\Modules\Images\Presets\Regenerator;
use EditorialOrbit\Modules\Images\Rest\FeaturedPreviewsController;
use EditorialOrbit\Modules\Images\Rest\ImagesController;
use EditorialOrbit\Modules\Images\Sites\SitePresetMapper;
use EditorialOrbit\Modules\Library\Usage\UsageRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Sites\SiteRepository;
use EditorialOrbit\Modules\Workflows\Editor\FeaturedImage\FeaturedImageService;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Resizes, strips, compresses and converts uploads on this server, serves versions with
 * `<picture>`, and manages image sizes, focal points, Optimise existing images and Restore
 * original (images.md). All of it is part of the one plugin (ADR-024): no tier checks. Turning
 * the module off stops processing and `<picture>` output; files and settings stay.
 */
final class ImagesServiceProvider implements ServiceProvider {

	public const MODULE = 'images';

	public const CAPABILITY_JOB = 'eorb_img_capability_refresh';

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

		$container->singleton( Capabilities::class, static fn(): Capabilities => new Capabilities() );
		$container->singleton( ImagesSettings::class, static fn( Container $c ): ImagesSettings => new ImagesSettings( $c->get( Capabilities::class ) ) );
		$container->singleton( Encoder::class, static fn( Container $c ): Encoder => new Encoder( $c->get( ImagesSettings::class ) ) );
		$container->singleton( SvgSanitizer::class, static fn(): SvgSanitizer => new SvgSanitizer() );
		$container->singleton( ImageRepository::class, static fn(): ImageRepository => new ImageRepository() );
		$container->singleton(
			UploadPolicy::class,
			static fn( Container $c ): UploadPolicy => new UploadPolicy( $c->get( ImagesSettings::class ), $c->get( Capabilities::class ), $c->get( SvgSanitizer::class ) )
		);
		$container->singleton(
			HeicConverter::class,
			static fn( Container $c ): HeicConverter => new HeicConverter( $c->get( ImagesSettings::class ), $c->get( Capabilities::class ) )
		);
		$container->singleton(
			VersionWriter::class,
			static fn( Container $c ): VersionWriter => new VersionWriter( $c->get( ImagesSettings::class ), $c->get( Encoder::class ) )
		);
		$container->singleton(
			Pipeline::class,
			static fn( Container $c ): Pipeline => new Pipeline(
				$c->get( ImagesSettings::class ),
				$c->get( Capabilities::class ),
				$c->get( Encoder::class ),
				$c->get( VersionWriter::class ),
				$opt( $c, JobScheduler::class )
			)
		);
		$container->singleton(
			Optimiser::class,
			static fn( Container $c ): Optimiser => new Optimiser( $c->get( Pipeline::class ), $opt( $c, ActivityLogger::class ) )
		);
		$container->singleton( PresetRegistry::class, static fn( Container $c ): PresetRegistry => new PresetRegistry( $c->get( ImagesSettings::class ) ) );
		$container->singleton(
			Regenerator::class,
			static fn( Container $c ): Regenerator => new Regenerator(
				$c->get( VersionWriter::class ),
				$c->get( Pipeline::class ),
				static fn(): array => $c->get( Pipeline::class )->wanted_formats( $c->get( ImagesSettings::class )->get() ),
				$c->get( ImageRepository::class ),
				$opt( $c, JobScheduler::class )
			)
		);
		$container->singleton(
			BulkOptimiser::class,
			static fn( Container $c ): BulkOptimiser => new BulkOptimiser(
				$c->get( Optimiser::class ),
				$c->get( ImageRepository::class ),
				$c->get( ImagesSettings::class ),
				$opt( $c, JobScheduler::class )
			)
		);
		$container->singleton( PictureFilter::class, static fn( Container $c ): PictureFilter => new PictureFilter( $c->get( ImagesSettings::class ) ) );
		$container->singleton(
			SitePresetMapper::class,
			static fn( Container $c ): SitePresetMapper => new SitePresetMapper(
				static fn() => $c->has( SiteRepository::class ) ? $c->get( SiteRepository::class ) : null
			)
		);
		$container->singleton(
			ImagesController::class,
			static fn( Container $c ): ImagesController => new ImagesController(
				$c->get( Capabilities::class ),
				$c->get( PresetRegistry::class ),
				$c->get( Regenerator::class ),
				$c->get( BulkOptimiser::class ),
				$c->get( Optimiser::class ),
				$c->get( ImageRepository::class )
			)
		);
		$container->singleton( FocalCarry::class, static fn( Container $c ): FocalCarry => new FocalCarry( $c->get( Regenerator::class ) ) );
		$container->singleton(
			FeaturedPreviewsController::class,
			static fn( Container $c ): FeaturedPreviewsController => new FeaturedPreviewsController(
				$c->get( PresetRegistry::class ),
				$c->get( SitePresetMapper::class ),
				static fn(): array => array(
					$c->has( TaskRepository::class ) ? $c->get( TaskRepository::class ) : null,
					$c->has( FeaturedImageService::class ) ? $c->get( FeaturedImageService::class ) : null,
					$c->has( UsageRepository::class ) ? $c->get( UsageRepository::class ) : new UsageRepository(),
				)
			)
		);
		$container->singleton(
			ImagesAssets::class,
			static fn( Container $c ): ImagesAssets => new ImagesAssets( static fn() => $c->has( AssetLoader::class ) ? $c->get( AssetLoader::class ) : null )
		);
	}

	/**
	 * Add the hooks.
	 */
	public function boot(): void {
		if ( null === $this->container ) {
			return;
		}
		$c = $this->container;

		if ( $c->has( SettingsRegistry::class ) ) {
			$c->get( SettingsRegistry::class )->add_schema( new ImagesTab( $c->get( ImagesSettings::class ), $c->get( Capabilities::class ) ) );
		}

		// The conflict check runs in ImagesGuard (always loaded); while one is active nothing here runs.
		if ( null !== ConflictDetector::active() ) {
			return;
		}

		$c->get( UploadPolicy::class )->register();
		$c->get( HeicConverter::class )->register();
		$c->get( Encoder::class )->register();
		$c->get( Pipeline::class )->register();
		$c->get( PresetRegistry::class )->register();
		( new FocalCrop() )->register();
		$c->get( FocalCarry::class )->register();
		( new SvgSupport() )->register();
		$c->get( Regenerator::class )->register();
		$c->get( BulkOptimiser::class )->register();
		$c->get( PictureFilter::class )->register();
		$c->get( SitePresetMapper::class )->register();
		$c->get( ImagesAssets::class )->register();

		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( self::CAPABILITY_JOB, array( $this, 'refresh_capabilities' ) );
		add_action( 'upgrader_process_complete', array( $this, 'refresh_capabilities' ) );

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( WP_CLI::class ) ) {
			WP_CLI::add_command(
				'editorialorbit images',
				new ImagesCommand(
					static fn() => $c->get( BulkOptimiser::class ),
					static fn() => $c->get( ImageRepository::class )
				)
			);
		}
	}

	/**
	 * Register the REST routes.
	 */
	public function register_routes(): void {
		if ( null !== $this->container && $this->container->has( ImagesController::class ) ) {
			$this->container->get( ImagesController::class )->register_routes();
		}
		if ( null !== $this->container && $this->container->has( FeaturedPreviewsController::class ) ) {
			$this->container->get( FeaturedPreviewsController::class )->register_routes();
		}
	}

	/**
	 * `eorb_img_capability_refresh` and `upgrader_process_complete`.
	 */
	public function refresh_capabilities(): void {
		if ( null !== $this->container ) {
			$this->container->get( Capabilities::class )->refresh();
		}
	}

	/**
	 * Schedule the daily capability check and run it once now.
	 */
	public function activate(): void {
		if ( null === $this->container ) {
			return;
		}
		if ( $this->container->has( JobScheduler::class ) ) {
			$this->container->get( JobScheduler::class )->schedule_daily( self::CAPABILITY_JOB, '04:10', self::MODULE );
		}
		$this->container->get( Capabilities::class )->refresh();
	}

	/**
	 * Nothing to undo: files, settings and versions stay (EO-IMG-001).
	 */
	public function deactivate(): void {}
}
