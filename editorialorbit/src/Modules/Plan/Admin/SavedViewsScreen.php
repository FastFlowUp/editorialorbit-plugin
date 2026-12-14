<?php
/**
 * Loads the Views menu (SCR-PLAN-09) into the free Plan page.
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Admin;

use EditorialOrbit\Core\Admin\AssetLoader;

defined( 'ABSPATH' ) || exit;

/**
 * The free plugin owns the Plan page (`admin.php?page=eorb-plan`) and leaves a slot for the
 * Views menu (`window.editorialOrbit.plan.registerViewsMenu`, plan/saved-views/slot.js). On
 * that page this loads Pro's `saved-views` bundle, which fills the slot. Without Pro or with
 * `plan_pro` off, nothing loads and the menu isn't shown (SCR-PLAN-09 "Module off").
 *
 * The bundle also gets `window.editorialOrbitSavedViews.roles`: the roles that can open Plan,
 * for "Who sees it".
 *
 * `saved` (IA: `eorb-plan&saved={id}`) is one of core's removable query args (the "Settings
 * saved" flag), so `wp_admin_canonical_url()` would strip it on load and a reload or shared
 * link would lose the view. keep_saved_param() takes it off that list on the Plan page only.
 */
final class SavedViewsScreen {

	public const PAGE = 'eorb-plan';

	public const ENTRY = 'saved-views';

	/**
	 * Whether a request is for the Plan page.
	 *
	 * @param array<string, mixed> $query The query string (`$_GET`).
	 */
	public static function applies( array $query ): bool {
		return isset( $query['page'] ) && is_string( $query['page'] ) && self::PAGE === sanitize_key( $query['page'] );
	}

	/**
	 * Roles that hold `eorb_view_plan`, as `{slug, name}`.
	 *
	 * @return list<array{slug: string, name: string}>
	 */
	public static function plan_roles(): array {
		$out = array();
		foreach ( wp_roles()->roles as $slug => $role ) {
			$caps = isset( $role['capabilities'] ) && is_array( $role['capabilities'] ) ? $role['capabilities'] : array();
			if ( empty( $caps['eorb_view_plan'] ) ) {
				continue;
			}
			$out[] = array(
				'slug' => (string) $slug,
				'name' => translate_user_role( isset( $role['name'] ) ? (string) $role['name'] : (string) $slug ),
			);
		}

		return $out;
	}

	/**
	 * `removable_query_args`: keep `saved` in the Plan page URL.
	 *
	 * @param mixed $args Query args core removes from the address bar.
	 * @return mixed
	 */
	public function keep_saved_param( $args ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading which screen this is.
		if ( ! is_array( $args ) || ! self::applies( wp_unslash( $_GET ) ) ) {
			return $args;
		}

		return array_values( array_diff( $args, array( 'saved' ) ) );
	}

	/**
	 * `admin_enqueue_scripts`: the bundle and its styles.
	 */
	public function enqueue(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading which screen to load.
		if ( ! self::applies( wp_unslash( $_GET ) ) || ! current_user_can( 'eorb_view_plan' ) || ! defined( 'EORB_PATH' ) || ! defined( 'EORB_FILE' ) ) {
			return;
		}

		$dir        = EORB_PATH . 'build/';
		$asset_file = $dir . self::ENTRY . '.asset.php';
		if ( ! is_readable( $asset_file ) ) {
			return;
		}

		$asset  = require $asset_file;
		$deps   = is_array( $asset ) && isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? $asset['dependencies'] : array();
		$ver    = is_array( $asset ) && isset( $asset['version'] ) && is_string( $asset['version'] ) ? $asset['version'] : EORB_VERSION;
		$url    = plugins_url( 'build/', EORB_FILE );
		$handle = 'editorialorbit-' . self::ENTRY;

		wp_enqueue_script( $handle, $url . self::ENTRY . '.js', $deps, $ver, array( 'in_footer' => true ) );
		wp_set_script_translations( $handle, 'editorialorbit', EORB_PATH . 'languages' );
		AssetLoader::translate_chunks( $handle, is_array( $asset ) ? $asset : array(), 'editorialorbit', EORB_PATH . 'languages' );
		wp_add_inline_script(
			$handle,
			'window.editorialOrbitSavedViews = ' . wp_json_encode( array( 'roles' => self::plan_roles() ) ) . ';',
			'before'
		);

		if ( is_readable( $dir . self::ENTRY . '.css' ) ) {
			wp_enqueue_style( $handle, $url . self::ENTRY . '.css', wp_style_is( 'editorialorbit-ui', 'registered' ) ? array( 'editorialorbit-ui' ) : array(), $ver );
			wp_style_add_data( $handle, 'rtl', 'replace' );
		}
	}
}
