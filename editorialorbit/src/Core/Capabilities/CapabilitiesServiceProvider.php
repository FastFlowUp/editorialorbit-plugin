<?php
/**
 * Wires capabilities, the Approver role and the meta capabilities into WordPress.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Capabilities;

use EditorialOrbit\Core\Capabilities\Lookups\CampaignLookup;
use EditorialOrbit\Core\Capabilities\Lookups\NullCampaignLookup;
use EditorialOrbit\Core\Capabilities\Lookups\NullTaskLookup;
use EditorialOrbit\Core\Capabilities\Lookups\NullTeamMembership;
use EditorialOrbit\Core\Capabilities\Lookups\TaskLookup;
use EditorialOrbit\Core\Capabilities\Lookups\TeamMembership;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Settings\SettingsRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Core provider for EO-CORE-005 (M1-T09).
 *
 * The task, campaign and team lookups start as fail-closed stand-ins. The repositories that
 * land later rebind TaskLookup::class, CampaignLookup::class and TeamMembership::class in
 * their own register(); MetaCaps is built on first use, after every provider registered.
 */
final class CapabilitiesServiceProvider implements ServiceProvider {

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Register the registry, the installer, the lookups and MetaCaps.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton( Capabilities::class, static fn(): Capabilities => new Capabilities() );
		$container->singleton(
			RoleInstaller::class,
			static fn( Container $c ): RoleInstaller => new RoleInstaller( $c->get( Capabilities::class ) )
		);

		if ( ! $container->has( TaskLookup::class ) ) {
			$container->singleton( TaskLookup::class, static fn(): TaskLookup => new NullTaskLookup() );
		}
		if ( ! $container->has( CampaignLookup::class ) ) {
			$container->singleton( CampaignLookup::class, static fn(): CampaignLookup => new NullCampaignLookup() );
		}
		if ( ! $container->has( TeamMembership::class ) ) {
			$container->singleton( TeamMembership::class, static fn(): TeamMembership => new NullTeamMembership() );
		}

		$container->singleton(
			MetaCaps::class,
			static fn( Container $c ): MetaCaps => new MetaCaps(
				$c->get( TaskLookup::class ),
				$c->get( CampaignLookup::class ),
				$c->get( TeamMembership::class )
			)
		);
	}

	/**
	 * Hook the meta capabilities, the administrator lock-out guard, the capability top-up
	 * and the uninstall clean-up.
	 */
	public function boot(): void {
		add_filter( 'map_meta_cap', array( $this, 'map_meta_cap' ), 10, 4 );
		add_filter( 'user_has_cap', array( $this, 'user_has_cap' ), 10, 1 );
		add_action( 'admin_init', array( $this, 'top_up' ) );
		add_action( 'eorb_uninstall', array( $this, 'uninstall' ) );
	}

	/**
	 * Install the Approver role and capabilities on this site.
	 */
	public function activate(): void {
		$this->container()->get( RoleInstaller::class )->install();
	}

	/**
	 * Roles and capabilities stay on deactivation.
	 */
	public function deactivate(): void {
	}

	/**
	 * The `map_meta_cap` callback; only our meta capabilities build MetaCaps.
	 *
	 * @param mixed $caps    Primitive capabilities so far.
	 * @param mixed $cap     Capability being checked.
	 * @param mixed $user_id User ID.
	 * @param mixed $args    Extra arguments.
	 * @return mixed
	 */
	public function map_meta_cap( $caps, $cap, $user_id, $args ) {
		if ( SettingsRegistry::OPEN_CAPABILITY === $cap ) {
			return SettingsRegistry::open_caps( (int) $user_id );
		}
		if ( ! is_string( $cap ) || ! MetaCaps::handles( $cap ) || ! is_array( $caps ) ) {
			return $caps;
		}

		return $this->container()->get( MetaCaps::class )->map(
			$caps,
			$cap,
			(int) $user_id,
			is_array( $args ) ? $args : array()
		);
	}

	/**
	 * The `user_has_cap` callback: the administrator lock-out guard.
	 *
	 * @param mixed $allcaps The user's capabilities.
	 * @return mixed
	 */
	public function user_has_cap( $allcaps ) {
		if ( ! is_array( $allcaps ) ) {
			return $allcaps;
		}

		return $this->container()->get( Capabilities::class )->grant_all_to_site_admins( $allcaps );
	}

	/**
	 * Add capabilities new to this version, keeping every change an administrator made.
	 */
	public function top_up(): void {
		$this->container()->get( RoleInstaller::class )->top_up();
	}

	/**
	 * Remove the Approver role and every `eorb_*` capability (delete-all-data uninstall).
	 */
	public function uninstall(): void {
		$this->container()->get( RoleInstaller::class )->uninstall();
	}

	/**
	 * The container given to register(); a fresh one with this provider's services otherwise.
	 */
	private function container(): Container {
		if ( null === $this->container ) {
			$this->register( new Container() );
		}

		/**
		 * Set by register().
		 *
		 * @var Container $container
		 */
		$container = $this->container;

		return $container;
	}
}
