<?php
/**
 * Related posts and the "Updated" date (EO-CORE-023, EO-CORE-024; Core, always on, R915).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Articles;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Settings\SettingsRegistry;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Settings › General › Related posts and Updated date (`/settings/articles`), the blocks, the
 * shortcode and the template tags, the automatic places, `dateModified`, the editor controls,
 * the REST routes and fields, the Plan List's "Last updated" value and the related posts
 * cache's invalidation.
 */
final class ArticlesServiceProvider implements ServiceProvider {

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
		$root            = defined( 'EORB_PATH' ) ? (string) EORB_PATH : dirname( __DIR__, 3 ) . '/';
		$url             = defined( 'EORB_URL' ) ? (string) EORB_URL : '';

		$container->singleton( ArticlesSettings::class, static fn(): ArticlesSettings => new ArticlesSettings() );
		$container->singleton( CampaignPostsRepository::class, static fn(): CampaignPostsRepository => new CampaignPostsRepository() );
		$container->singleton( RelatedPosts::class, static fn( Container $c ): RelatedPosts => new RelatedPosts( $c->get( ArticlesSettings::class ), $c->get( CampaignPostsRepository::class ) ) );
		$container->singleton( UpdatedDate::class, static fn( Container $c ): UpdatedDate => new UpdatedDate( $c->get( ArticlesSettings::class ) ) );
		$container->singleton( RelatedPostsRenderer::class, static fn( Container $c ): RelatedPostsRenderer => new RelatedPostsRenderer( $c->get( RelatedPosts::class ), $c->get( ArticlesSettings::class ) ) );
		$container->singleton(
			ArticlesFrontEnd::class,
			static fn( Container $c ): ArticlesFrontEnd => new ArticlesFrontEnd( $c->get( ArticlesSettings::class ), $c->get( RelatedPostsRenderer::class ), $c->get( UpdatedDate::class ), $root, $url )
		);
		$container->singleton( UpdatedDateSchema::class, static fn( Container $c ): UpdatedDateSchema => new UpdatedDateSchema( $c->get( ArticlesSettings::class ), $c->get( UpdatedDate::class ) ) );
		$container->singleton( ArticlesEditor::class, static fn( Container $c ): ArticlesEditor => new ArticlesEditor( $c->get( UpdatedDate::class ), $root, $url ) );
		$container->singleton(
			ArticlesController::class,
			static fn( Container $c ): ArticlesController => new ArticlesController( $c->get( RelatedPosts::class ), $c->get( UpdatedDate::class ), $c->get( ArticlesSettings::class ) )
		);

		require_once __DIR__ . '/template-tags.php';
	}

	/**
	 * Add the hooks.
	 */
	public function boot(): void {
		if ( null === $this->container ) {
			return;
		}
		$c = $this->container;

		if ( $c->has( SettingsRegistry::class ) ) {
			$c->get( SettingsRegistry::class )->add_schema( new ArticlesTab() );
		}

		$c->get( ArticlesFrontEnd::class )->register();
		$c->get( UpdatedDateSchema::class )->register();
		$c->get( ArticlesEditor::class )->register();

		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'eorb_task_rest_response', array( $this, 'task_response' ), 10, 2 );
		add_action( 'update_option_' . ArticlesSettings::OPTION, array( $this, 'settings_changed' ) );
		add_action( 'add_option_' . ArticlesSettings::OPTION, array( $this, 'settings_changed' ) );

		// The related posts cache (CORE rule 12): a new version when what can be related changes.
		add_action( 'transition_post_status', array( $this, 'post_transition' ), 20, 3 );
		add_action( 'set_object_terms', array( $this, 'terms_changed' ), 20 );
		add_action( 'deleted_post', array( RelatedPosts::class, 'bump' ) );
		add_action( 'eorb_task_updated', array( $this, 'task_updated' ), 20, 2 );
		add_action( 'eorb_db_migrated', array( $this, 'add_settings' ) );
	}

	/**
	 * `rest_api_init`.
	 */
	public function register_routes(): void {
		$this->container?->get( ArticlesController::class )->register_routes();
	}

	/**
	 * `eorb_task_rest_response`: `post_updated_at`, the linked post's last meaningful update
	 * (ISO 8601 UTC) or null, for the Plan List's "Last updated" column.
	 *
	 * @param mixed $data Task shape.
	 * @param mixed $task Task.
	 * @return mixed
	 */
	public function task_response( $data, $task = null ) {
		unset( $task );
		if ( ! is_array( $data ) || null === $this->container ) {
			return $data;
		}
		$post_id                 = isset( $data['post_id'] ) && is_numeric( $data['post_id'] ) ? (int) $data['post_id'] : 0;
		$data['post_updated_at'] = $post_id > 0 ? UpdatedDate::iso( $this->container->get( UpdatedDate::class )->stamped( $post_id ) ) : null;

		return $data;
	}

	/**
	 * The settings changed: read them again this request.
	 */
	public function settings_changed(): void {
		$this->container?->get( ArticlesSettings::class )->forget();
	}

	/**
	 * `transition_post_status`: a post was published or unpublished.
	 *
	 * @param mixed $new_status New status.
	 * @param mixed $old_status Old status.
	 * @param mixed $post       Post.
	 */
	public function post_transition( $new_status, $old_status, $post ): void {
		if ( ! $post instanceof WP_Post || 'revision' === $post->post_type || $new_status === $old_status ) {
			return;
		}
		if ( 'publish' === $new_status || 'publish' === $old_status ) {
			RelatedPosts::bump();
		}
	}

	/**
	 * `set_object_terms`: a published post's categories or tags changed.
	 *
	 * @param mixed $object_id Object ID.
	 */
	public function terms_changed( $object_id ): void {
		$post = get_post( (int) $object_id );
		if ( $post instanceof WP_Post && 'publish' === $post->post_status ) {
			RelatedPosts::bump();
		}
	}

	/**
	 * `eorb_task_updated`: a task moved to another campaign ("same campaign" ranking).
	 *
	 * @param mixed $task    Task after the change.
	 * @param mixed $changes `{field: [before, after]}`.
	 */
	public function task_updated( $task, $changes = array() ): void {
		unset( $task );
		if ( is_array( $changes ) && array_key_exists( 'campaign_id', $changes ) ) {
			RelatedPosts::bump();
		}
	}

	/**
	 * Store the settings with their defaults.
	 */
	public function activate(): void {
		$this->add_settings();
	}

	/**
	 * Activation and `eorb_db_migrated` (upgrades, new network sites): store the settings,
	 * empty (defaults) and autoloaded, so reading them on the front end never queries for a
	 * missing option. Saved settings are left as they are.
	 */
	public function add_settings(): void {
		add_option( ArticlesSettings::OPTION, array(), '', true );
	}

	/**
	 * Nothing to tear down.
	 */
	public function deactivate(): void {}
}
