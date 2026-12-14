<?php
/**
 * The AI module (key `ai`, M3-T20…T28, T33, T39, T62): the customer's own key (Claude, OpenAI),
 * WordPress core AI on 7.0+, or managed AI through EditorialOrbit Cloud.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Ai;

defined( 'ABSPATH' ) || exit;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Exports\ExportService;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\Security\RateLimiter;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Settings\SettingsRegistry;
use EditorialOrbit\Core\Settings\SettingsRepository;
use EditorialOrbit\Modules\Ai\BrandVoice\BrandVoiceProfile;
use EditorialOrbit\Modules\Ai\BrandVoice\VoiceLearner;
use EditorialOrbit\Modules\Ai\Features\AltText;
use EditorialOrbit\Modules\Ai\Features\BrandCheck;
use EditorialOrbit\Modules\Ai\Features\BriefDraft;
use EditorialOrbit\Modules\Ai\Features\FeaturedImageSuggest;
use EditorialOrbit\Modules\Ai\Features\GeoTips;
use EditorialOrbit\Modules\Ai\Features\MetaDescription;
use EditorialOrbit\Modules\Ai\Features\Seo;
use EditorialOrbit\Modules\Ai\Jobs\AltTextBatchJob;
use EditorialOrbit\Modules\Ai\Providers\AnthropicProvider;
use EditorialOrbit\Modules\Ai\Providers\CloudAiProvider;
use EditorialOrbit\Modules\Ai\Providers\OpenAiProvider;
use EditorialOrbit\Modules\Ai\Providers\WpCoreAiProvider;
use EditorialOrbit\Modules\Ai\Rest\AiController;
use EditorialOrbit\Modules\Ai\Rest\AltTextController;
use EditorialOrbit\Modules\Ai\Rest\BrandVoiceController;
use EditorialOrbit\Modules\Ai\Rest\UsageController;
use EditorialOrbit\Modules\Cloud\CloudClient;
use EditorialOrbit\Modules\Governance\BrandRules\BrandRulesService;
use EditorialOrbit\Modules\Governance\BrandRules\BrandRulesServiceProvider;
use EditorialOrbit\Modules\Governance\BrandRules\BrandTermsRepository;
use EditorialOrbit\Modules\Governance\Checks\CheckResultsRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Editor\DetachedEditorSidebar;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;
use EditorialOrbit\Providers\ProviderRegistry;
use Throwable;

/**
 * Loaded by the module loader when `ai` is on. When it is off, every `/ai/*` route, the AI tab,
 * the editor's ✦ AI panel and the Alt text review are gone; `eorb_ai_usage` and
 * `eorb_settings_ai` are kept (AI rule 8). Brand rules keep working without it (R45b).
 */
final class AiServiceProvider implements ServiceProvider {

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

		if ( ! $container->has( ProviderRegistry::class ) ) {
			$container->singleton( ProviderRegistry::class, static fn(): ProviderRegistry => new ProviderRegistry() );
		}
		if ( ! $container->has( RateLimiter::class ) ) {
			$container->singleton( RateLimiter::class, static fn(): RateLimiter => new RateLimiter() );
		}
		if ( ! $container->has( BrandTermsRepository::class ) ) {
			$container->singleton( BrandTermsRepository::class, static fn(): BrandTermsRepository => new BrandTermsRepository() );
		}
		if ( ! $container->has( CheckResultsRepository::class ) ) {
			$container->singleton( CheckResultsRepository::class, static fn(): CheckResultsRepository => new CheckResultsRepository() );
		}
		if ( ! $container->has( BrandRulesService::class ) ) {
			$container->singleton(
				BrandRulesService::class,
				static fn( Container $c ): BrandRulesService => new BrandRulesService(
					$c->get( BrandTermsRepository::class ),
					$c->has( ContentRepository::class ) ? $c->get( ContentRepository::class ) : null,
					$c->has( SettingsRepository::class ) ? $c->get( SettingsRepository::class ) : null,
					$c->get( CheckResultsRepository::class )
				)
			);
		}

		$container->singleton( PriceTable::class, static fn(): PriceTable => new PriceTable() );
		$container->singleton( AiSettings::class, static fn( Container $c ): AiSettings => new AiSettings( $c->get( SettingsRepository::class ) ) );
		$container->singleton( UsageRepository::class, static fn(): UsageRepository => new UsageRepository() );
		$container->singleton(
			SpendGuard::class,
			static fn( Container $c ): SpendGuard => new SpendGuard(
				$c->get( AiSettings::class ),
				$c->get( UsageRepository::class ),
				$c->get( RateLimiter::class ),
				$c->has( Notifier::class ) ? $c->get( Notifier::class ) : null
			)
		);
		$container->singleton(
			AiRunner::class,
			static fn( Container $c ): AiRunner => new AiRunner( $c->get( ProviderRegistry::class ), $c->get( AiSettings::class ), $c->get( SpendGuard::class ), $c->get( UsageRepository::class ) )
		);
		$container->singleton(
			BrandVoiceProfile::class,
			static fn( Container $c ): BrandVoiceProfile => new BrandVoiceProfile(
				$c->get( SettingsRepository::class ),
				$c->get( BrandTermsRepository::class ),
				$c->has( ActivityLogger::class ) ? $c->get( ActivityLogger::class ) : null
			)
		);
		$container->singleton( Seo::class, static fn( Container $c ): Seo => new Seo( $c->get( AiRunner::class ), $c->get( BrandVoiceProfile::class ) ) );
		$container->singleton( MetaDescription::class, static fn( Container $c ): MetaDescription => new MetaDescription( $c->get( AiRunner::class ), $c->get( BrandVoiceProfile::class ) ) );
		$container->singleton( BriefDraft::class, static fn( Container $c ): BriefDraft => new BriefDraft( $c->get( AiRunner::class ), $c->get( BrandVoiceProfile::class ) ) );
		$container->singleton( AltText::class, static fn( Container $c ): AltText => new AltText( $c->get( AiRunner::class ) ) );
		$container->singleton( FeaturedImageSuggest::class, static fn( Container $c ): FeaturedImageSuggest => new FeaturedImageSuggest( $c->get( AiRunner::class ) ) );
		$container->singleton( GeoTips::class, static fn( Container $c ): GeoTips => new GeoTips( $c->get( AiRunner::class ), $c->get( BrandVoiceProfile::class ) ) );
		$container->singleton( VoiceLearner::class, static fn( Container $c ): VoiceLearner => new VoiceLearner( $c->get( AiRunner::class ) ) );
		$container->singleton(
			BrandCheck::class,
			static fn( Container $c ): BrandCheck => new BrandCheck( $c->get( AiRunner::class ), $c->get( BrandVoiceProfile::class ), $c->get( BrandRulesService::class ), $c->get( CheckResultsRepository::class ) )
		);
		$container->singleton( AltTextBatchJob::class, static fn( Container $c ): AltTextBatchJob => new AltTextBatchJob( $c->get( AltText::class ) ) );

		$container->singleton(
			AiController::class,
			static fn( Container $c ): AiController => new AiController(
				$c->get( AiRunner::class ),
				$c->get( ProviderRegistry::class ),
				$c->get( Seo::class ),
				$c->get( MetaDescription::class ),
				$c->get( BrandCheck::class ),
				$c->get( BriefDraft::class ),
				$c->get( FeaturedImageSuggest::class ),
				$c->get( TaskRepository::class ),
				$c->has( ContentRepository::class ) ? $c->get( ContentRepository::class ) : null,
				$c->has( ActivityLogger::class ) ? $c->get( ActivityLogger::class ) : null,
				$c->get( GeoTips::class )
			)
		);
		$container->singleton(
			UsageController::class,
			static fn( Container $c ): UsageController => new UsageController( $c->get( UsageRepository::class ), $c->get( SpendGuard::class ), $c->has( ExportService::class ) ? $c->get( ExportService::class ) : null )
		);
		$container->singleton( BrandVoiceController::class, static fn( Container $c ): BrandVoiceController => new BrandVoiceController( $c->get( BrandVoiceProfile::class ), $c->get( VoiceLearner::class ) ) );
		$container->singleton(
			AltTextController::class,
			static fn( Container $c ): AltTextController => new AltTextController(
				$c->get( AltText::class ),
				$c->has( JobScheduler::class ) ? $c->get( JobScheduler::class ) : null,
				$c->get( TaskRepository::class ),
				$c->has( ActivityLogger::class ) ? $c->get( ActivityLogger::class ) : null
			)
		);
	}

	/**
	 * Hook in.
	 */
	public function boot(): void {
		$c = $this->container();
		add_filter( 'eorb_ai_providers', array( $this, 'providers' ) );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( AltTextBatchJob::HOOK, array( $this, 'run_alt_text_batch' ) );
		add_filter( 'eorb_activity_labels', array( $this, 'activity_labels' ) );
		add_filter( 'eorb_settings_tabs', array( $this, 'settings_tabs' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ), 21 );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_block_editor' ), 11 );
		add_action( 'eorb_settings_saved', array( $this, 'settings_saved' ), 10, 1 );
		add_action( 'init', array( $this, 'register_export' ), 20 );

		if ( $c->has( SettingsRegistry::class ) ) {
			$c->get( SettingsRegistry::class )->add_schema( new AiTab( class_exists( CloudClient::class ) ) );
		}

		( new AltTextAdmin(
			static fn(): bool => $c->get( AiRunner::class )->supports_images( 'alt_text' ),
			static fn(): ?AssetLoader => $c->has( AssetLoader::class ) ? $c->get( AssetLoader::class ) : null,
			static fn(): ?JobScheduler => $c->has( JobScheduler::class ) ? $c->get( JobScheduler::class ) : null
		) )->register();
	}

	/**
	 * Nothing to install: the tables are in the schema.
	 */
	public function activate(): void {
	}

	/**
	 * Nothing to undo.
	 */
	public function deactivate(): void {
	}

	/**
	 * `eorb_ai_providers`: the four providers.
	 *
	 * @param mixed $providers Providers.
	 * @return mixed
	 */
	public function providers( $providers ) {
		if ( ! is_array( $providers ) ) {
			return $providers;
		}
		$c        = $this->container();
		$settings = static fn(): AiSettings => $c->get( AiSettings::class );
		$effort   = static fn( string $feature ): string => $settings()->effort( $feature );

		$providers['anthropic'] = static fn(): AnthropicProvider => new AnthropicProvider( static fn(): string => $settings()->key( 'anthropic_key' ), $effort );
		$providers['openai']    = static fn(): OpenAiProvider => new OpenAiProvider( static fn(): string => $settings()->key( 'openai_key' ), $effort );
		$providers['wp_core']   = static fn(): WpCoreAiProvider => new WpCoreAiProvider();
		$providers['cloud']     = static fn(): CloudAiProvider => new CloudAiProvider( static fn(): ?CloudClient => class_exists( CloudClient::class ) && $c->has( CloudClient::class ) ? $c->get( CloudClient::class ) : null );

		return $providers;
	}

	/**
	 * `rest_api_init`.
	 */
	public function register_routes(): void {
		$c = $this->container();
		$c->get( AiController::class )->register_routes();
		$c->get( UsageController::class )->register_routes();
		$c->get( BrandVoiceController::class )->register_routes();
		$c->get( AltTextController::class )->register_routes();
	}

	/**
	 * `init`: the `ai_usage` export.
	 */
	public function register_export(): void {
		$c = $this->container();
		if ( $c->has( ExportService::class ) ) {
			$c->get( ExportService::class )->register_type( UsageExport::TYPE, new UsageExport( $c->get( UsageRepository::class ) ) );
		}
	}

	/**
	 * `eorb_ai_alt_text_batch`.
	 *
	 * @param mixed $payload Payload.
	 */
	public function run_alt_text_batch( $payload ): void {
		try {
			$this->container()->get( AltTextBatchJob::class )->run( $payload );
		} catch ( Throwable $error ) {
			unset( $error ); // The job leaves the images untouched; people can run it again.
		}
	}

	/**
	 * `eorb_settings_saved`: a new key or provider drops the built providers and cached lists.
	 *
	 * @param mixed $tab Tab.
	 */
	public function settings_saved( $tab ): void {
		if ( AiTab::KEY === $tab ) {
			$this->container()->get( ProviderRegistry::class )->flush();
			delete_transient( 'eorb_ai_models_anthropic' );
			delete_transient( 'eorb_ai_models_openai' );
		}
	}

	/**
	 * `eorb_settings_tabs`: Settings › AI loads its bundle.
	 *
	 * @param mixed $tabs Items.
	 * @return mixed
	 */
	public function settings_tabs( $tabs ) {
		if ( is_array( $tabs ) && isset( $tabs['ai'] ) && is_array( $tabs['ai'] ) ) {
			$tabs['ai']['script'] = 'editorialorbit-settings-ai';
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
			$labels['ai.decision']           = __( 'decided on an AI suggestion', 'editorialorbit' );
			$labels['brand_voice.updated']   = __( 'changed the brand voice', 'editorialorbit' );
			$labels['brand_voice.learned']   = __( 'learned the brand voice from sample posts', 'editorialorbit' );
			$labels['brief.ai_accepted']     = __( 'accepted an AI suggestion in the brief', 'editorialorbit' );
			$labels['ai.meta_accepted']      = __( 'accepted an AI search description', 'editorialorbit' );
			$labels['ai.disclosure_changed'] = __( 'changed the AI-use note', 'editorialorbit' );
		}

		return $labels;
	}

	/**
	 * `admin_enqueue_scripts`: Settings › AI, the editor's ✦ AI panel, the brief's Draft with
	 * AI and the Alt text review.
	 */
	public function enqueue(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading the page slug only.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$c    = $this->container();
		if ( ! $c->has( AssetLoader::class ) ) {
			return;
		}
		$assets = $c->get( AssetLoader::class );
		if ( 'eorb-settings' === $page && current_user_can( 'eorb_manage_integrations' ) ) {
			BrandRulesServiceProvider::after( $assets, 'settings-ai', 'editorialorbit-settings' );
			$this->boot_data( 'editorialorbit-settings-ai' );
		} elseif ( 'eorb-task' === $page && current_user_can( 'eorb_use_ai' ) ) {
			BrandRulesServiceProvider::after( $assets, 'editor-ai', 'editorialorbit-task' );
			$this->boot_data( 'editorialorbit-editor-ai' );
		}
	}

	/**
	 * `enqueue_block_editor_assets`: the ✦ AI panel in the block editor's EditorialOrbit sidebar,
	 * only for a post moved to WordPress (EO-WF-031) that still has its task, for people with
	 * `eorb_use_ai` who can edit the post and the task (M3-T24, hooks.md §3.3). Managed posts
	 * open in the EditorialOrbit editor, which has its own panel.
	 */
	public function enqueue_block_editor(): void {
		$post = get_post();
		if ( ! $post instanceof \WP_Post || ! DetachedEditorSidebar::is_detached( $post->ID ) || ! current_user_can( 'eorb_use_ai' ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}
		$c = $this->container();
		if ( ! $c->has( AssetLoader::class ) || ! $c->has( TaskRepository::class ) ) {
			return;
		}
		$task = $c->get( TaskRepository::class )->find_by_post( $post->ID );
		if ( null === $task || ! current_user_can( 'eorb_edit_task', $task->id ) || ! $c->get( AssetLoader::class )->enqueue_entry( DetachedEditorSidebar::ENTRY ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- EditorialOrbit meta capability.
			return;
		}
		$handle = 'editorialorbit-' . DetachedEditorSidebar::ENTRY;
		wp_add_inline_script(
			$handle,
			'window.editorialOrbitEditorAi = ' . wp_json_encode(
				array(
					'postId' => $post->ID,
					'taskId' => $task->id,
				)
			) . ';',
			'before'
		);
		$this->boot_data( $handle );
	}

	/**
	 * `window.eorbAi`: provider, whether it's ready, the cap and whether alt text can run.
	 *
	 * @param string $handle Script handle.
	 */
	private function boot_data( string $handle ): void {
		if ( ! wp_script_is( $handle, 'enqueued' ) ) {
			return;
		}
		$c = $this->container();
		try {
			$runner   = $c->get( AiRunner::class );
			$provider = $runner->provider();
			$cap      = $c->get( SpendGuard::class )->cap();
			$data     = array(
				'provider'     => $runner->settings()->provider(),
				'ready'        => null !== $provider,
				'cap'          => $cap,
				'capReached'   => 'none' !== $cap['type'] && $cap['used'] >= $cap['value'],
				'altText'      => $runner->supports_images( 'alt_text' ),
				'wpVersion'    => (string) get_bloginfo( 'version' ),
				'coreAi'       => WpCoreAiProvider::supported( (string) get_bloginfo( 'version' ) ),
				'cloud'        => class_exists( CloudClient::class ),
				'tones'        => AiTab::TONES,
				'canManage'    => current_user_can( 'eorb_manage_integrations' ),
				'briefsOn'     => $c->has( \EditorialOrbit\Modules\Briefs\BriefService::class ),
				'privacyUrl'   => (string) get_privacy_policy_url(),
				'featuredSend' => $runner->settings()->send_image_thumbnails(),
			);
			if ( null !== $provider && CloudAiProvider::ID === $provider->id() ) {
				// Managed AI: what's left and what each action costs (EO-CLD-025).
				$data['credits']       = $this->cloud_credits();
				$data['creditCosts']   = CloudAiProvider::costs( $runner->settings() );
				$data['addCreditsUrl'] = current_user_can( 'manage_options' ) ? CloudAiProvider::ADD_CREDITS_URL : '';
			}
		} catch ( Throwable $error ) {
			$data = array( 'ready' => false );
		}
		wp_add_inline_script( $handle, 'window.eorbAi = ' . wp_json_encode( $data ) . ';', 'before' );
	}

	/**
	 * The last credits the cloud reported (`{left, pack_left, resets_at, …}`), or null.
	 *
	 * @return array<string, mixed>|null
	 */
	private function cloud_credits(): ?array {
		$c = $this->container();
		if ( ! class_exists( CloudClient::class ) || ! $c->has( CloudClient::class ) ) {
			return null;
		}
		$credits = $c->get( CloudClient::class )->settings()->summary()['credits'] ?? null;

		return is_array( $credits ) ? $credits : null;
	}

	/**
	 * The container.
	 *
	 * @throws \LogicException Before register().
	 */
	private function container(): Container {
		if ( null === $this->container ) {
			throw new \LogicException( 'AiServiceProvider used before register().' );
		}

		return $this->container;
	}
}
