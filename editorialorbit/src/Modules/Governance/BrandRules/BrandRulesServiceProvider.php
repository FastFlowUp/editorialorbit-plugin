<?php
/**
 * Brand rules: blocked terms, checked without AI on submit and approve (EO-SET-015, R45b, M3-T34,
 * M3-T35).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\BrandRules;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Exports\ExportService;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Settings\SettingsRepository;
use EditorialOrbit\Modules\Governance\BrandRules\Rest\BlockedTermsController;
use EditorialOrbit\Modules\Governance\Checks\CheckResultsRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;
use Throwable;
use WP_HTTP_Response;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Loaded with the workflow (GovernanceServiceProvider), whatever the AI module does. Adds the
 * `/brand-rules/*` term routes, `warnings.blocked_terms[]` on the answers of submit, complete
 * and approve, the checklist rule "No blocked terms", the `brand_terms` export, Settings ›
 * Brand rules and the editor's underlines.
 */
final class BrandRulesServiceProvider implements ServiceProvider {

	private const RUN_ROUTE = '#^/editorialorbit/v1/tasks/(\d+)/run/(submit|approve|complete)$#';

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

		$container->singleton( BrandTermsRepository::class, static fn(): BrandTermsRepository => new BrandTermsRepository() );
		if ( ! $container->has( CheckResultsRepository::class ) ) {
			$container->singleton( CheckResultsRepository::class, static fn(): CheckResultsRepository => new CheckResultsRepository() );
		}
		$container->singleton(
			BrandRulesService::class,
			static fn( Container $c ): BrandRulesService => new BrandRulesService(
				$c->get( BrandTermsRepository::class ),
				$c->has( ContentRepository::class ) ? $c->get( ContentRepository::class ) : null,
				$c->has( SettingsRepository::class ) ? $c->get( SettingsRepository::class ) : null,
				$c->get( CheckResultsRepository::class )
			)
		);
		$container->singleton( CsvImport::class, static fn( Container $c ): CsvImport => new CsvImport( $c->get( BrandTermsRepository::class ) ) );
		$container->singleton(
			BlockedTermsController::class,
			static fn( Container $c ): BlockedTermsController => new BlockedTermsController(
				$c->get( BrandRulesService::class ),
				$c->get( CsvImport::class ),
				$c->get( TaskRepository::class ),
				$c->has( ActivityLogger::class ) ? $c->get( ActivityLogger::class ) : null,
				$c->has( ExportService::class ) ? $c->get( ExportService::class ) : null
			)
		);
	}

	/**
	 * Hook in.
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'rest_post_dispatch', array( $this, 'run_response' ), 20, 3 );
		add_filter( 'eorb_checklist_rules', array( $this, 'checklist_rules' ) );
		add_filter( 'eorb_settings_tabs', array( $this, 'settings_tabs' ) );
		add_filter( 'eorb_activity_labels', array( $this, 'activity_labels' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ), 20 );
		add_action( 'init', array( $this, 'register_export' ), 20 );
	}

	/**
	 * Nothing to install: the table is in the schema.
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
		$this->get( BlockedTermsController::class )->register_routes();
	}

	/**
	 * `init`: the `brand_terms` export.
	 */
	public function register_export(): void {
		$c = $this->container;
		if ( null !== $c && $c->has( ExportService::class ) ) {
			$c->get( ExportService::class )->register_type( BrandTermsExport::TYPE, new BrandTermsExport( $c->get( BrandTermsRepository::class ) ) );
		}
	}

	/**
	 * `rest_post_dispatch`: `warnings.blocked_terms[]` on submit, complete and approve
	 * (TC-SET-015d). Never blocks: only the "No blocked terms" rule set to blocking can.
	 *
	 * @param mixed $response Response.
	 * @param mixed $server   Server.
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public function run_response( $response, $server, $request ) {
		unset( $server );
		if ( ! $response instanceof WP_HTTP_Response || ! $request instanceof WP_REST_Request || $response->get_status() >= 300 ) {
			return $response;
		}
		if ( 1 !== preg_match( self::RUN_ROUTE, $request->get_route(), $match ) ) {
			return $response;
		}
		$data = $response->get_data();
		if ( ! is_array( $data ) ) {
			return $response;
		}

		try {
			$service = $this->get( BrandRulesService::class );
			$trigger = 'submit' === $match[2] ? 'submit' : 'approve';
			if ( ! $service->checks_on( $trigger ) ) {
				return $response;
			}
			$task = $this->get( TaskRepository::class )->get( (int) $match[1] );
			if ( null === $task ) {
				return $response;
			}
			$lines = $service->check_at( $task, $trigger, get_current_user_id() );
		} catch ( Throwable $error ) {
			return $response;
		}

		$warnings                  = is_array( $data['warnings'] ?? null ) ? $data['warnings'] : array();
		$warnings['blocked_terms'] = $lines;
		$data['warnings']          = $warnings;
		$response->set_data( $data );

		return $response;
	}

	/**
	 * `eorb_checklist_rules`.
	 *
	 * @param mixed $rules Rules.
	 * @return mixed
	 */
	public function checklist_rules( $rules ) {
		if ( is_array( $rules ) ) {
			$rules[ NoBlockedTermsRule::KEY ] = NoBlockedTermsRule::class;
		}

		return $rules;
	}

	/**
	 * `eorb_settings_tabs`: Brand rules loads its own bundle.
	 *
	 * @param mixed $tabs Items.
	 * @return mixed
	 */
	public function settings_tabs( $tabs ) {
		if ( is_array( $tabs ) && isset( $tabs['brand-rules'] ) && is_array( $tabs['brand-rules'] ) ) {
			$tabs['brand-rules']['script'] = 'editorialorbit-settings-brand-rules';
		}

		return $tabs;
	}

	/**
	 * `eorb_activity_labels`.
	 *
	 * @param mixed $labels Labels.
	 * @return mixed
	 */
	public function activity_labels( $labels ) {
		if ( is_array( $labels ) ) {
			$labels['brand_rules.term_added']   = __( 'added a word to Brand rules', 'editorialorbit' );
			$labels['brand_rules.term_updated'] = __( 'changed a word in Brand rules', 'editorialorbit' );
			$labels['brand_rules.term_removed'] = __( 'removed a word from Brand rules', 'editorialorbit' );
			$labels['brand_rules.imported']     = __( 'imported a Brand rules list', 'editorialorbit' );
		}

		return $labels;
	}

	/**
	 * `admin_enqueue_scripts`: Settings › Brand rules, and the underlines on the task page.
	 */
	public function enqueue(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading the page slug only.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$c    = $this->container;
		if ( null === $c || ! $c->has( AssetLoader::class ) ) {
			return;
		}
		if ( 'eorb-settings' === $page && current_user_can( 'eorb_manage_settings' ) ) {
			self::after( $c->get( AssetLoader::class ), 'settings-brand-rules', 'editorialorbit-settings' );
		} elseif ( 'eorb-task' === $page && current_user_can( 'eorb_view_plan' ) ) {
			self::after( $c->get( AssetLoader::class ), 'brand-rules-editor', 'editorialorbit-task' );
		}
	}

	/**
	 * Enqueue an entry so it runs after its host script.
	 *
	 * @param AssetLoader $assets Loader.
	 * @param string      $entry  Entry.
	 * @param string      $host   Host handle.
	 */
	public static function after( AssetLoader $assets, string $entry, string $host ): void {
		if ( ! $assets->enqueue_entry( $entry ) ) {
			return;
		}
		$script = wp_scripts()->query( 'editorialorbit-' . $entry, 'registered' );
		if ( $script instanceof \_WP_Dependency && wp_script_is( $host, 'registered' ) && ! in_array( $host, $script->deps, true ) ) {
			$script->deps[] = $host;
		}
	}

	/**
	 * A service from the container.
	 *
	 * @template T of object
	 * @param class-string<T> $id Service.
	 * @phpstan-return T
	 * @return object
	 * @throws \LogicException Before register().
	 */
	private function get( $id ) {
		if ( null === $this->container ) {
			throw new \LogicException( 'BrandRulesServiceProvider used before register().' );
		}

		return $this->container->get( $id );
	}
}
