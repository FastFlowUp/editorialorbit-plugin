<?php
/**
 * The Feeds module (key `feeds`, on by default; R2, R46, R370): the site JSON Feed and custom
 * feeds as destinations.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Feeds;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Fields\FieldRepository;
use EditorialOrbit\Core\Fields\FieldValues;
use EditorialOrbit\Core\Labels\LabelTypeRepository;
use EditorialOrbit\Core\Media\ShareImage;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Settings\SettingsRegistry;
use EditorialOrbit\Modules\Feeds\CustomFeeds\AtomRenderer;
use EditorialOrbit\Modules\Feeds\CustomFeeds\CustomFeedRepository;
use EditorialOrbit\Modules\Feeds\CustomFeeds\FeedCache;
use EditorialOrbit\Modules\Feeds\CustomFeeds\FeedRouter;
use EditorialOrbit\Modules\Feeds\CustomFeeds\FeedSelector;
use EditorialOrbit\Modules\Feeds\CustomFeeds\FeedService;
use EditorialOrbit\Modules\Feeds\CustomFeeds\FeedsController;
use EditorialOrbit\Modules\Feeds\CustomFeeds\FeedTargets;
use EditorialOrbit\Modules\Feeds\CustomFeeds\JsonRenderer;
use EditorialOrbit\Modules\Feeds\CustomFeeds\RssRenderer;
use EditorialOrbit\Plugin;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * `/feed/json` (with `/category/{slug}/feed/json` and `?feed=json`), the discovery link,
 * `/feed/eo/{slug}.{rss|atom|json}` and `/feeds` REST routes. Rewrite rules are flushed when the
 * module is switched on or off (FEED rule 3). Feeds make no outgoing requests (FEED rule 5).
 */
final class FeedsServiceProvider implements ServiceProvider {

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
		$opt             = static fn( Container $c, string $id ) => $c->has( $id ) ? $c->get( $id ) : null;

		$container->singleton( FeedsSettings::class, static fn(): FeedsSettings => new FeedsSettings() );
		$container->singleton( FeedRepository::class, static fn(): FeedRepository => new FeedRepository() );
		$container->singleton( FeedImage::class, static fn(): FeedImage => new FeedImage( new ShareImage() ) );
		$container->singleton( FeedItems::class, static fn( Container $c ): FeedItems => new FeedItems( $c->get( FeedImage::class ) ) );
		$container->singleton(
			FeedQuery::class,
			static fn( Container $c ): FeedQuery => new FeedQuery( $c->get( FeedsSettings::class ), $c->get( FeedRepository::class ), $opt( $c, LabelTypeRepository::class ) )
		);
		$container->singleton(
			Extension::class,
			static fn( Container $c ): Extension => new Extension(
				$c->get( FeedRepository::class ),
				$opt( $c, LabelTypeRepository::class ),
				$opt( $c, FieldRepository::class ),
				$opt( $c, FieldValues::class )
			)
		);
		$container->singleton(
			JsonFeed::class,
			static fn( Container $c ): JsonFeed => new JsonFeed( $c->get( FeedsSettings::class ), $c->get( FeedQuery::class ), $c->get( FeedItems::class ), $c->get( Extension::class ) )
		);
		$container->singleton( Discovery::class, static fn( Container $c ): Discovery => new Discovery( $c->get( FeedsSettings::class ) ) );

		$container->singleton( CustomFeedRepository::class, static fn(): CustomFeedRepository => new CustomFeedRepository() );
		$container->singleton( FeedCache::class, static fn(): FeedCache => new FeedCache() );
		$container->singleton(
			FeedSelector::class,
			static fn( Container $c ): FeedSelector => new FeedSelector( $c->get( CustomFeedRepository::class ), $c->get( FeedRepository::class ), $opt( $c, LabelTypeRepository::class ) )
		);
		$container->singleton(
			FeedService::class,
			static fn( Container $c ): FeedService => new FeedService(
				$c->get( CustomFeedRepository::class ),
				$c->get( FeedSelector::class ),
				$c->get( FeedCache::class ),
				$c->get( FeedRepository::class ),
				$opt( $c, ActivityLogger::class )
			)
		);
		$container->singleton(
			FeedsController::class,
			static fn( Container $c ): FeedsController => new FeedsController( $c->get( CustomFeedRepository::class ), $c->get( FeedService::class ) )
		);
		$container->singleton(
			FeedRouter::class,
			static fn( Container $c ): FeedRouter => new FeedRouter(
				$c->get( CustomFeedRepository::class ),
				$c->get( FeedSelector::class ),
				$c->get( FeedCache::class ),
				array(
					new RssRenderer( $c->get( FeedItems::class ), $c->get( Extension::class ) ),
					new AtomRenderer( $c->get( FeedItems::class ), $c->get( Extension::class ) ),
					new JsonRenderer( $c->get( FeedItems::class ), $c->get( Extension::class ) ),
				)
			)
		);
		$container->singleton(
			FeedTargets::class,
			static fn( Container $c ): FeedTargets => new FeedTargets(
				$c->get( CustomFeedRepository::class ),
				$c->get( FeedSelector::class ),
				$c->get( FeedCache::class ),
				$opt( $c, ActivityLogger::class )
			)
		);
	}

	/**
	 * Add the hooks.
	 */
	public function boot(): void {
		if ( null === $this->container ) {
			return;
		}
		$c = $this->container;

		add_action( 'init', array( self::class, 'add_feed' ) );
		$c->get( Discovery::class )->register();
		$c->get( FeedRouter::class )->register();

		if ( $c->has( SettingsRegistry::class ) ) {
			$c->get( SettingsRegistry::class )->add_schema( new FeedsTab() );
		}

		add_action( 'rest_api_init', array( $this, 'register_routes' ) );

		// Built custom feeds are dropped when a post, its terms or a target changes (feeds.md §7.4).
		add_action( 'transition_post_status', array( $this, 'post_transition' ), 20, 3 );
		add_action( 'save_post', array( $this, 'post_changed' ), 20, 2 );
		add_action( 'deleted_post', array( $this, 'forget_all' ) );
		add_action( 'set_object_terms', array( $this, 'terms_changed' ), 20 );
		add_action( 'eorb_publishing_paused', array( $this, 'publishing_paused' ), 20, 1 );
	}

	/**
	 * `init`: register `/feed/json`.
	 */
	public static function add_feed(): void {
		$json = Plugin::instance()->container()->has( JsonFeed::class ) ? Plugin::instance()->container()->get( JsonFeed::class ) : null;
		if ( $json instanceof JsonFeed ) {
			add_feed( JsonFeed::FEED, array( $json, 'render' ) );
		}
	}

	/**
	 * `rest_api_init`: `/feeds`.
	 */
	public function register_routes(): void {
		$this->container?->get( FeedsController::class )->register_routes();
	}

	/**
	 * `transition_post_status`: a published post's scheduled feed targets go live; caches dropped.
	 *
	 * @param string $new_status New status.
	 * @param string $old_status Old status.
	 * @param mixed  $post       Post.
	 */
	public function post_transition( $new_status, $old_status, $post ): void {
		if ( ! $post instanceof WP_Post || 'revision' === $post->post_type ) {
			return;
		}
		if ( 'publish' === $new_status && $new_status !== $old_status ) {
			$this->targets()?->promote_for_post( $post->ID, self::publishing_is_paused() );
		}
		if ( 'publish' === $new_status || 'publish' === $old_status ) {
			$this->forget_all();
		}
	}

	/**
	 * `save_post`: a published post changed.
	 *
	 * @param mixed $post_id Post ID.
	 * @param mixed $post    Post.
	 */
	public function post_changed( $post_id, $post = null ): void {
		unset( $post_id );
		if ( $post instanceof WP_Post && 'publish' === $post->post_status && 'revision' !== $post->post_type ) {
			$this->forget_all();
		}
	}

	/**
	 * `set_object_terms`: a post's terms changed.
	 *
	 * @param mixed $object_id Object ID.
	 */
	public function terms_changed( $object_id ): void {
		$post = get_post( (int) $object_id );
		if ( $post instanceof WP_Post && 'publish' === $post->post_status ) {
			$this->forget_all();
		}
	}

	/**
	 * `eorb_publishing_paused`: on resume, waiting feed targets go live.
	 *
	 * @param mixed $paused New state.
	 */
	public function publishing_paused( $paused ): void {
		if ( ! $paused ) {
			$this->targets()?->promote_waiting();
			$this->forget_all();
		}
	}

	/**
	 * Drop every custom feed's built output.
	 */
	public function forget_all(): void {
		if ( null === $this->container ) {
			return;
		}
		$this->container->get( FeedCache::class )->forget_many( $this->container->get( CustomFeedRepository::class )->live_ids() );
	}

	/**
	 * Whether "Pause all publishing" is on (Sites module).
	 */
	public static function publishing_is_paused(): bool {
		$sites = get_option( 'eorb_settings_sites', array() );

		return is_array( $sites ) && is_array( $sites['paused'] ?? null ) && ! empty( $sites['paused']['on'] );
	}

	/**
	 * The feed targets service.
	 */
	private function targets(): ?FeedTargets {
		return null === $this->container ? null : $this->container->get( FeedTargets::class );
	}

	/**
	 * Switched on (or plugin activated): register the feeds, then flush the rewrite rules.
	 */
	public function activate(): void {
		global $wp_rewrite;
		if ( ! $wp_rewrite instanceof \WP_Rewrite ) {
			return;
		}
		if ( ! in_array( JsonFeed::FEED, $wp_rewrite->feeds, true ) ) {
			$wp_rewrite->feeds[] = JsonFeed::FEED;
		}
		FeedRouter::add_rewrite();
		flush_rewrite_rules( false );
	}

	/**
	 * Switched off: take the feeds out of this request's rules, then flush (no stale rule).
	 */
	public function deactivate(): void {
		global $wp_rewrite;
		if ( ! $wp_rewrite instanceof \WP_Rewrite ) {
			return;
		}
		$wp_rewrite->feeds = array_values( array_diff( $wp_rewrite->feeds, array( JsonFeed::FEED ) ) );
		FeedRouter::remove_rewrite();
		remove_all_actions( 'do_feed_' . JsonFeed::FEED );
		flush_rewrite_rules( false );
	}
}
