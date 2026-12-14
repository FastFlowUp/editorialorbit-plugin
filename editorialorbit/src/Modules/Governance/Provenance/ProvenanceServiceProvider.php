<?php
/**
 * AI provenance: records, the AI share and Details › AI use (M3-T45, M3-T46, EO-AI-015).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\Provenance;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Modules\Ai\AiRunner;
use EditorialOrbit\Modules\Governance\Disclosures\AiNote;
use EditorialOrbit\Modules\Governance\Provenance\Rest\AiUseController;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Loaded with the workflow, so records and the share are kept even while the AI module is off
 * (they are part of the approval record, EO-WF-038).
 */
final class ProvenanceServiceProvider implements ServiceProvider {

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
		$container->singleton( ProvenanceRepository::class, static fn(): ProvenanceRepository => new ProvenanceRepository() );
		$container->singleton(
			ProvenanceRecorder::class,
			static fn( Container $c ): ProvenanceRecorder => new ProvenanceRecorder(
				$c->get( ProvenanceRepository::class ),
				$c->get( TaskRepository::class ),
				$c->has( ContentRepository::class ) ? $c->get( ContentRepository::class ) : null
			)
		);
		$container->singleton(
			AiUseController::class,
			static fn( Container $c ): AiUseController => new AiUseController(
				$c->get( ProvenanceRepository::class ),
				$c->get( TaskRepository::class ),
				static function ( Task $task ) use ( $c ): bool {
					try {
						return $c->has( AiNote::class ) && $c->get( AiNote::class )->will_show( $task );
					} catch ( Throwable $error ) {
						return false;
					}
				}
			)
		);
	}

	/**
	 * Hook in.
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'eorb_ai_decision', array( $this, 'decision' ), 10, 4 );
		add_action( 'eorb_content_saved', array( $this, 'content_saved' ), 20 );
		add_filter( 'eorb_task_filters', array( $this, 'task_filters' ) );
	}

	/**
	 * `eorb_task_filters`: `ai_assisted: true` while the AI module is on or once any task had AI
	 * help, so Plan › List offers the AI-assisted filter and the AI share column (M3-T46).
	 *
	 * @param mixed $filters What the filter bar offers.
	 * @return mixed
	 */
	public function task_filters( $filters ) {
		if ( ! is_array( $filters ) ) {
			return $filters;
		}
		try {
			$c                      = $this->container();
			$filters['ai_assisted'] = $c->has( AiRunner::class ) || $c->get( ProvenanceRepository::class )->any_assisted();
		} catch ( Throwable $error ) {
			unset( $error );
		}

		return $filters;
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
		$this->container()->get( AiUseController::class )->register_routes();
	}

	/**
	 * `eorb_ai_decision`: an accepted suggestion on a task is recorded.
	 *
	 * @param mixed $feature  Feature.
	 * @param mixed $decision Decision.
	 * @param mixed $user_id  User.
	 * @param mixed $context  Context.
	 */
	public function decision( $feature, $decision, $user_id, $context ): void {
		if ( 'accepted' !== $decision || ! is_array( $context ) || empty( $context['task_id'] ) ) {
			return;
		}
		$this->container()->get( ProvenanceRecorder::class )->accepted(
			array_merge(
				$context,
				array(
					'feature' => (string) $feature,
					'user_id' => (int) $user_id,
				)
			)
		);
	}

	/**
	 * `eorb_content_saved`.
	 *
	 * @param mixed $content Content.
	 */
	public function content_saved( $content ): void {
		try {
			$this->container()->get( ProvenanceRecorder::class )->content_saved( $content );
		} catch ( Throwable $error ) {
			unset( $error ); // A save never fails because of the share.
		}
	}

	/**
	 * The container.
	 *
	 * @throws \LogicException Before register().
	 */
	private function container(): Container {
		if ( null === $this->container ) {
			throw new \LogicException( 'ProvenanceServiceProvider used before register().' );
		}

		return $this->container;
	}
}
