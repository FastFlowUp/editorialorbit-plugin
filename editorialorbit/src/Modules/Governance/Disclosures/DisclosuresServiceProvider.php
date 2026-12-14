<?php
/**
 * Disclosures and the AI-use note (EO-SET-018, EO-AI-016; M3-T41, M3-T42, M3-T47).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\Disclosures;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Settings\SettingsRegistry;
use EditorialOrbit\Core\Settings\SettingsRepository;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;
use EditorialOrbit\Modules\Plan\Labels\TaskLabels;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Editor\Content;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * An area of GovernanceServiceProvider (loads with Workflows). boot() only adds hooks; every
 * callback resolves its services when it runs.
 */
final class DisclosuresServiceProvider implements ServiceProvider {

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

		$container->singleton( DisclosureRuleRepository::class, static fn(): DisclosureRuleRepository => new DisclosureRuleRepository() );
		$container->singleton(
			DisclosureRules::class,
			static fn( Container $c ): DisclosureRules => new DisclosureRules(
				$c->get( DisclosureRuleRepository::class ),
				static function ( Task $task ) use ( $c ): array {
					if ( ! $c->has( TaskLabels::class ) ) {
						return array();
					}
					return $c->get( TaskLabels::class )->for_tasks( array( $task ) )[ $task->id ] ?? array();
				},
				static function ( Task $task ) use ( $c ): array {
					if ( null === $task->campaign_id || ! $c->has( CampaignRepository::class ) ) {
						return null === $task->campaign_id ? array() : array( $task->campaign_id );
					}
					$campaign = $c->get( CampaignRepository::class )->get( $task->campaign_id );

					return null === $campaign ? array( $task->campaign_id ) : array_merge( array( $campaign->id ), $campaign->ancestor_ids() );
				},
				static fn( int $id ): ?Task => $c->get( TaskRepository::class )->get( $id )
			)
		);
		$container->singleton(
			AiNote::class,
			static fn( Container $c ): AiNote => new AiNote(
				static fn() => $c->has( SettingsRepository::class ) ? $c->get( SettingsRepository::class )->get( BrandRulesTab::KEY, 'ai_note' ) : null
			)
		);
		$container->singleton(
			PostBlocks::class,
			static fn( Container $c ): PostBlocks => new PostBlocks(
				$c->get( DisclosureRules::class ),
				$c->get( AiNote::class ),
				static fn( int $id ): ?Task => $c->get( TaskRepository::class )->get( $id )
			)
		);
		$container->singleton(
			DisclosureWarnings::class,
			static fn( Container $c ): DisclosureWarnings => new DisclosureWarnings(
				$c->get( DisclosureRules::class ),
				static function ( int $id ) use ( $c ): ?Task {
					$repository = $c->get( TaskRepository::class );
					$repository->forget( $id );
					return $repository->get( $id );
				},
				static fn( int $task_id ): ?Content => $c->get( ContentRepository::class )->find_by_task( $task_id )
			)
		);
		$container->singleton(
			DisclosuresController::class,
			static fn( Container $c ): DisclosuresController => new DisclosuresController(
				$c->get( DisclosureRules::class ),
				$c->get( AiNote::class ),
				$c->get( ActivityLogger::class ),
				static function ( int $id ) use ( $c ): ?Task {
					$repository = $c->get( TaskRepository::class );
					$repository->forget( $id );
					return $repository->get( $id );
				}
			)
		);
	}

	/**
	 * Hooks.
	 */
	public function boot(): void {
		$container = $this->container();
		if ( $container->has( SettingsRegistry::class ) ) {
			$container->get( SettingsRegistry::class )->add_schema( new BrandRulesTab() );
		}

		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'eorb_content_to_blocks', array( $this, 'content_to_blocks' ), 20, 3 );
		add_filter( 'rest_post_dispatch', array( $this, 'run_response' ), 20, 3 );
		add_filter( 'eorb_brand_rules_check_result', array( $this, 'check_result' ), 10, 2 );
		add_filter( 'eorb_checklist_rules', array( $this, 'checklist_rules' ) );
		add_action( 'eorb_content_synced', array( $this, 'content_synced' ), 10, 2 );
		add_filter( 'eorb_publish_target_payload', array( $this, 'target_payload' ), 10, 3 );
		add_action( 'eorb_hub_publication_received', array( $this, 'publication_received' ), 10, 2 );
	}

	/**
	 * Nothing to install: the table comes with the schema.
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
		$this->container()->get( DisclosuresController::class )->register_routes();
	}

	/**
	 * `eorb_content_to_blocks`.
	 *
	 * @param mixed $markup  Markup.
	 * @param mixed $doc     Doc.
	 * @param mixed $content Content.
	 * @return mixed
	 */
	public function content_to_blocks( $markup, $doc, $content ) {
		return $this->container()->get( PostBlocks::class )->filter( $markup, $doc, $content );
	}

	/**
	 * `rest_post_dispatch`.
	 *
	 * @param mixed $response Response.
	 * @param mixed $server   Server.
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public function run_response( $response, $server, $request ) {
		return $this->container()->get( DisclosureWarnings::class )->filter_response( $response, $server, $request );
	}

	/**
	 * `eorb_brand_rules_check_result`.
	 *
	 * @param mixed $result Result.
	 * @param mixed $task   Task.
	 * @return mixed
	 */
	public function check_result( $result, $task ) {
		return $this->container()->get( DisclosureWarnings::class )->filter_check( $result, $task );
	}

	/**
	 * `eorb_checklist_rules`: "Required disclosures present".
	 *
	 * @param mixed $rules Key => class or rule.
	 * @return mixed
	 */
	public function checklist_rules( $rules ) {
		if ( ! is_array( $rules ) ) {
			return $rules;
		}
		$rules['required_disclosures'] = new RequiredDisclosuresRule( $this->container()->get( DisclosureRules::class ) );

		return $rules;
	}

	/**
	 * `eorb_content_synced`: `_eorb_ai_assisted` on the linked post.
	 *
	 * @param mixed $content Content.
	 * @param mixed $post_id Post.
	 */
	public function content_synced( $content, $post_id ): void {
		if ( ! $content instanceof Content ) {
			return;
		}
		$task = $this->container()->get( TaskRepository::class )->get( $content->task_id );
		if ( $task instanceof Task ) {
			AiNote::mark_post( $task, (int) $post_id );
		}
	}

	/**
	 * `eorb_publish_target_payload`: tell the connected site whether AI helped (EO-AI-016).
	 *
	 * @param mixed $payload Payload.
	 * @param mixed $target  Target.
	 * @param mixed $task    Task.
	 * @return mixed
	 */
	public function target_payload( $payload, $target, $task ) {
		unset( $target );
		if ( is_array( $payload ) && $task instanceof Task && $task->ai_assisted ) {
			$payload['ai_assisted'] = true;
		}

		return $payload;
	}

	/**
	 * `eorb_hub_publication_received` (on a connected site): keep `_eorb_ai_assisted`.
	 *
	 * @param mixed $post_id Post.
	 * @param mixed $payload Payload.
	 */
	public function publication_received( $post_id, $payload ): void {
		try {
			if ( is_array( $payload ) && true === ( $payload['ai_assisted'] ?? null ) && is_numeric( $post_id ) && (int) $post_id > 0 ) {
				update_post_meta( (int) $post_id, AiNote::META, '1' );
			}
		} catch ( Throwable $error ) {
			return;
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
