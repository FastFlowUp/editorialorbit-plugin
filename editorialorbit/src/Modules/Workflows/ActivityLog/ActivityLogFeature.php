<?php
/**
 * The site-wide Activity log's wiring (M1-T46), loaded by MultiStepExtension.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\ActivityLog;

use EditorialOrbit\Core\Activity\ActivityLabels;
use EditorialOrbit\Core\Activity\ActivityRetention;
use EditorialOrbit\Core\Activity\Rest\ActivityController;
use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Exports\ExportService;

defined( 'ABSPATH' ) || exit;

/**
 * Part of the Workflows extension (overview.md §2.1). Adds:
 * - the `/activity-log` routes;
 * - the `activity_log` CSV export type;
 * - Settings › Activity log (`tab=activity`, SCR-CORE-03): the module's `build/activity-log.js`
 *   registers the section inside the free Settings shell (codebase.md §2).
 *
 * MultiStepExtension calls register() and boot(); it is kept apart so the extension
 * stays small as multi-step workflows, the checklist and SLAs join it.
 */
final class ActivityLogFeature {

	/**
	 * Script and style handle of the Activity log section.
	 */
	public const SCRIPT = 'editorialorbit-activity-log';

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Register the Activity log services.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton( ActivityLogRepository::class, static fn(): ActivityLogRepository => new ActivityLogRepository() );
		$container->singleton(
			ActivityLogService::class,
			static fn( Container $c ): ActivityLogService => new ActivityLogService(
				$c->get( ActivityLogRepository::class ),
				$c->get( ActivityLabels::class ),
				$c->get( ActivityController::class )
			)
		);
		$container->singleton(
			ActivityLogExport::class,
			static fn( Container $c ): ActivityLogExport => new ActivityLogExport(
				$c->get( ActivityLogRepository::class ),
				$c->get( ActivityLogService::class ),
				$c->get( ActivityLabels::class )
			)
		);
		$container->singleton(
			ActivityLogController::class,
			static fn( Container $c ): ActivityLogController => new ActivityLogController(
				$c->get( ActivityLogService::class ),
				$c->get( ExportService::class )
			)
		);
	}

	/**
	 * Only hooks: services (and the database) are resolved inside the callbacks.
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'eorb_settings_tabs', array( $this, 'settings_tabs' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_settings_section' ), 20 );

		if ( did_action( 'init' ) ) {
			$this->register_export();
		} else {
			add_action( 'init', array( $this, 'register_export' ), 1 );
		}
	}

	/**
	 * Register the Activity log routes.
	 */
	public function register_routes(): void {
		$this->container()->get( ActivityLogController::class )->register_routes();
	}

	/**
	 * Register the `activity_log` export type with Core's ExportService.
	 */
	public function register_export(): void {
		$this->container()->get( ExportService::class )->register_type( ActivityLogExport::TYPE, $this->container()->get( ActivityLogExport::class ) );
	}

	/**
	 * `eorb_settings_tabs`: the Activity log item loads the module's section script.
	 *
	 * @param mixed $tabs Side-navigation items.
	 * @return mixed
	 */
	public function settings_tabs( $tabs ) {
		if ( is_array( $tabs ) && isset( $tabs['activity'] ) && is_array( $tabs['activity'] ) ) {
			$tabs['activity']['script'] = self::SCRIPT;
		}

		return $tabs;
	}

	/**
	 * `admin_enqueue_scripts`: on the Settings screen, load the Activity log section after
	 * the Settings shell (which exposes `editorialOrbit.settings.registerTab`), with the
	 * styles of the Orbit UI chunks it uses (table, filters, date).
	 */
	public function enqueue_settings_section(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading the page slug only.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'eorb-settings' !== $page || ! current_user_can( 'eorb_manage_settings' ) || ! defined( 'EORB_PATH' ) || ! defined( 'EORB_FILE' ) ) {
			return;
		}

		$dir        = EORB_PATH . 'build/';
		$asset_file = $dir . 'activity-log.asset.php';
		if ( ! is_readable( $asset_file ) ) {
			return;
		}

		$asset = require $asset_file;
		$deps  = is_array( $asset ) && isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? $asset['dependencies'] : array();
		$ver   = is_array( $asset ) && isset( $asset['version'] ) && is_string( $asset['version'] ) ? $asset['version'] : EORB_VERSION;
		$deps  = array_values( array_unique( array_merge( $deps, array( 'editorialorbit-settings' ) ) ) );
		$url   = plugins_url( 'build/', EORB_FILE );

		wp_enqueue_script( self::SCRIPT, $url . 'activity-log.js', $deps, $ver, array( 'in_footer' => true ) );
		wp_set_script_translations( self::SCRIPT, 'editorialorbit', EORB_PATH . 'languages' );
		AssetLoader::translate_chunks( self::SCRIPT, is_array( $asset ) ? $asset : array(), 'editorialorbit', EORB_PATH . 'languages' );
		// The intro names the kept period (R137); the section refreshes it from `/activity-log/filters`.
		wp_add_inline_script( self::SCRIPT, 'window.eorbActivityLog = ' . wp_json_encode( array( 'retentionDays' => ActivityRetention::current() ) ) . ';', 'before' );

		// WordPress doesn't enqueue a script dependency's stylesheet: add the chunks' styles.
		foreach ( $deps as $dep ) {
			if ( is_string( $dep ) && 0 === strpos( $dep, 'editorialorbit-ui-' ) && wp_style_is( $dep, 'registered' ) ) {
				wp_enqueue_style( $dep );
			}
		}

		if ( is_readable( $dir . 'activity-log.css' ) ) {
			wp_enqueue_style( self::SCRIPT, $url . 'activity-log.css', wp_style_is( 'editorialorbit-ui', 'registered' ) ? array( 'editorialorbit-ui' ) : array(), $ver );
			wp_style_add_data( self::SCRIPT, 'rtl', 'replace' );
		}
	}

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
