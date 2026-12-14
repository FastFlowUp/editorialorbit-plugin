<?php
/**
 * One EditorialOrbit admin screen.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * What the menu and the mount node need to know about a screen.
 */
final class Screen {

	/**
	 * Build a screen definition.
	 *
	 * @param string      $slug       Page slug, e.g. `eorb-plan`.
	 * @param string      $label      Menu label (already translated).
	 * @param string      $capability Capability WordPress checks before opening the page.
	 * @param string|null $module     Module key that must be loaded, or null for Core.
	 * @param string      $entry      Script entry under assets/src/ (and data-eo-screen value).
	 * @param int         $position   Order in the menu.
	 * @param bool        $hidden     Reachable by URL but not listed in the menu.
	 */
	public function __construct(
		public readonly string $slug,
		public readonly string $label,
		public readonly string $capability,
		public readonly ?string $module,
		public readonly string $entry,
		public readonly int $position = 10,
		public readonly bool $hidden = false
	) {}
}
