<?php
/**
 * Writing without the Workflows module: the task page's Write tab, its versions and suggested
 * edits (R815).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Writing;

defined( 'ABSPATH' ) || exit;

use Closure;
use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Core\Seo\CanonicalParams;
use EditorialOrbit\Core\Seo\SeoFallbackOutput;
use EditorialOrbit\Core\Seo\SeoMetaWriter;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Settings\SettingsRepository;
use EditorialOrbit\Modules\Governance\Checks\CheckResultsRepository;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskService;
use EditorialOrbit\Modules\Workflows\Editor\Content;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;
use EditorialOrbit\Modules\Workflows\Editor\ContentService;
use EditorialOrbit\Modules\Workflows\Editor\ContentSync;
use EditorialOrbit\Modules\Workflows\Editor\DocSchema;
use EditorialOrbit\Modules\Workflows\Editor\EditLock;
use EditorialOrbit\Modules\Workflows\Editor\Elements\ElementCatalog;
use EditorialOrbit\Modules\Workflows\Editor\Elements\ElementPreview;
use EditorialOrbit\Modules\Workflows\Editor\FeaturedImage\FeaturedImageService;
use EditorialOrbit\Modules\Workflows\Editor\FeaturedImage\FeaturedImageServiceProvider;
use EditorialOrbit\Modules\Workflows\Editor\HoldRelease;
use EditorialOrbit\Modules\Workflows\Editor\HtmlToDoc;
use EditorialOrbit\Modules\Workflows\Editor\OutsideEdits;
use EditorialOrbit\Modules\Workflows\Editor\SeoSync;
use EditorialOrbit\Modules\Workflows\Editor\SuggestionDecisions;
use EditorialOrbit\Modules\Workflows\Editor\VersionRepository;
use EditorialOrbit\Modules\Workflows\Gate\ApprovalResetWatcher;
use EditorialOrbit\Modules\Workflows\Gate\PublishGate;
use EditorialOrbit\Modules\Workflows\Geo\GeoController;
use EditorialOrbit\Modules\Workflows\Geo\GeoScorer;
use EditorialOrbit\Modules\Workflows\Geo\GeoService;
use EditorialOrbit\Modules\Workflows\Rest\ContentController;
use EditorialOrbit\Modules\Workflows\Rest\ElementsController;
use EditorialOrbit\Modules\Workflows\Rest\SuggestionsController;
use WP_REST_Request;

/**
 * An extension of Plan. With Workflows on it does nothing: the Workflows module's editor
 * provider registers the same services (it calls services()) and the routes. With Workflows
 * off it registers the editor's content, versions, edit lock, suggested-edit decisions and
 * AI search readiness checks and their routes (`/tasks/{id}/content…`, `/tasks/{id}/geo-score`),
 * and the task's featured image (its own provider), with no step, approval or publish-check
 * services: the approval reset and the publish gate resolve to null. No plan is read
 * (ADR-024). Hook callbacks resolve services when they run.
 */
final class WritingServiceProvider implements ServiceProvider {

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * The task's featured image (the Write tab's "+ Featured image"), with Workflows off.
	 *
	 * @var FeaturedImageServiceProvider|null
	 */
	private ?FeaturedImageServiceProvider $featured = null;

	/**
	 * `(): bool`: whether the Workflows module is effective.
	 *
	 * @var Closure|null
	 */
	private ?Closure $workflows_on;

	/**
	 * Build the provider.
	 *
	 * @param Closure|null $workflows_on `(): bool`; the module loader's answer by default.
	 */
	public function __construct( ?Closure $workflows_on = null ) {
		$this->workflows_on = $workflows_on;
	}

	/**
	 * Register the writing services when Workflows is off.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		if ( $this->workflows_on() ) {
			return;
		}

		self::services( $container );

		// The featured image needs nothing from Workflows either (its approval reset is optional).
		$this->featured = new FeaturedImageServiceProvider();
		$this->featured->register( $container );
	}

	/**
	 * The editor services both providers share: content, versions, the sync to the post, SEO
	 * fields and their fallback tags, the edit lock, held syncs, suggested-edit decisions, the
	 * AI search readiness checks and their controllers.
	 *
	 * @param Container $container The plugin container.
	 */
	public static function services( Container $container ): void {
		$container->singleton( ContentRepository::class, static fn(): ContentRepository => new ContentRepository() );
		$container->singleton( VersionRepository::class, static fn(): VersionRepository => new VersionRepository() );
		$container->singleton( DocSchema::class, static fn(): DocSchema => new DocSchema() );
		$container->singleton( HtmlToDoc::class, static fn(): HtmlToDoc => new HtmlToDoc() );
		$container->singleton(
			ContentSync::class,
			static fn( Container $c ): ContentSync => new ContentSync( $c->get( ContentRepository::class ), $c->get( ActivityLogger::class ), $c->get( HtmlToDoc::class ) )
		);
		$container->singleton(
			CanonicalParams::class,
			static fn( Container $c ): CanonicalParams => new CanonicalParams( $c->has( SettingsRepository::class ) ? $c->get( SettingsRepository::class ) : null )
		);
		$container->singleton(
			ContentService::class,
			static fn( Container $c ): ContentService => new ContentService(
				$c->get( ContentRepository::class ),
				$c->get( VersionRepository::class ),
				$c->get( DocSchema::class ),
				$c->get( ContentSync::class ),
				$c->get( TaskRepository::class ),
				$c->get( TaskService::class ),
				$c->get( ActivityLogger::class ),
				$c->has( SettingsRepository::class ) ? $c->get( SettingsRepository::class ) : null,
				static fn(): ?ApprovalResetWatcher => $c->has( ApprovalResetWatcher::class ) ? $c->get( ApprovalResetWatcher::class ) : null,
				null,
				$c->get( CanonicalParams::class ),
				$c->get( HtmlToDoc::class )
			)
		);
		$container->singleton( SeoMetaWriter::class, static fn(): SeoMetaWriter => new SeoMetaWriter() );
		$container->singleton( SeoFallbackOutput::class, static fn( Container $c ): SeoFallbackOutput => new SeoFallbackOutput( $c->get( SeoMetaWriter::class ) ) );
		$container->singleton( SeoSync::class, static fn( Container $c ): SeoSync => new SeoSync( $c->get( SeoMetaWriter::class ) ) );
		$container->singleton(
			EditLock::class,
			static fn( Container $c ): EditLock => new EditLock( $c->get( ContentRepository::class ), $c->get( ContentService::class ) )
		);
		$container->singleton(
			HoldRelease::class,
			static fn( Container $c ): HoldRelease => new HoldRelease(
				$c->get( ContentRepository::class ),
				$c->get( ContentService::class ),
				$c->get( ActivityLogger::class ),
				static fn(): ?PublishGate => $c->has( PublishGate::class ) ? $c->get( PublishGate::class ) : null
			)
		);
		$container->singleton(
			ContentController::class,
			static fn( Container $c ): ContentController => new ContentController(
				$c->get( ContentService::class ),
				$c->get( TaskRepository::class ),
				$c->get( EditLock::class ),
				$c->has( FeaturedImageService::class ) ? $c->get( FeaturedImageService::class ) : null,
				$c->get( HoldRelease::class )
			)
		);
		$container->singleton( GeoScorer::class, static fn(): GeoScorer => new GeoScorer() );
		$container->singleton(
			GeoService::class,
			static fn( Container $c ): GeoService => new GeoService(
				$c->get( GeoScorer::class ),
				new CheckResultsRepository(),
				$c->get( ContentRepository::class ),
				$c->get( TaskRepository::class )
			)
		);
		$container->singleton(
			GeoController::class,
			static fn( Container $c ): GeoController => new GeoController( $c->get( GeoService::class ), $c->get( TaskRepository::class ) )
		);
		$container->singleton(
			SuggestionDecisions::class,
			static fn( Container $c ): SuggestionDecisions => new SuggestionDecisions( $c->get( ContentService::class ), $c->get( ActivityLogger::class ) )
		);
		$container->singleton(
			SuggestionsController::class,
			static fn( Container $c ): SuggestionsController => new SuggestionsController( $c->get( SuggestionDecisions::class ), $c->get( TaskRepository::class ) )
		);
		$container->singleton( ElementCatalog::class, static fn(): ElementCatalog => new ElementCatalog() );
		$container->singleton( ElementPreview::class, static fn(): ElementPreview => new ElementPreview() );
		$container->singleton(
			ElementsController::class,
			static fn( Container $c ): ElementsController => new ElementsController( $c->get( ElementCatalog::class ), $c->get( ElementPreview::class ), $c->get( TaskRepository::class ) )
		);
	}

	/**
	 * With Workflows off: the routes, the task's content summary, SEO fields on sync, the SEO
	 * fallback tags and the media modal on the task page.
	 */
	public function boot(): void {
		if ( $this->workflows_on() ) {
			return;
		}

		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'eorb_task_rest_response', array( $this, 'task_rest_response' ), 10, 3 );
		add_action( 'eorb_content_synced', array( $this, 'content_synced' ), 10, 2 );
		add_action( 'post_updated', array( OutsideEdits::class, 'on_post_updated' ), 10, 3 );
		add_action( 'eorb_content_saved', array( $this, 'score_geo' ), 20, 3 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_media' ), 20 );
		add_filter( 'pre_get_document_title', array( $this, 'document_title' ), 20 );
		add_action( 'wp_head', array( $this, 'seo_tags' ), 1 );
		$this->featured?->boot();
	}

	/**
	 * `rest_api_init`: `/tasks/{id}/content`, `/content/sync`, `/content/lock`,
	 * `/content/versions…`, `/content/suggestions/decisions`, `/content/render`, `/geo-score`,
	 * `/editor/shortcodes` and `/editor/blocks`.
	 */
	public function register_routes(): void {
		$this->container()->get( ContentController::class )->register_routes();
		$this->container()->get( SuggestionsController::class )->register_routes();
		$this->container()->get( GeoController::class )->register_routes();
		$this->container()->get( ElementsController::class )->register_routes();
	}

	/**
	 * `eorb_content_saved`: the AI search readiness checks for the saved content.
	 *
	 * @param mixed $content Content.
	 * @param mixed $version Save counter.
	 * @param mixed $user_id Who saved.
	 */
	public function score_geo( $content, $version = 0, $user_id = 0 ): void {
		$this->container()->get( GeoService::class )->on_saved( $content, $version, $user_id );
	}

	/**
	 * `eorb_task_rest_response`: `include[]=content` (the Task shape's content summary).
	 *
	 * @param mixed $data    Task shape.
	 * @param mixed $task    Task.
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public function task_rest_response( $data, $task, $request = null ) {
		if ( ! is_array( $data ) || ! $task instanceof Task || ! $request instanceof WP_REST_Request ) {
			return $data;
		}

		return self::with_content( $data, $task, $request, $this->container()->get( ContentService::class ) );
	}

	/**
	 * Add the content summary to a Task shape when `include[]=content` asks for it.
	 *
	 * @param array<string, mixed> $data    Task shape.
	 * @param Task                 $task    Task.
	 * @param WP_REST_Request      $request Request.
	 * @param ContentService       $content The content service.
	 * @return array<string, mixed>
	 */
	public static function with_content( array $data, Task $task, WP_REST_Request $request, ContentService $content ): array {
		$include = $request['include'];
		if ( ! is_array( $include ) || ! in_array( 'content', $include, true ) ) {
			return $data;
		}

		$found  = $content->find( $task->id );
		$scores = null === $found ? array() : (array) $found->analysis;

		$data['content'] = null === $found ? null : array(
			'sync_state'        => $found->sync_state,
			'word_count'        => $found->word_count,
			'open_suggestions'  => $found->open_suggestions,
			'seo_score'         => is_string( $scores['seo_score'] ?? null ) ? $scores['seo_score'] : null,
			'readability_score' => is_string( $scores['readability_score'] ?? null ) ? $scores['readability_score'] : null,
		);

		return $data;
	}

	/**
	 * `eorb_content_synced`: write the SEO fields and slug to the post.
	 *
	 * @param mixed $content Content.
	 * @param mixed $post_id Post.
	 */
	public function content_synced( $content, $post_id = 0 ): void {
		if ( $content instanceof Content && is_numeric( $post_id ) && (int) $post_id > 0 ) {
			$this->container()->get( SeoSync::class )->sync( $content, (int) $post_id );
		}
	}

	/**
	 * `admin_enqueue_scripts`: the media modal on the task page, for the editor's images.
	 */
	public function enqueue_media(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading the page slug only.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'eorb-task' === $page && current_user_can( 'upload_files' ) ) {
			wp_enqueue_media();
		}
	}

	/**
	 * `pre_get_document_title`: the SEO title when no SEO plugin is active.
	 *
	 * @param mixed $title Title so far.
	 * @return mixed
	 */
	public function document_title( $title ) {
		return $this->container()->get( SeoFallbackOutput::class )->document_title( $title );
	}

	/**
	 * `wp_head` priority 1: the SEO fallback tags.
	 */
	public function seo_tags(): void {
		$this->container()->get( SeoFallbackOutput::class )->print_tags();
	}

	/**
	 * Activation: nothing to do (the tables belong to the plugin's schema).
	 */
	public function activate(): void {}

	/**
	 * Deactivation: nothing to do.
	 */
	public function deactivate(): void {}

	/**
	 * Whether the Workflows module is effective (its editor provider does the work then).
	 */
	private function workflows_on(): bool {
		if ( null !== $this->workflows_on ) {
			return (bool) ( $this->workflows_on )();
		}

		$container = $this->container();

		return ! $container->has( ModuleLoader::class ) || $container->get( ModuleLoader::class )->is_effective( 'workflows' );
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
