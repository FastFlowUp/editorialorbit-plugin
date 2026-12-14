<?php
/**
 * Redirects: Core, never switched off (prd/core.md EO-CORE-022, M9-T04).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Redirects;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Redirects\Cli\RedirectsCommand;
use EditorialOrbit\Core\Redirects\Rest\RedirectsController;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Plugin;
use Throwable;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the `eorb_redirects` table, the front-end matcher, the automatic redirects on
 * address changes, the `/redirects` routes, `wp editorialorbit redirects` (alias
 * `wp eorb redirects`), the background import job `eorb_redirects_import` and Settings ›
 * Publishing › Redirects (SCR-SET-19).
 */
final class RedirectsServiceProvider implements ServiceProvider {

	/**
	 * Settings section script handle.
	 */
	public const SCRIPT = 'editorialorbit-redirects';

	/**
	 * The container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * {@inheritDoc}
	 *
	 * @param Container $container Container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton( RedirectsSchema::class, static fn(): RedirectsSchema => new RedirectsSchema() );
		$container->singleton( RedirectsRepository::class, static fn(): RedirectsRepository => new RedirectsRepository() );
		$container->singleton( RedirectsSettings::class, static fn(): RedirectsSettings => new RedirectsSettings() );
		$container->singleton( ExternalRedirectsRepository::class, static fn(): ExternalRedirectsRepository => new ExternalRedirectsRepository() );
		$container->singleton( OtherPlugins::class, static fn( Container $c ): OtherPlugins => new OtherPlugins( $c->get( ExternalRedirectsRepository::class ) ) );
		$container->singleton(
			RedirectService::class,
			static fn( Container $c ): RedirectService => new RedirectService(
				$c->get( RedirectsRepository::class ),
				$c->get( RedirectsSchema::class ),
				$c->get( RedirectsSettings::class ),
				$c->has( ActivityLogger::class ) ? $c->get( ActivityLogger::class ) : null
			)
		);
		$container->singleton( RedirectImporter::class, static fn( Container $c ): RedirectImporter => new RedirectImporter( $c->get( RedirectService::class ) ) );
		$container->singleton(
			RedirectImportJob::class,
			static fn( Container $c ): RedirectImportJob => new RedirectImportJob(
				$c->get( RedirectImporter::class ),
				$c->get( OtherPlugins::class ),
				$c->has( JobScheduler::class ) ? $c->get( JobScheduler::class ) : null
			)
		);
		$container->singleton( RedirectMatcher::class, static fn( Container $c ): RedirectMatcher => new RedirectMatcher( $c->get( RedirectService::class ) ) );
		$container->singleton( SlugWatcher::class, static fn( Container $c ): SlugWatcher => new SlugWatcher( $c->get( RedirectService::class ) ) );
		$container->singleton(
			RedirectsController::class,
			static fn( Container $c ): RedirectsController => new RedirectsController(
				$c->get( RedirectService::class ),
				$c->get( RedirectImporter::class ),
				$c->get( OtherPlugins::class ),
				$c->get( RedirectImportJob::class )
			)
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'template_redirect', array( $this, 'follow' ), 1 );
		add_action( 'admin_init', array( $this, 'install' ) );
		// A new site of a network (`wp_initialize_site`) and every other migration run.
		add_action( 'eorb_db_migrated', array( $this, 'install' ) );
		add_action( 'eorb_uninstall', array( $this, 'uninstall' ) );
		add_filter( 'eorb_settings_tabs', array( $this, 'settings_tabs' ) );
		add_filter( 'eorb_activity_labels', array( $this, 'activity_labels' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ), 20 );
		add_action( RedirectImportJob::HOOK, array( $this, 'import_batch' ) );

		$this->container()->get( SlugWatcher::class )->register();

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( WP_CLI::class ) ) {
			$command = new RedirectsCommand(
				fn(): RedirectService => $this->container()->get( RedirectService::class ),
				fn(): RedirectImporter => $this->container()->get( RedirectImporter::class )
			);
			WP_CLI::add_command( 'editorialorbit redirects', $command );
			WP_CLI::add_command( 'eorb redirects', $command );
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function activate(): void {
		$this->install();
	}

	/**
	 * {@inheritDoc}
	 */
	public function deactivate(): void {}

	/**
	 * Create the table when it's missing or behind (`admin_init`, `eorb_db_migrated`, activation).
	 */
	public function install(): void {
		try {
			$this->container()->get( RedirectsSchema::class )->maybe_install();
		} catch ( Throwable $error ) {
			// Site Health and the next admin request try again; redirects stay off meanwhile.
			unset( $error );
		}
	}

	/**
	 * `eorb_uninstall` with "Delete all data".
	 */
	public function uninstall(): void {
		$this->container()->get( RedirectsSchema::class )->drop();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$this->container()->get( RedirectsController::class )->register_routes();
	}

	/**
	 * `eorb_redirects_import`: the next batch of a large import.
	 *
	 * @param mixed $payload `{job_id}`.
	 */
	public function import_batch( $payload = array() ): void {
		$this->container()->get( RedirectImportJob::class )->run( $payload );
	}

	/**
	 * `template_redirect` at priority 1.
	 */
	public function follow(): void {
		if ( ! RedirectsRepository::any_enabled() ) {
			return;
		}
		$this->container()->get( RedirectMatcher::class )->handle();
	}

	/**
	 * `eorb_settings_tabs`: Settings › Publishing › Redirects (SCR-SET-19).
	 *
	 * @param mixed $tabs Side-navigation items.
	 * @return mixed
	 */
	public function settings_tabs( $tabs ) {
		if ( ! is_array( $tabs ) ) {
			return $tabs;
		}
		$tabs['redirects'] = array(
			'title'      => __( 'Redirects', 'editorialorbit' ),
			'group'      => 'publishing',
			'capability' => RedirectsController::CAPABILITY,
			'module'     => null,
			'order'      => 40,
			'script'     => self::SCRIPT,
		);

		return $tabs;
	}

	/**
	 * `eorb_activity_labels`.
	 *
	 * @param mixed $labels Action => label.
	 * @return mixed
	 */
	public function activity_labels( $labels ) {
		if ( ! is_array( $labels ) ) {
			return $labels;
		}

		return array_merge(
			$labels,
			array(
				'redirect.created'         => __( 'Added a redirect', 'editorialorbit' ),
				'redirect.auto_created'    => __( 'Added a redirect after an address changed', 'editorialorbit' ),
				'redirect.updated'         => __( 'Changed a redirect', 'editorialorbit' ),
				'redirect.deleted'         => __( 'Deleted a redirect', 'editorialorbit' ),
				'redirect.enabled'         => __( 'Turned a redirect on', 'editorialorbit' ),
				'redirect.disabled'        => __( 'Turned a redirect off', 'editorialorbit' ),
				'redirects.imported'       => __( 'Imported redirects', 'editorialorbit' ),
				'redirects.settings_saved' => __( 'Changed redirect settings', 'editorialorbit' ),
			)
		);
	}

	/**
	 * Load the Redirects section on the Settings screen, after the Settings shell.
	 */
	public function enqueue(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading the page slug only.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'eorb-settings' !== $page || ! current_user_can( RedirectsController::CAPABILITY ) || ! defined( 'EORB_PATH' ) || ! defined( 'EORB_FILE' ) ) {
			return;
		}

		$dir        = EORB_PATH . 'build/';
		$asset_file = $dir . 'redirects.asset.php';
		if ( ! is_readable( $asset_file ) ) {
			return;
		}
		$asset = require $asset_file;
		$deps  = is_array( $asset ) && isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? $asset['dependencies'] : array();
		$ver   = is_array( $asset ) && isset( $asset['version'] ) && is_string( $asset['version'] ) ? $asset['version'] : EORB_VERSION;
		$deps  = array_values( array_unique( array_merge( $deps, array( 'editorialorbit-settings' ) ) ) );
		$url   = plugins_url( 'build/', EORB_FILE );

		wp_enqueue_script( self::SCRIPT, $url . 'redirects.js', $deps, $ver, array( 'in_footer' => true ) );
		wp_set_script_translations( self::SCRIPT, 'editorialorbit', EORB_PATH . 'languages' );
		AssetLoader::translate_chunks( self::SCRIPT, is_array( $asset ) ? $asset : array(), 'editorialorbit', EORB_PATH . 'languages' );

		foreach ( $deps as $dep ) {
			if ( is_string( $dep ) && 0 === strpos( $dep, 'editorialorbit-ui-' ) && wp_style_is( $dep, 'registered' ) ) {
				wp_enqueue_style( $dep );
			}
		}
		if ( is_readable( $dir . 'redirects.css' ) ) {
			wp_enqueue_style( self::SCRIPT, $url . 'redirects.css', wp_style_is( 'editorialorbit-ui', 'registered' ) ? array( 'editorialorbit-ui' ) : array(), $ver );
			wp_style_add_data( self::SCRIPT, 'rtl', 'replace' );
		}
	}

	/**
	 * The container.
	 */
	private function container(): Container {
		if ( null === $this->container ) {
			$this->container = Plugin::instance()->container();
		}

		return $this->container;
	}
}
