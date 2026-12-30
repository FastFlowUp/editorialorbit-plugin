<?php
/**
 * Installs and upgrades the custom tables on every site (EO-CORE-004).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Database;

use EditorialOrbit\Bootstrap\Uninstaller;
use EditorialOrbit\Core\Admin\OwnScreens;
use EditorialOrbit\Core\Cli\DbCommand;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Database\Migrations\Migration0001Initial;
use EditorialOrbit\Core\Database\Migrations\Migration0004FieldValuesToPostMeta;
use EditorialOrbit\Core\Security\SecurityServiceProvider;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\SiteHealth\SiteHealthServiceProvider;
use WP_CLI;
use WP_Site;

defined( 'ABSPATH' ) || exit;

/**
 * Migrations run on activation, admin_init, wp_initialize_site and from WP-CLI; never on the front end or REST.
 */
final class DatabaseServiceProvider implements ServiceProvider {

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Core areas that ride on this provider until `Plugin::$core_providers` lists them:
	 * Site Health (schema, modules, jobs and the approval check, M1-T62) and the
	 * `EORB_DISABLE_EXTERNAL_REQUESTS` switch (M1-T56).
	 *
	 * @var array<int, ServiceProvider>
	 */
	private array $children = array();

	/**
	 * Put the schema repository and the migrator into the container.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton( SchemaRepository::class, static fn(): SchemaRepository => new SchemaRepository() );
		$container->singleton(
			Migrator::class,
			static function ( Container $c ): Migrator {
				$schema = $c->get( SchemaRepository::class );

				return new Migrator( $schema, array( new Migration0001Initial( $schema ), new Migration0004FieldValuesToPostMeta() ) );
			}
		);

		$this->children = array( new SecurityServiceProvider(), new SiteHealthServiceProvider() );
		foreach ( $this->children as $child ) {
			$child->register( $container );
		}
	}

	/**
	 * Hook the migration points.
	 */
	public function boot(): void {
		add_action( 'admin_init', array( $this, 'on_admin_init' ) );
		add_action( 'admin_notices', array( $this, 'newer_schema_notice' ) );
		add_action( 'wp_initialize_site', array( $this, 'on_initialize_site' ), 10, 1 );
		// Priority 9: core's own handler (10) drops the site's options table, which holds the delete-all flag.
		add_action( 'wp_uninitialize_site', array( $this, 'on_uninitialize_site' ), 9, 1 );
		add_action( 'eorb_uninstall', array( $this, 'on_uninstall' ) );

		foreach ( $this->children as $child ) {
			$child->boot();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( WP_CLI::class ) ) {
			WP_CLI::add_command( 'editorialorbit db', new DbCommand( $this->migrator(), $this->schema() ) );
		}
	}

	/**
	 * Create the tables on the current site. Activator calls this once per site.
	 */
	public function activate(): void {
		$this->migrator()->maybe_run();
	}

	/**
	 * Nothing to undo: tables stay until uninstall.
	 */
	public function deactivate(): void {
	}

	/**
	 * Upgrade check on every admin request.
	 */
	public function on_admin_init(): void {
		$this->migrator()->maybe_run();
	}

	/**
	 * A new site on a network where the plugin is network-active gets its own tables.
	 *
	 * @param WP_Site $site The new site.
	 */
	public function on_initialize_site( WP_Site $site ): void {
		if ( ! $this->is_network_active() ) {
			return;
		}

		switch_to_blog( (int) $site->blog_id );
		$this->migrator()->maybe_run();
		restore_current_blog();
	}

	/**
	 * A deleted site drops its tables only when its "Delete all data" setting (or the constant) is on.
	 *
	 * @param WP_Site $site The site being deleted.
	 */
	public function on_uninitialize_site( WP_Site $site ): void {
		switch_to_blog( (int) $site->blog_id );

		if ( Uninstaller::delete_all_data() ) {
			$this->schema()->drop_tables();
		}

		restore_current_blog();
	}

	/**
	 * Delete-all-data uninstall: drop the tables and forget the schema version.
	 */
	public function on_uninstall(): void {
		$this->schema()->drop_tables();
		delete_option( Migrator::VERSION_OPTION );
		delete_option( Migrator::LOCK_OPTION );
	}

	/**
	 * After a downgrade the plugin keeps running (changes are additive) and says so on EditorialOrbit screens and Plugins.
	 */
	public function newer_schema_notice(): void {
		$migrator = $this->migrator();

		if ( ! OwnScreens::current_or( 'plugins' ) || ! current_user_can( 'manage_options' ) || $migrator->stored_version() <= $migrator->target_version() ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			esc_html__( 'This site was last used with a newer version of EditorialOrbit. Everything keeps working; update EditorialOrbit to use its newest features.', 'editorialorbit' )
		);
	}

	/**
	 * The migrator from the container.
	 */
	private function migrator(): Migrator {
		return $this->container()->get( Migrator::class );
	}

	/**
	 * The schema repository from the container.
	 */
	private function schema(): SchemaRepository {
		return $this->container()->get( SchemaRepository::class );
	}

	/**
	 * The container given to register(); a fresh one if register() was never called.
	 */
	private function container(): Container {
		if ( null === $this->container ) {
			$this->register( new Container() );
		}

		return $this->container ?? new Container();
	}

	/**
	 * Whether EditorialOrbit is network-activated.
	 */
	private function is_network_active(): bool {
		if ( ! is_multisite() || ! defined( 'EORB_FILE' ) ) {
			return false;
		}

		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		return is_plugin_active_for_network( plugin_basename( (string) constant( 'EORB_FILE' ) ) );
	}
}
