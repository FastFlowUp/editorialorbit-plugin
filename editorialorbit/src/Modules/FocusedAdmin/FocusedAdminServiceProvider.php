<?php
/**
 * Focused admin and Branding (module `focused_admin`, off by default; ADR-003).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\FocusedAdmin;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Settings\SettingsRegistry;
use EditorialOrbit\Modules\FocusedAdmin\Rest\AdminItemsController;

defined( 'ABSPATH' ) || exit;

/**
 * Loaded only while module `focused_admin` is on (Settings › Modules); inside it, Settings ›
 * Branding › Focused admin (`eorb_settings_branding.enabled`, off by default) switches every
 * change on or off at once, keeping the saved choices (EO-ADM-001, business rule 4). With the
 * module off nothing here is hooked, so wp-admin and the login page are WordPress's own.
 * M5-T07…T12, T14, T20.
 */
final class FocusedAdminServiceProvider implements ServiceProvider {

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

		$plan_on = static function () use ( $container ): bool {
			if ( ! $container->has( ModuleLoader::class ) ) {
				return true;
			}
			$loader = $container->get( ModuleLoader::class );

			return ! $loader instanceof ModuleLoader || $loader->is_effective( 'plan' );
		};

		$container->singleton( BrandingSettings::class, static fn(): BrandingSettings => new BrandingSettings() );
		$container->singleton( AdminItemsSnapshot::class, static fn(): AdminItemsSnapshot => new AdminItemsSnapshot() );
		$container->singleton( MenuHider::class, static fn( Container $c ): MenuHider => new MenuHider( $c->get( BrandingSettings::class ) ) );
		$container->singleton( WidgetFilter::class, static fn( Container $c ): WidgetFilter => new WidgetFilter( $c->get( BrandingSettings::class ) ) );
		$container->singleton( NoticeFilter::class, static fn( Container $c ): NoticeFilter => new NoticeFilter( $c->get( BrandingSettings::class ) ) );
		$container->singleton( AdminBarCleaner::class, static fn( Container $c ): AdminBarCleaner => new AdminBarCleaner( $c->get( BrandingSettings::class ) ) );
		$container->singleton(
			LandingRedirect::class,
			static fn( Container $c ): LandingRedirect => new LandingRedirect( $c->get( BrandingSettings::class ), $c->get( AdminItemsSnapshot::class ), $plan_on )
		);
		$container->singleton( LoginBranding::class, static fn( Container $c ): LoginBranding => new LoginBranding( $c->get( BrandingSettings::class ) ) );
		$container->singleton( AdminTexts::class, static fn( Container $c ): AdminTexts => new AdminTexts( $c->get( BrandingSettings::class ) ) );
		$container->singleton( ForceColorScheme::class, static fn( Container $c ): ForceColorScheme => new ForceColorScheme( $c->get( BrandingSettings::class ) ) );
		$container->singleton( MailFrom::class, static fn( Container $c ): MailFrom => new MailFrom( $c->get( BrandingSettings::class ) ) );
		$container->singleton( SvgUploads::class, static fn(): SvgUploads => new SvgUploads() );
		$container->singleton( BrandingScreen::class, static fn( Container $c ): BrandingScreen => new BrandingScreen( $c->get( BrandingSettings::class ), $plan_on ) );
		$container->singleton( AdminItemsController::class, static fn( Container $c ): AdminItemsController => new AdminItemsController( $c->get( AdminItemsSnapshot::class ) ) );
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
			$c->get( SettingsRegistry::class )->add_schema( new BrandingTab() );
		}

		$c->get( AdminItemsSnapshot::class )->register();
		$c->get( MenuHider::class )->register();
		$c->get( WidgetFilter::class )->register();
		$c->get( NoticeFilter::class )->register();
		$c->get( AdminBarCleaner::class )->register();
		$c->get( LandingRedirect::class )->register();
		$c->get( LoginBranding::class )->register();
		$c->get( AdminTexts::class )->register();
		$c->get( ForceColorScheme::class )->register();
		$c->get( MailFrom::class )->register();
		$c->get( SvgUploads::class )->register();
		$c->get( BrandingScreen::class )->register();

		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * `rest_api_init`: `GET /branding/admin-items`.
	 */
	public function register_routes(): void {
		$this->container?->get( AdminItemsController::class )->register_routes();
	}

	/**
	 * Nothing to install: `eorb_settings_branding` falls back to the schema defaults.
	 */
	public function activate(): void {
	}

	/**
	 * Nothing to undo; the saved choices are kept (business rule 4).
	 */
	public function deactivate(): void {
	}
}
