<?php
/**
 * The Storage & CDN module (key `storage`, off by default, needs Library): S3-compatible
 * offload with the site's own keys and CDN URL rewrite (EO-STO-001…010).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Storage;

use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Settings\SettingsRegistry;
use EditorialOrbit\Core\Settings\SettingsRepository;
use EditorialOrbit\Modules\Library\Assets\AssetMetaRepository;
use EditorialOrbit\Modules\Storage\Cdn\CdnRewriter;
use EditorialOrbit\Modules\Storage\Cli\StorageCommand;
use EditorialOrbit\Modules\Storage\Jobs\BulkOffloadJob;
use EditorialOrbit\Modules\Storage\Jobs\CopyBackJob;
use EditorialOrbit\Modules\Storage\Offload\AttachmentHooks;
use EditorialOrbit\Modules\Storage\Offload\OffloadService;
use EditorialOrbit\Modules\Storage\Rest\StorageController;
use EditorialOrbit\Modules\Storage\S3\S3CompatibleProvider;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Loaded by the module loader when `storage` is on. When it is off nothing is hooked: uploads
 * stay local, URLs are local again, the routes are gone and `eorb_assets_meta` is kept (STO rule 5).
 * ADR-024: free and unlocked (BYOK); nothing here talks to editorialorbit.com.
 */
final class StorageServiceProvider implements ServiceProvider {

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

		if ( ! $container->has( AssetMetaRepository::class ) ) {
			$container->singleton( AssetMetaRepository::class, static fn(): AssetMetaRepository => new AssetMetaRepository() );
		}
		if ( ! $container->has( StorageGuard::class ) ) {
			$guard = new StorageGuard();
			$guard->register( $container );
		}

		$container->singleton( StorageService::class, static fn( Container $c ): StorageService => new StorageService( $c->get( SettingsRepository::class ), $c->get( StorageGuard::class ) ) );
		$container->singleton(
			OffloadService::class,
			static fn( Container $c ): OffloadService => new OffloadService(
				$c->get( StorageService::class ),
				$c->get( AssetMetaRepository::class ),
				$c->get( JobScheduler::class ),
				$c->has( Notifier::class ) ? $c->get( Notifier::class ) : null
			)
		);
		$container->singleton( AttachmentHooks::class, static fn( Container $c ): AttachmentHooks => new AttachmentHooks( $c->get( OffloadService::class ), $c->get( StorageService::class ) ) );
		$container->singleton( CdnRewriter::class, static fn( Container $c ): CdnRewriter => new CdnRewriter( $c->get( StorageService::class ), $c->get( AssetMetaRepository::class ) ) );
		$container->singleton( BulkOffloadJob::class, static fn( Container $c ): BulkOffloadJob => new BulkOffloadJob( $c->get( JobScheduler::class ), $c->get( AssetMetaRepository::class ), $c->get( OffloadService::class ) ) );
		$container->singleton( CopyBackJob::class, static fn( Container $c ): CopyBackJob => new CopyBackJob( $c->get( JobScheduler::class ), $c->get( AssetMetaRepository::class ), $c->get( OffloadService::class ), $c ) );
		$container->singleton(
			StorageController::class,
			static fn( Container $c ): StorageController => new StorageController(
				$c->get( StorageService::class ),
				$c->get( AssetMetaRepository::class ),
				$c->get( OffloadService::class ),
				$c->get( BulkOffloadJob::class ),
				$c->get( CopyBackJob::class )
			)
		);
	}

	/**
	 * Hook everything.
	 */
	public function boot(): void {
		$c = $this->container();

		if ( $c->has( SettingsRegistry::class ) ) {
			$c->get( SettingsRegistry::class )->add_schema( new StorageTab() );
		}

		$c->get( AttachmentHooks::class )->boot();
		$c->get( CdnRewriter::class )->boot();

		add_action( BulkOffloadJob::HOOK, array( $c->get( BulkOffloadJob::class ), 'run' ) );
		add_action( CopyBackJob::HOOK, array( $c->get( CopyBackJob::class ), 'run' ) );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'eorb_storage_providers', array( $this, 'storage_providers' ) );
		add_filter( 'eorb_cdn_rewriters', array( $this, 'cdn_rewriters' ) );
		add_action( 'eorb_daily_digest_run', array( $this, 'digest' ), 10, 2 );
		add_action( 'eorb_storage_conflict_changed', array( $this, 'conflict_changed' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_settings' ), 20 );

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( WP_CLI::class ) ) {
			WP_CLI::add_command(
				'editorialorbit storage',
				new StorageCommand( $c->get( BulkOffloadJob::class ), $c->get( CopyBackJob::class ), $c->get( StorageController::class ) )
			);
		}
	}

	/**
	 * Nothing to install.
	 */
	public function activate(): void {}

	/**
	 * Data is kept when the module is off.
	 */
	public function deactivate(): void {}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$this->container()->get( StorageController::class )->register_routes();
	}

	/**
	 * `eorb_storage_providers`: the S3-compatible provider, plus Cloud listed for later.
	 *
	 * @param mixed $providers Providers.
	 * @return mixed
	 */
	public function storage_providers( $providers ) {
		$providers                             = is_array( $providers ) ? $providers : array();
		$providers[ S3CompatibleProvider::ID ] = fn(): S3CompatibleProvider => $this->container()->get( StorageService::class )->provider();

		return $providers;
	}

	/**
	 * `eorb_cdn_rewriters`.
	 *
	 * @param mixed $rewriters Rewriters.
	 * @return mixed
	 */
	public function cdn_rewriters( $rewriters ) {
		$rewriters             = is_array( $rewriters ) ? $rewriters : array();
		$rewriters['cdn_host'] = fn(): CdnRewriter => $this->container()->get( CdnRewriter::class );

		return $rewriters;
	}

	/**
	 * `eorb_daily_digest_run`: one `storage_errors` alert for errors not yet reported (EO-STO-008).
	 *
	 * @param mixed $date     Date.
	 * @param mixed $notifier Notifier.
	 */
	public function digest( $date, $notifier ): void {
		unset( $date );
		if ( ! $notifier instanceof Notifier ) {
			return;
		}
		$rows = $this->container()->get( AssetMetaRepository::class )->take_unnotified_errors( OffloadService::MAX_ATTEMPTS );
		if ( array() === $rows ) {
			return;
		}

		$lines = array_map(
			static fn( array $row ): string => sprintf( '%1$s: %2$s', get_the_title( (int) $row['attachment_id'] ), (string) $row['last_error'] ),
			$rows
		);
		$notifier->notify(
			'storage_errors',
			$notifier->users_with_capability( 'eorb_manage_integrations' ),
			array(
				'actor_id'    => 0,
				'object_type' => 'attachment',
				'object_id'   => (int) $rows[0]['attachment_id'],
				'capability'  => 'eorb_manage_integrations',
				'link'        => 'admin.php?page=eorb-settings&tab=storage',
				'vars'        => array(
					'n'       => (string) count( $rows ),
					'details' => implode( "\n", $lines ),
				),
			)
		);
	}

	/**
	 * Resume: queue what the WP Offload Media pause held back (EO-STO-010).
	 *
	 * @param mixed $paused Whether it is now paused.
	 */
	public function conflict_changed( $paused ): void {
		if ( $paused ) {
			return;
		}
		$c = $this->container();
		foreach ( $c->get( AssetMetaRepository::class )->in_state( 'paused' ) as $id ) {
			$c->get( OffloadService::class )->queue( $id );
		}
	}

	/**
	 * Settings › Storage & CDN: the section script after the Settings shell (SCR-SET-05).
	 */
	public function enqueue_settings(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading the page slug only.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$c    = $this->container();
		if ( 'eorb-settings' !== $page || ! current_user_can( 'eorb_manage_integrations' ) || ! $c->has( AssetLoader::class ) ) {
			return;
		}
		if ( ! $c->get( AssetLoader::class )->enqueue_entry( 'settings-storage' ) ) {
			return;
		}
		$handle = 'editorialorbit-settings-storage';
		$script = wp_scripts()->query( $handle, 'registered' );
		if ( false !== $script && ! in_array( 'editorialorbit-settings', $script->deps, true ) ) {
			$script->deps[] = 'editorialorbit-settings';
		}
		wp_add_inline_script( $handle, 'window.eorbStorage = ' . wp_json_encode( array( 'status' => $c->get( StorageController::class )->status_data() ) ) . ';', 'before' );
	}

	/**
	 * The container, set by register().
	 *
	 * @throws \LogicException Before register().
	 */
	private function container(): Container {
		if ( null === $this->container ) {
			throw new \LogicException( 'StorageServiceProvider::register() must run first.' );
		}

		return $this->container;
	}
}
