<?php
/**
 * Every EditorialOrbit admin screen, and the mount node each one prints.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Admin;

use EditorialOrbit\Core\Modules\ModuleLoader;

defined( 'ABSPATH' ) || exit;

/**
 * Screens are added by Core and by modules; the menu shows the ones the user may open.
 */
final class ScreenRegistry {

	/**
	 * Screens by slug.
	 *
	 * @var array<string, Screen>
	 */
	private array $screens = array();

	/**
	 * Build the registry.
	 *
	 * @param ModuleLoader $modules Which modules loaded.
	 */
	public function __construct( private ModuleLoader $modules ) {}

	/**
	 * Add or replace a screen.
	 *
	 * @param Screen $screen Screen to add.
	 */
	public function add( Screen $screen ): void {
		$this->screens[ $screen->slug ] = $screen;
	}

	/**
	 * A screen by slug.
	 *
	 * @param string $slug Page slug.
	 */
	public function get( string $slug ): ?Screen {
		return $this->screens[ $slug ] ?? null;
	}

	/**
	 * Screens whose module loaded, in menu order.
	 *
	 * @return array<int, Screen>
	 */
	public function available(): array {
		$screens = array_filter(
			$this->screens,
			fn( Screen $screen ): bool => null === $screen->module || $this->modules->is_effective( $screen->module )
		);

		usort( $screens, static fn( Screen $a, Screen $b ): int => $a->position <=> $b->position );

		return $screens;
	}

	/**
	 * Visible menu items the current user may open, in order.
	 *
	 * @return array<int, Screen>
	 */
	public function menu_items_for_current_user(): array {
		return array_values(
			array_filter(
				$this->available(),
				static fn( Screen $screen ): bool => ! $screen->hidden && current_user_can( $screen->capability ) // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- capability comes from the screen definition.
			)
		);
	}

	/**
	 * Print the mount node for a screen. React replaces the fallback when it loads.
	 *
	 * The page's only `h1` is the PageHeader React renders (R306): no hidden server heading,
	 * so screen readers hear the title once. `hr.wp-header-end` marks where core's
	 * `common.js` places notices, the way core's own screens do.
	 *
	 * @param Screen               $screen  Screen to render.
	 * @param array<string, mixed> $boot    Boot data for the screen's script.
	 * @param string               $notices Folded notices from SiteNotices::render().
	 */
	public function render( Screen $screen, array $boot, string $notices = '' ): void {
		if ( ! str_contains( $notices, 'wp-header-end' ) ) {
			$notices = '<hr class="wp-header-end" hidden />' . $notices;
		}

		printf(
			'<div class="wrap eo-screen">%4$s<div id="eo-app" class="eo-root" data-eo-screen="%1$s" data-eo-boot="%2$s"><p class="eo-screen__loading">%3$s</p></div></div>',
			esc_attr( $screen->entry ),
			esc_attr( (string) wp_json_encode( $boot ) ),
			esc_html__( 'Loading…', 'editorialorbit' ),
			$notices // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SiteNotices::render(): notices printed by core and plugins on their own hooks.
		);
	}
}
