<?php
/**
 * The approval record (EO-WF-038; M3-T43, M3-T44).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\ApprovalRecord;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Exports\ExportRepository;
use EditorialOrbit\Core\Exports\ExportService;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Settings\SettingsRegistry;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;
use EditorialOrbit\Modules\Plan\Labels\TaskLabels;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;

defined( 'ABSPATH' ) || exit;

/**
 * An area of GovernanceServiceProvider (loads with Workflows). Also loads the `governance`
 * script on the task page (⋯ More › Approval record, the disclosure line and warnings) and
 * on Settings (Activity log › Export approval records).
 */
final class ApprovalRecordServiceProvider implements ServiceProvider {

	public const SCRIPT = 'editorialorbit-governance';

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

		$container->singleton( ApprovalRecordRepository::class, static fn(): ApprovalRecordRepository => new ApprovalRecordRepository() );
		$container->singleton( ApprovalRecordBuilder::class, static fn( Container $c ): ApprovalRecordBuilder => new ApprovalRecordBuilder( $c->get( ApprovalRecordRepository::class ) ) );
		$container->singleton(
			ApprovalRecordService::class,
			static fn( Container $c ): ApprovalRecordService => new ApprovalRecordService(
				$c->get( ApprovalRecordBuilder::class ),
				$c->get( ApprovalRecordRepository::class ),
				$c->get( ExportRepository::class ),
				$c->get( ExportService::class ),
				$c->has( JobScheduler::class ) ? $c->get( JobScheduler::class ) : null,
				$c->get( ActivityLogger::class ),
				static fn( int $id ): ?Task => $c->get( TaskRepository::class )->get( $id ),
				static function ( ?int $campaign, ?string $label ) use ( $c ): ?array {
					$ids = null;
					if ( null !== $campaign && $c->has( CampaignRepository::class ) ) {
						$repository = $c->get( CampaignRepository::class );
						$found      = $repository->get( $campaign );
						$ids        = null === $found ? array() : $repository->task_ids( array_merge( array( $found->id ), $repository->descendant_ids( $found ) ) );
					}
					if ( null !== $label && $c->has( TaskLabels::class ) ) {
						$matching = $c->get( TaskLabels::class )->matching_task_ids( array( $label ) ) ?? array();
						$ids      = null === $ids ? $matching : array_values( array_intersect( $ids, $matching ) );
					}

					return $ids;
				}
			)
		);
		$container->singleton(
			ApprovalRecordController::class,
			static fn( Container $c ): ApprovalRecordController => new ApprovalRecordController(
				$c->get( ApprovalRecordService::class ),
				$c->get( ApprovalRecordBuilder::class ),
				$c->get( ApprovalRecordRepository::class ),
				$c->get( ExportService::class ),
				static fn( int $id ): ?Task => $c->get( TaskRepository::class )->get( $id )
			)
		);
	}

	/**
	 * Hooks.
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'rest_pre_serve_request', array( ApprovalRecordController::class, 'serve_file' ), 10, 2 );
		add_action( ApprovalRecordService::JOB, array( $this, 'run_job' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ), 20 );
		if ( did_action( 'init' ) ) {
			$this->register_export();
		} else {
			add_action( 'init', array( $this, 'register_export' ), 1 );
		}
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
	 * `rest_api_init`.
	 */
	public function register_routes(): void {
		$this->container()->get( ApprovalRecordController::class )->register_routes();
	}

	/**
	 * The `approval_record` export type.
	 */
	public function register_export(): void {
		if ( $this->container()->has( ExportService::class ) ) {
			$this->container()->get( ExportService::class )->register_type( ApprovalRecordService::TYPE, new ApprovalRecordExportType() );
		}
	}

	/**
	 * `eorb_approval_record_export`.
	 *
	 * @param mixed $payload `{export_id}`.
	 */
	public function run_job( $payload ): void {
		$id = is_array( $payload ) && isset( $payload['export_id'] ) ? (int) $payload['export_id'] : 0;
		if ( $id > 0 ) {
			$this->container()->get( ApprovalRecordService::class )->run_batch( $id );
		}
	}

	/**
	 * `admin_enqueue_scripts`: the governance script on the task page and Settings.
	 */
	public function enqueue(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading the page slug only.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( ! defined( 'EORB_PATH' ) || ! defined( 'EORB_FILE' ) ) {
			return;
		}
		if ( 'eorb-task' === $page && wp_script_is( 'editorialorbit-task', 'enqueued' ) ) {
			$this->load( 'editorialorbit-task' );
		} elseif ( 'eorb-settings' === $page && current_user_can( 'eorb_manage_settings' ) ) {
			$this->load( 'editorialorbit-settings' );
		}
	}

	/**
	 * Enqueue the bundle after its host script.
	 *
	 * @param string $after Host handle.
	 */
	private function load( string $after ): void {
		$asset_file = EORB_PATH . 'build/governance.asset.php';
		if ( ! is_readable( $asset_file ) ) {
			return;
		}
		$asset = require $asset_file;
		$deps  = is_array( $asset ) && isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? $asset['dependencies'] : array();
		$ver   = is_array( $asset ) && isset( $asset['version'] ) && is_string( $asset['version'] ) ? $asset['version'] : EORB_VERSION;
		$deps  = array_values( array_unique( array_merge( $deps, array( $after ) ) ) );

		wp_enqueue_script( self::SCRIPT, plugins_url( 'build/governance.js', EORB_FILE ), $deps, $ver, array( 'in_footer' => true ) );
		wp_set_script_translations( self::SCRIPT, 'editorialorbit', EORB_PATH . 'languages' );
		AssetLoader::translate_chunks( self::SCRIPT, is_array( $asset ) ? $asset : array(), 'editorialorbit', EORB_PATH . 'languages' );
		foreach ( $deps as $dep ) {
			if ( is_string( $dep ) && 0 === strpos( $dep, 'editorialorbit-ui-' ) && wp_style_is( $dep, 'registered' ) ) {
				wp_enqueue_style( $dep );
			}
		}
		if ( is_readable( EORB_PATH . 'build/governance.css' ) ) {
			wp_enqueue_style( self::SCRIPT, plugins_url( 'build/governance.css', EORB_FILE ), wp_style_is( 'editorialorbit-ui', 'registered' ) ? array( 'editorialorbit-ui' ) : array(), $ver );
			wp_style_add_data( self::SCRIPT, 'rtl', 'replace' );
		}
		wp_add_inline_script(
			self::SCRIPT,
			'window.eorbGovernance = ' . wp_json_encode(
				array(
					'can'           => array(
						'view_activity'   => current_user_can( 'eorb_view_activity' ),
						'manage_settings' => current_user_can( 'eorb_manage_settings' ),
					),
					// The AI-use note shows when AI help can exist: AI or Agent access on (SCR-SET-18).
					'aiNoteVisible' => $this->module_on( 'ai' ) || $this->module_on( 'agents' ),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Whether a module is on.
	 *
	 * @param string $module Module key.
	 */
	private function module_on( string $module ): bool {
		$container = $this->container();

		return $container->has( SettingsRegistry::class ) && $container->get( SettingsRegistry::class )->module_on( $module );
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
