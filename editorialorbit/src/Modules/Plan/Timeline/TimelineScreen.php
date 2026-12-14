<?php
/**
 * Plan › Timeline (M1-T51, SCR-PLAN-04, EO-PLAN-014): loads Pro's `plan-timeline` bundle on
 * the free Plan page.
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Timeline;

use EditorialOrbit\Core\Admin\AssetLoader;

defined( 'ABSPATH' ) || exit;

/**
 * The free plugin owns the Plan page (`admin.php?page=eorb-plan`) and shows a Timeline tab
 * only once a `timeline` view is registered (`window.editorialOrbit.plan.registerView`,
 * plan/views/registry.js). This class enqueues the bundle that registers it, for people with
 * `eorb_view_timeline`, and makes the free Plan script depend on it so the view is there
 * before the page mounts (a `view=timeline` link opens straight on the Timeline).
 *
 * Booted by CampaignsServiceProvider, so nothing loads while "Campaigns, timeline, saved views"
 * (`plan_pro`) is off. Hooks only; nothing runs before `admin_enqueue_scripts`.
 */
final class TimelineScreen {

	public const ENTRY = 'plan-timeline';

	public const PLAN_PAGE = 'eorb-plan';

	/** The free Plan page's script handle (Core/Admin/AssetLoader: `editorialorbit-<entry>`). */
	public const PLAN_HANDLE = 'editorialorbit-plan';

	/**
	 * Hook into wp-admin.
	 */
	public function register(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ), 20 );
	}

	/**
	 * Whether a request is the Plan page.
	 *
	 * @param array<string, mixed> $query The query string (`$_GET`).
	 */
	public static function applies( array $query ): bool {
		$page = isset( $query['page'] ) && is_string( $query['page'] ) ? sanitize_key( $query['page'] ) : '';

		return self::PLAN_PAGE === $page;
	}

	/**
	 * `admin_enqueue_scripts`: the bundle, its styles and those of the Orbit UI chunks it needs.
	 */
	public function enqueue(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading which screen to load.
		if ( ! self::applies( wp_unslash( $_GET ) ) || ! current_user_can( 'eorb_view_timeline' ) || ! defined( 'EORB_PATH' ) || ! defined( 'EORB_FILE' ) ) {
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
		self::load_before_plan( $handle );

		// WordPress doesn't enqueue a script dependency's stylesheet: add the chunks' styles.
		foreach ( $deps as $dep ) {
			if ( is_string( $dep ) && 0 === strpos( $dep, 'editorialorbit-ui' ) && wp_style_is( $dep, 'registered' ) ) {
				wp_enqueue_style( $dep );
			}
		}

		if ( is_readable( $dir . self::ENTRY . '.css' ) ) {
			wp_enqueue_style( $handle, $url . self::ENTRY . '.css', wp_style_is( 'editorialorbit-ui', 'registered' ) ? array( 'editorialorbit-ui' ) : array(), $ver );
			wp_style_add_data( $handle, 'rtl', 'replace' );
		}
	}

	/**
	 * Make the free Plan script depend on the bundle, so the view registers before it mounts.
	 *
	 * @param string $handle The bundle's handle.
	 */
	private static function load_before_plan( string $handle ): void {
		$plan = wp_scripts()->query( self::PLAN_HANDLE, 'registered' );
		if ( $plan instanceof \_WP_Dependency && ! in_array( $handle, $plan->deps, true ) ) {
			$plan->deps[] = $handle;
		}
	}
}
