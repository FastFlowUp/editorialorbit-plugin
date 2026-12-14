<?php
/**
 * Reference IDs outside the REST API: the admin bar search and the front-end search (M1-T69).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Refs;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use WP_Admin_Bar;

defined( 'ABSPATH' ) || exit;

/**
 * Added by PlanServiceProvider (needs its TaskRepository). `GET /refs/{ref}` stays with the
 * other Plan routes. Hook callbacks resolve services when they run; boot() only adds hooks.
 */
final class RefsServiceProvider implements ServiceProvider {

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Register the resolver and the search.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton( RefResolver::class, static fn( Container $c ): RefResolver => new RefResolver( $c->get( TaskRepository::class ) ) );
		$container->singleton( RefSearch::class, static fn( Container $c ): RefSearch => new RefSearch( $c->get( RefResolver::class ) ) );
	}

	/**
	 * Hook the admin bar form, its handler and the front-end search.
	 */
	public function boot(): void {
		add_action( 'admin_bar_menu', array( $this, 'admin_bar_menu' ), 82 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_styles' ) );
		add_action( 'admin_post_' . RefSearch::ACTION, array( $this, 'open' ) );
		add_action( 'template_redirect', array( $this, 'front_search' ), 5 );
	}

	/**
	 * `admin_bar_menu`.
	 *
	 * @param WP_Admin_Bar $admin_bar The admin bar.
	 */
	public function admin_bar_menu( WP_Admin_Bar $admin_bar ): void {
		$this->search()->add_node( $admin_bar );
	}

	/**
	 * `admin_enqueue_scripts`.
	 */
	public function enqueue_styles(): void {
		$this->search()->enqueue_styles();
	}

	/**
	 * `admin_post_eorb_open_ref`.
	 */
	public function open(): void {
		$this->search()->open();
	}

	/**
	 * `template_redirect`.
	 */
	public function front_search(): void {
		$this->search()->front_search();
	}

	/**
	 * Nothing to install.
	 */
	public function activate(): void {}

	/**
	 * Nothing to undo.
	 */
	public function deactivate(): void {}

	/**
	 * The search.
	 */
	private function search(): RefSearch {
		if ( null === $this->container ) {
			$this->container = \EditorialOrbit\Plugin::instance()->container();
		}

		return $this->container->get( RefSearch::class );
	}
}
