<?php
/**
 * Import: Core, never switched off (prd/importer.md "Tier and switches"; M2-T09…T17).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import;

use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Modules\Import\Cli\ImportCommand;
use EditorialOrbit\Modules\Import\Importers\AssetsImporter;
use EditorialOrbit\Modules\Import\Rest\ImportController;
use EditorialOrbit\Plugin;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the bundle loader: the `/import` routes, `wp editorialorbit import`, the
 * `eorb_import_run` and `eorb_import_cleanup` jobs, the Settings › Import section and the
 * `eorb_folder` taxonomy imports file into while the Library module isn't there (R440).
 * Services from other modules are read from the container when a run starts, so this core
 * provider can boot before them.
 */
final class ImportServiceProvider implements ServiceProvider {

	/**
	 * Settings section script handle.
	 */
	public const SCRIPT = 'editorialorbit-import';

	/**
	 * The container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Implements the Importer contract.
	 *
	 * @param Container $container Container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton( ImportStorage::class, static fn(): ImportStorage => new ImportStorage() );
		$container->singleton( ImportRunRepository::class, static fn(): ImportRunRepository => new ImportRunRepository() );
		$container->singleton( IdMap::class, static fn(): IdMap => new IdMap() );
		$container->singleton( ReportWriter::class, static fn(): ReportWriter => new ReportWriter() );
		$container->singleton(
			ImportRunner::class,
			static fn( Container $c ): ImportRunner => new ImportRunner(
				$c->get( ImportRunRepository::class ),
				$c->get( IdMap::class ),
				$c->get( ImportStorage::class ),
				$c->get( ReportWriter::class ),
				$c
			)
		);
		$container->singleton(
			ImportService::class,
			static fn( Container $c ): ImportService => new ImportService(
				$c->get( ImportRunRepository::class ),
				$c->get( ImportRunner::class ),
				$c->get( ImportStorage::class ),
				$c->has( JobScheduler::class ) ? $c->get( JobScheduler::class ) : null
			)
		);
		$container->singleton(
			ImportController::class,
			static fn( Container $c ): ImportController => new ImportController( $c->get( ImportService::class ), $c->get( ImportRunRepository::class ) )
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( ImportService::JOB, array( $this, 'run_job' ) );
		add_action( ImportService::CLEANUP_JOB, array( $this, 'run_cleanup' ) );
		add_action( 'eorb_cleanup', array( $this, 'daily_cleanup' ) );
		add_filter( 'eorb_settings_tabs', array( $this, 'settings_tabs' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ), 20 );

		if ( did_action( 'init' ) ) {
			$this->register_folders();
		} else {
			add_action( 'init', array( $this, 'register_folders' ), 30 );
		}

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( WP_CLI::class ) ) {
			WP_CLI::add_command( 'editorialorbit import', new ImportCommand( fn(): ImportService => $this->container()->get( ImportService::class ) ) );
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function activate(): void {
		( new ImportStorage() )->base();
	}

	/**
	 * {@inheritDoc}
	 */
	public function deactivate(): void {}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$this->container()->get( ImportController::class )->register_routes();
	}

	/**
	 * `eorb_import_run`.
	 *
	 * @param mixed $payload `{import_id}`.
	 */
	public function run_job( $payload ): void {
		$this->container()->get( ImportService::class )->run_job( is_array( $payload ) ? $payload : array() );
	}

	/**
	 * `eorb_import_cleanup`.
	 *
	 * @param mixed $payload `{import_id}`.
	 */
	public function run_cleanup( $payload ): void {
		$this->container()->get( ImportService::class )->cleanup( is_array( $payload ) ? $payload : array() );
	}

	/**
	 * The daily `eorb_cleanup`: stale import bundles (jobs.md).
	 */
	public function daily_cleanup(): void {
		$this->container()->get( ImportService::class )->cleanup_stale();
	}

	/**
	 * `eorb_folder` for imported files when the Library module hasn't registered it (R440).
	 */
	public function register_folders(): void {
		if ( taxonomy_exists( AssetsImporter::FOLDER_TAXONOMY ) ) {
			return;
		}
		register_taxonomy(
			AssetsImporter::FOLDER_TAXONOMY,
			'attachment',
			array(
				'hierarchical'      => true,
				'public'            => false,
				'show_ui'           => false,
				'show_in_rest'      => false,
				'show_admin_column' => false,
				'rewrite'           => false,
				'query_var'         => false,
				'labels'            => array(
					'name'          => __( 'Folders', 'editorialorbit' ),
					'singular_name' => __( 'Folder', 'editorialorbit' ),
				),
			)
		);
	}

	/**
	 * `eorb_settings_tabs`: Settings › Admin › Import & export (R911; SCR-SET-20, SCR-IMP-01).
	 *
	 * @param mixed $tabs Side-navigation items.
	 * @return mixed
	 */
	public function settings_tabs( $tabs ) {
		if ( ! is_array( $tabs ) ) {
			return $tabs;
		}
		$tabs['import'] = array(
			'title'      => __( 'Import & export', 'editorialorbit' ),
			'group'      => 'admin',
			'capability' => ImportController::CAPABILITY,
			'module'     => null,
			'order'      => 30,
			'script'     => self::SCRIPT,
		);

		return $tabs;
	}

	/**
	 * Load the Import section on the Settings screen, after the Settings shell.
	 */
	public function enqueue(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading the page slug only.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'eorb-settings' !== $page || ! current_user_can( ImportController::CAPABILITY ) || ! defined( 'EORB_PATH' ) || ! defined( 'EORB_FILE' ) ) {
			return;
		}

		$dir        = EORB_PATH . 'build/';
		$asset_file = $dir . 'import.asset.php';
		if ( ! is_readable( $asset_file ) ) {
			return;
		}
		$asset = require $asset_file;
		$deps  = is_array( $asset ) && isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? $asset['dependencies'] : array();
		$ver   = is_array( $asset ) && isset( $asset['version'] ) && is_string( $asset['version'] ) ? $asset['version'] : EORB_VERSION;
		$deps  = array_values( array_unique( array_merge( $deps, array( 'editorialorbit-settings' ) ) ) );
		$url   = plugins_url( 'build/', EORB_FILE );

		wp_enqueue_script( self::SCRIPT, $url . 'import.js', $deps, $ver, array( 'in_footer' => true ) );
		wp_set_script_translations( self::SCRIPT, 'editorialorbit', EORB_PATH . 'languages' );
		AssetLoader::translate_chunks( self::SCRIPT, is_array( $asset ) ? $asset : array(), 'editorialorbit', EORB_PATH . 'languages' );

		foreach ( $deps as $dep ) {
			if ( is_string( $dep ) && 0 === strpos( $dep, 'editorialorbit-ui-' ) && wp_style_is( $dep, 'registered' ) ) {
				wp_enqueue_style( $dep );
			}
		}
		if ( is_readable( $dir . 'import.css' ) ) {
			wp_enqueue_style( self::SCRIPT, $url . 'import.css', wp_style_is( 'editorialorbit-ui', 'registered' ) ? array( 'editorialorbit-ui' ) : array(), $ver );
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
