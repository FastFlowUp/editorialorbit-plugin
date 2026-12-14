<?php
/**
 * Wires the light "EditorialOrbit" admin colour scheme (M1-T63, EO-CORE-014).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Admin;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\ServiceProvider;

defined( 'ABSPATH' ) || exit;

/**
 * Core provider. Register it after CapabilitiesServiceProvider (the Approver role and the
 * `eorb_view_plan` grants decide who gets the default). Its hooks run on every request,
 * not only in wp-admin, because users sign in and are created elsewhere too.
 */
final class ColorSchemeServiceProvider implements ServiceProvider {

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Put the scheme into the container.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton(
			ColorScheme::class,
			static fn(): ColorScheme => new ColorScheme( EORB_PATH . 'build/', EORB_URL . 'build/', EORB_VERSION )
		);
	}

	/**
	 * Add the scheme's hooks.
	 */
	public function boot(): void {
		if ( null !== $this->container ) {
			$this->container->get( ColorScheme::class )->register();
		}
	}

	/**
	 * Nothing to install: the setting's default lives in the code.
	 */
	public function activate(): void {
	}

	/**
	 * Nothing to undo. Users keep `admin_color = editorialorbit`; WordPress falls back to its
	 * default scheme while the plugin is inactive.
	 */
	public function deactivate(): void {
	}
}
