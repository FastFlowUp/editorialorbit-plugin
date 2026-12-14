<?php
/**
 * Saved and shared views (M1-T52, EO-PLAN-015): a child of the Plan Pro module.
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\SavedViews;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Labels\LabelTypeRegistry;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Modules\Plan\Admin\SavedViewsScreen;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;
use EditorialOrbit\Modules\Plan\Rest\SavedViewsController;

defined( 'ABSPATH' ) || exit;

/**
 * Registered and booted by CampaignsServiceProvider. Adds the routes, the Views menu bundle on
 * the Plan page and the `eorb_edit_saved_view` meta capability (capabilities.md: the owner).
 * Boot only hooks; services resolve inside the callbacks.
 */
final class SavedViewsServiceProvider implements ServiceProvider {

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

		$container->singleton( SavedViewRepository::class, static fn(): SavedViewRepository => new SavedViewRepository() );
		$container->singleton(
			SavedViewService::class,
			static fn( Container $c ): SavedViewService => new SavedViewService(
				$c->get( SavedViewRepository::class ),
				$c->has( CampaignRepository::class ) ? $c->get( CampaignRepository::class ) : null,
				$c->has( StatusRegistry::class ) ? $c->get( StatusRegistry::class ) : null,
				$c->has( LabelTypeRegistry::class ) ? $c->get( LabelTypeRegistry::class ) : null
			)
		);
		$container->singleton( SavedViewsController::class, static fn( Container $c ): SavedViewsController => new SavedViewsController( $c->get( SavedViewService::class ) ) );
		$container->singleton( SavedViewsScreen::class, static fn(): SavedViewsScreen => new SavedViewsScreen() );
	}

	/**
	 * Hook the routes, the bundle, the meta capability and account clean-up.
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ), 20 );
		add_filter( 'removable_query_args', array( $this, 'removable_query_args' ) );
		add_filter( 'map_meta_cap', array( $this, 'map_meta_cap' ), 10, 4 );
		add_action( 'deleted_user', array( $this, 'deleted_user' ) );
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$this->container()->get( SavedViewsController::class )->register_routes();
	}

	/**
	 * `admin_enqueue_scripts`: the Views menu on the Plan page.
	 */
	public function enqueue(): void {
		$this->container()->get( SavedViewsScreen::class )->enqueue();
	}

	/**
	 * `removable_query_args`: keep `saved` on the Plan page (SavedViewsScreen).
	 *
	 * @param mixed $args Query args.
	 * @return mixed
	 */
	public function removable_query_args( $args ) {
		return $this->container()->get( SavedViewsScreen::class )->keep_saved_param( $args );
	}

	/**
	 * `map_meta_cap`: `eorb_edit_saved_view` is allowed for the view's owner only.
	 *
	 * @param mixed $caps    Primitive caps.
	 * @param mixed $cap     Capability checked.
	 * @param mixed $user_id User ID.
	 * @param mixed $args    `[ view_id ]`.
	 * @return mixed
	 */
	public function map_meta_cap( $caps, $cap, $user_id, $args ) {
		if ( 'eorb_edit_saved_view' !== $cap ) {
			return $caps;
		}
		$view_id = is_array( $args ) && isset( $args[0] ) && is_numeric( $args[0] ) ? (int) $args[0] : 0;
		$view    = $this->container()->get( SavedViewRepository::class )->get( $view_id );

		return null !== $view && $view->is_owned_by( (int) $user_id ) ? array( 'eorb_view_plan' ) : array( 'do_not_allow' );
	}

	/**
	 * `deleted_user`: their views go with them.
	 *
	 * @param mixed $user_id Deleted user.
	 */
	public function deleted_user( $user_id ): void {
		if ( is_numeric( $user_id ) && (int) $user_id > 0 ) {
			$this->container()->get( SavedViewRepository::class )->delete_owned_by( (int) $user_id );
		}
	}

	/**
	 * Nothing to install: the table comes with the free plugin's schema.
	 */
	public function activate(): void {}

	/**
	 * Views stay when the module is off (Plan rule 8).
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
