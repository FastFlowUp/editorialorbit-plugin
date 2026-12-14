<?php
/**
 * WordPress admin: the menu, its screens, assets and legacy redirects (M1-T11).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Admin;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Settings\SettingsRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the M1 screens (IA §1) and wires the menu.
 */
final class AdminServiceProvider implements ServiceProvider {

	/**
	 * The container, kept for boot().
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Put the admin services into the container.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton(
			ScreenRegistry::class,
			static fn( Container $c ): ScreenRegistry => new ScreenRegistry( $c->get( ModuleLoader::class ) )
		);
		$container->singleton(
			AssetLoader::class,
			static fn(): AssetLoader => new AssetLoader( EORB_PATH . 'build/', EORB_URL . 'build/' )
		);
		$container->singleton(
			Menu::class,
			static fn( Container $c ): Menu => new Menu( $c->get( ScreenRegistry::class ), $c->get( AssetLoader::class ) )
		);
	}

	/**
	 * Add the screens and hooks. Only wp-admin needs them.
	 */
	public function boot(): void {
		if ( null === $this->container || ! is_admin() ) {
			return;
		}

		add_action( 'admin_menu', array( $this, 'add_screens' ), 1 );

		$this->container->get( Menu::class )->register();
		$this->container->get( AssetLoader::class )->register();
		( new LegacyRedirects() )->register();
		( new NewButtonItem( $this->container->get( Menu::class ), $this->container->get( AssetLoader::class ) ) )->register();
		( new ShortcutsPreference() )->register();
	}

	/**
	 * The M1 screens (IA §1). Labels are translated here, after the text domain loads.
	 */
	public function add_screens(): void {
		if ( null === $this->container ) {
			return;
		}

		$registry = $this->container->get( ScreenRegistry::class );

		$registry->add( new Screen( 'eorb-home', __( 'Home', 'editorialorbit' ), 'eorb_view_plan', 'plan', 'home', 10 ) );
		$registry->add( new Screen( 'eorb-plan', __( 'Plan', 'editorialorbit' ), 'eorb_view_plan', 'plan', 'plan', 20 ) );
		$registry->add( new Screen( 'eorb-campaigns', __( 'Campaigns', 'editorialorbit' ), 'eorb_view_plan', 'plan_pro', 'campaigns', 30 ) );
		$registry->add( new Screen( 'eorb-library', __( 'Library', 'editorialorbit' ), 'upload_files', 'library', 'library', 40 ) );
		$registry->add( new Screen( 'eorb-reports', __( 'Reports', 'editorialorbit' ), 'eorb_view_analytics', 'analytics', 'reports', 50 ) );
		$registry->add( new Screen( 'eorb-settings', __( 'Settings', 'editorialorbit' ), SettingsRegistry::OPEN_CAPABILITY, null, 'settings', 60 ) );
		$registry->add( new Screen( 'eorb-task', __( 'Task', 'editorialorbit' ), 'eorb_view_plan', 'plan', 'task', 100, true ) );
		$registry->add( new Screen( 'eorb-welcome', __( 'Set up EditorialOrbit', 'editorialorbit' ), 'eorb_manage_settings', null, 'welcome', 110, true ) );
	}

	/**
	 * Nothing to install.
	 */
	public function activate(): void {}

	/**
	 * Nothing to undo.
	 */
	public function deactivate(): void {}
}
