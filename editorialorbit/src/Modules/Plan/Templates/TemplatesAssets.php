<?php
/**
 * Loads the templates bundle (M1-T110; SCR-PLAN-14, SCR-PLAN-15, "+ New › Start from template").
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Templates;

use EditorialOrbit\Core\Admin\AssetLoader;

defined( 'ABSPATH' ) || exit;

/**
 * The free plugin prints "+ New" on every EditorialOrbit screen (Core/Admin/NewButtonItem,
 * script `editorialorbit-new-button`). Wherever that script is enqueued, and the person can
 * use templates, this loads Pro's `templates` bundle after it (and after the Settings and
 * task page scripts when those are on the page), so the bundle can fill their seams:
 * "+ New › Start from template…", Settings › Templates and the task page's More menu. The
 * campaign page asks the bundle to open Save as template.
 *
 * The bundle gets `window.eorbTemplates`: `{can:{manage_campaigns, create_tasks,
 * manage_settings}, settingsUrl, today}`. Runs only while `plan_pro` is on (this provider is
 * a child of the Plan module).
 */
final class TemplatesAssets {

	public const ENTRY = 'templates';

	public const HANDLE = 'editorialorbit-templates';

	/**
	 * Free scripts the bundle runs after, when they're on the page.
	 *
	 * @var list<string>
	 */
	public const AFTER = array( 'editorialorbit-new-button', 'editorialorbit-settings', 'editorialorbit-task' );

	/**
	 * What the person may do with templates.
	 *
	 * @return array{manage_campaigns: bool, create_tasks: bool, manage_settings: bool}
	 */
	public static function can(): array {
		return array(
			'manage_campaigns' => current_user_can( 'eorb_manage_campaigns' ),
			'create_tasks'     => current_user_can( 'eorb_create_tasks' ),
			'manage_settings'  => current_user_can( 'eorb_manage_settings' ),
		);
	}

	/**
	 * Whether to load: "+ New" is on the page, Pro is active, and the person can see Plan and
	 * create a task or campaign.
	 *
	 * @param array{manage_campaigns: bool, create_tasks: bool, manage_settings: bool} $can What the person may do.
	 */
	public static function applies( array $can ): bool {
		if ( ! wp_script_is( 'editorialorbit-new-button', 'enqueued' ) ) {
			return false;
		}
		if ( ! current_user_can( 'eorb_view_plan' ) ) {
			return false;
		}

		return $can['manage_campaigns'] || $can['create_tasks'];
	}

	/**
	 * `admin_enqueue_scripts` (late, after the free screens): the bundle and its styles.
	 */
	public function enqueue(): void {
		$can = self::can();
		if ( ! self::applies( $can ) || ! defined( 'EORB_PATH' ) || ! defined( 'EORB_FILE' ) ) {
			return;
		}

		$dir        = EORB_PATH . 'build/';
		$asset_file = $dir . self::ENTRY . '.asset.php';
		if ( ! is_readable( $asset_file ) ) {
			return;
		}

		$asset = require $asset_file;
		$deps  = is_array( $asset ) && isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? $asset['dependencies'] : array();
		$ver   = is_array( $asset ) && isset( $asset['version'] ) && is_string( $asset['version'] ) ? $asset['version'] : EORB_VERSION;
		foreach ( self::AFTER as $handle ) {
			if ( wp_script_is( $handle, 'enqueued' ) ) {
				$deps[] = $handle;
			}
		}
		$deps = array_values( array_unique( $deps ) );
		$url  = plugins_url( 'build/', EORB_FILE );

		wp_enqueue_script( self::HANDLE, $url . self::ENTRY . '.js', $deps, $ver, array( 'in_footer' => true ) );
		wp_set_script_translations( self::HANDLE, 'editorialorbit', EORB_PATH . 'languages' );
		AssetLoader::translate_chunks( self::HANDLE, is_array( $asset ) ? $asset : array(), 'editorialorbit', EORB_PATH . 'languages' );
		wp_add_inline_script( self::HANDLE, 'window.eorbTemplates = ' . wp_json_encode( self::data( $can ) ) . ';', 'before' );

		// WordPress doesn't enqueue a script dependency's stylesheet: add the chunks' styles.
		foreach ( $deps as $dep ) {
			if ( is_string( $dep ) && 0 === strpos( $dep, 'editorialorbit-ui-' ) && wp_style_is( $dep, 'registered' ) ) {
				wp_enqueue_style( $dep );
			}
		}
		if ( is_readable( $dir . self::ENTRY . '.css' ) ) {
			wp_enqueue_style( self::HANDLE, $url . self::ENTRY . '.css', wp_style_is( 'editorialorbit-ui', 'registered' ) ? array( 'editorialorbit-ui' ) : array(), $ver );
			wp_style_add_data( self::HANDLE, 'rtl', 'replace' );
		}
	}

	/**
	 * The bundle's data.
	 *
	 * @param array{manage_campaigns: bool, create_tasks: bool, manage_settings: bool} $can What the person may do.
	 * @return array<string, mixed>
	 */
	public static function data( array $can ): array {
		return array(
			'can'         => $can,
			'settingsUrl' => add_query_arg(
				array(
					'page' => 'eorb-settings',
					'tab'  => 'templates',
				),
				admin_url( 'admin.php' )
			),
			'today'       => wp_date( 'Y-m-d' ),
		);
	}
}
