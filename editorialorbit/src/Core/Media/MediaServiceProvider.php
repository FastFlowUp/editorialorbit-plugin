<?php
/**
 * Core media services: add an image from a link and edit image versions (R66, M1-T134, M1-T135).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Media;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Jobs\CleanupJob;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Media\Rest\RemoteMediaController;
use EditorialOrbit\Core\Security\ExternalRequests;
use EditorialOrbit\Core\ServiceProvider;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * A child of SecurityServiceProvider, so it works whichever modules are on. boot() only adds
 * hooks; every callback resolves its services from the container when it runs. The
 * `POST /images/{id}/edit` route lives with the featured image (Workflows), because it can move
 * a task's featured image; ImageVersionService itself is core.
 */
final class MediaServiceProvider implements ServiceProvider {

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

		$container->singleton( AddressGuard::class, static fn(): AddressGuard => new AddressGuard() );
		$container->singleton( RemoteMediaStore::class, static fn(): RemoteMediaStore => new RemoteMediaStore() );
		$container->singleton(
			RemoteMediaFetcher::class,
			static fn( Container $c ): RemoteMediaFetcher => new RemoteMediaFetcher(
				$c->get( AddressGuard::class ),
				$c->get( RemoteMediaStore::class ),
				$c->get( ActivityLogger::class ),
				$c->get( JobScheduler::class ),
				$c->get( ExternalRequests::class )
			)
		);
		$container->singleton( ImageVersionService::class, static fn( Container $c ): ImageVersionService => new ImageVersionService( $c->get( ActivityLogger::class ) ) );
		$container->singleton( RemoteMediaController::class, static fn( Container $c ): RemoteMediaController => new RemoteMediaController( $c->get( RemoteMediaFetcher::class ) ) );
	}

	/**
	 * Hook the routes, the cleanup jobs and the History labels.
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( RemoteMediaFetcher::CLEANUP_HOOK, array( $this, 'run_cleanup' ) );
		add_action( CleanupJob::HOOK, array( $this, 'run_sweep' ), 20 );
		add_filter( 'eorb_activity_labels', array( $this, 'activity_labels' ) );
	}

	/**
	 * `rest_api_init`.
	 */
	public function register_routes(): void {
		$this->container()->get( RemoteMediaController::class )->register_routes();
	}

	/**
	 * `eorb_remote_media_cleanup`: delete one preview that wasn't imported.
	 *
	 * @param mixed $payload `{token}`.
	 */
	public function run_cleanup( $payload = array() ): void {
		$this->container()->get( RemoteMediaFetcher::class )->cleanup( is_array( $payload ) ? $payload : array() );
	}

	/**
	 * `eorb_cleanup` (after the core sweep): delete temporary files older than an hour.
	 */
	public function run_sweep(): void {
		try {
			$this->container()->get( RemoteMediaFetcher::class )->sweep();
		} catch ( Throwable $error ) {
			unset( $error ); // The next daily run tries again.
		}
	}

	/**
	 * `eorb_activity_labels`: History words for the media entries.
	 *
	 * @param mixed $labels Action => label.
	 * @return mixed
	 */
	public function activity_labels( $labels ) {
		if ( ! is_array( $labels ) ) {
			return $labels;
		}

		return $labels + array(
			RemoteMediaFetcher::ACTIVITY  => __( 'Got an image from a link', 'editorialorbit' ),
			ImageVersionService::ACTIVITY => __( 'Saved an edited image as a new version', 'editorialorbit' ),
		);
	}

	/**
	 * Nothing to install: the temporary folder is made on first use.
	 */
	public function activate(): void {}

	/**
	 * Nothing to undo.
	 */
	public function deactivate(): void {}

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
