<?php
/**
 * Site Health tests and Info section (EO-CORE-013).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\SiteHealth;

use Closure;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Database\Migrator;
use EditorialOrbit\Core\Database\SchemaRepository;
use EditorialOrbit\Core\Modules\DependencyResolver;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Core\Security\ExternalRequests;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Settings\ModuleSwitcher;
use EditorialOrbit\Core\Settings\SettingsRegistry;
use EditorialOrbit\Core\Settings\SettingsRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks `site_status_tests` and `debug_information` on every request (Site Health also runs
 * its tests from WP-Cron), building the services only when a hook fires.
 */
final class SiteHealthServiceProvider implements ServiceProvider {

	/**
	 * Plan's post linker, which owns the list of gated post types. Named by string: Core never
	 * imports a module class (it may not be loaded).
	 */
	private const POST_LINKER = 'EditorialOrbit\\Modules\\Plan\\Tasks\\PostLinker';

	/**
	 * The container, kept for the hooks.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Put the Site Health services into the container.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton( SiteHealthRepository::class, static fn(): SiteHealthRepository => new SiteHealthRepository() );
		$container->singleton( JobStats::class, static fn(): JobStats => new JobStats() );
		if ( ! $container->has( ExternalRequests::class ) ) {
			$container->singleton( ExternalRequests::class, static fn(): ExternalRequests => new ExternalRequests() );
		}
		$container->singleton(
			PublishedWithoutApproval::class,
			static fn( Container $c ): PublishedWithoutApproval => new PublishedWithoutApproval( $c->get( SiteHealthRepository::class ), self::gated_post_types( $c ) )
		);
		$container->singleton(
			Tests::class,
			static fn( Container $c ): Tests => new Tests(
				$c->get( Migrator::class ),
				$c->get( SchemaRepository::class ),
				$c->get( ModuleSwitcher::class ),
				$c->get( DependencyResolver::class ),
				$c->get( ModuleLoader::class ),
				$c->get( JobStats::class ),
				$c->get( PublishedWithoutApproval::class )
			)
		);
		$container->singleton(
			InfoSection::class,
			static fn( Container $c ): InfoSection => new InfoSection(
				$c->get( Migrator::class ),
				$c->get( ModuleSwitcher::class ),
				$c->get( SettingsRegistry::class ),
				$c->get( SettingsRepository::class ),
				$c->get( JobStats::class ),
				$c->get( SiteHealthRepository::class ),
				self::gated_post_types( $c ),
				$c->get( ExternalRequests::class )
			)
		);
	}

	/**
	 * Hook Site Health.
	 */
	public function boot(): void {
		add_filter( 'site_status_tests', array( $this, 'tests' ) );
		add_filter( 'debug_information', array( $this, 'info' ) );
		SecurityChecks::register();
	}

	/**
	 * `site_status_tests`.
	 *
	 * @param mixed $tests Core's tests.
	 * @return mixed
	 */
	public function tests( $tests ) {
		return null === $this->container ? $tests : $this->container->get( Tests::class )->register( $tests );
	}

	/**
	 * `debug_information`.
	 *
	 * @param mixed $info Core's sections.
	 * @return mixed
	 */
	public function info( $info ) {
		return null === $this->container ? $info : $this->container->get( InfoSection::class )->add( $info );
	}

	/**
	 * Nothing to install.
	 */
	public function activate(): void {
	}

	/**
	 * Nothing to undo.
	 */
	public function deactivate(): void {
	}

	/**
	 * `fn(): list<string>`: the gated post types from Plan's post linker, or none when Plan
	 * isn't loaded.
	 *
	 * @param Container $container The plugin container.
	 */
	private static function gated_post_types( Container $container ): Closure {
		return static function () use ( $container ): array {
			if ( ! $container->has( self::POST_LINKER ) ) {
				return array();
			}

			$linker = $container->get( self::POST_LINKER );

			return is_object( $linker ) && method_exists( $linker, 'gated_post_types' ) ? (array) $linker->gated_post_types() : array();
		};
	}
}
