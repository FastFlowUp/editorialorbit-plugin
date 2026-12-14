<?php
/**
 * Check results and the automatic brand-voice check (M3-T40, EO-AI-014).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\Checks;

use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Modules\Ai\AiSettings;
use EditorialOrbit\Modules\Ai\BrandVoice\BrandVoiceProfile;
use EditorialOrbit\Modules\Ai\Features\BrandCheck;
use EditorialOrbit\Modules\Ai\SpendGuard;
use EditorialOrbit\Modules\Governance\BrandRules\BrandRulesServiceProvider;
use EditorialOrbit\Modules\Governance\Checks\Rest\ChecksController;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Loaded with the workflow. The brand-voice parts run only while the AI module's services are
 * in the container (the module is on); the results, the routes and the checklist rule stay.
 */
final class ChecksServiceProvider implements ServiceProvider {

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
		if ( ! $container->has( CheckResultsRepository::class ) ) {
			$container->singleton( CheckResultsRepository::class, static fn(): CheckResultsRepository => new CheckResultsRepository() );
		}
		$container->singleton(
			BrandCheckOnSubmit::class,
			static fn( Container $c ): BrandCheckOnSubmit => new BrandCheckOnSubmit(
				$c->get( CheckResultsRepository::class ),
				$c->get( TaskRepository::class ),
				$c->has( ContentRepository::class ) ? $c->get( ContentRepository::class ) : null,
				$c->has( JobScheduler::class ) ? $c->get( JobScheduler::class ) : null,
				$c->has( Notifier::class ) ? $c->get( Notifier::class ) : null,
				static fn(): ?array => self::ai( $c )
			)
		);
		$container->singleton(
			ChecksController::class,
			static fn( Container $c ): ChecksController => new ChecksController(
				$c->get( CheckResultsRepository::class ),
				$c->get( TaskRepository::class ),
				$c->has( ContentRepository::class ) ? $c->get( ContentRepository::class ) : null,
				$c->get( BrandCheckOnSubmit::class ),
				static fn(): bool => $c->has( SpendGuard::class ) && $c->get( SpendGuard::class )->cap_reached()
			)
		);
	}

	/**
	 * Hook in.
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'eorb_task_submitted', array( $this, 'task_submitted' ), 20, 2 );
		add_action( BrandCheckOnSubmit::HOOK, array( $this, 'run_job' ) );
		add_filter( 'eorb_checklist_rules', array( $this, 'checklist_rules' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ), 22 );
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
	 * The AI services while the module is on.
	 *
	 * @param Container $c Container.
	 * @return array{0: BrandCheck, 1: BrandVoiceProfile, 2: AiSettings}|null
	 */
	private static function ai( Container $c ): ?array {
		if ( ! $c->has( BrandCheck::class ) || ! $c->has( BrandVoiceProfile::class ) || ! $c->has( AiSettings::class ) ) {
			return null;
		}

		return array( $c->get( BrandCheck::class ), $c->get( BrandVoiceProfile::class ), $c->get( AiSettings::class ) );
	}

	/**
	 * `rest_api_init`.
	 */
	public function register_routes(): void {
		$this->container()->get( ChecksController::class )->register_routes();
	}

	/**
	 * `eorb_task_submitted`.
	 *
	 * @param mixed $task    Task.
	 * @param mixed $user_id User.
	 */
	public function task_submitted( $task, $user_id ): void {
		try {
			$this->container()->get( BrandCheckOnSubmit::class )->submitted( $task, $user_id );
		} catch ( Throwable $error ) {
			unset( $error ); // Submit never fails because of the check.
		}
	}

	/**
	 * `eorb_brand_check_on_submit`.
	 *
	 * @param mixed $payload Payload.
	 */
	public function run_job( $payload ): void {
		$this->container()->get( BrandCheckOnSubmit::class )->run( $payload );
	}

	/**
	 * `eorb_checklist_rules`.
	 *
	 * @param mixed $rules Rules.
	 * @return mixed
	 */
	public function checklist_rules( $rules ) {
		if ( is_array( $rules ) ) {
			$rules[ BrandCheckRule::KEY ] = BrandCheckRule::class;
		}

		return $rules;
	}

	/**
	 * `admin_enqueue_scripts`: the Steps panel line and Details › AI use on the task page.
	 */
	public function enqueue(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading the page slug only.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$c    = $this->container();
		if ( 'eorb-task' === $page && current_user_can( 'eorb_view_plan' ) && $c->has( AssetLoader::class ) ) {
			BrandRulesServiceProvider::after( $c->get( AssetLoader::class ), 'task-governance', 'editorialorbit-task' );
		}
	}

	/**
	 * The container.
	 *
	 * @throws \LogicException Before register().
	 */
	private function container(): Container {
		if ( null === $this->container ) {
			throw new \LogicException( 'ChecksServiceProvider used before register().' );
		}

		return $this->container;
	}
}
