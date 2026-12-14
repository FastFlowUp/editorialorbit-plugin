<?php
/**
 * Preview copies on this site: exclusions, signed rendering, cleanup (R38, R47d, M1-T93).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Previews;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Previews\Cli\PreviewsCommand;
use EditorialOrbit\Core\Previews\Jobs\PreviewCleanupJob;
use EditorialOrbit\Core\ServiceProvider;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * A child of StatusesServiceProvider (which owns the `eorb-preview` status), so copies stay
 * hidden and are cleaned up whichever modules are on. Creating copies is the Workflows editor's
 * job (`POST /tasks/{id}/previews`). boot() only adds hooks.
 */
final class PreviewsServiceProvider implements ServiceProvider {

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Register the preview services.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton( PreviewRepository::class, static fn(): PreviewRepository => new PreviewRepository() );
		$container->singleton( PreviewLink::class, static fn(): PreviewLink => new PreviewLink() );
		$container->singleton( PreviewCopies::class, static fn( Container $c ): PreviewCopies => new PreviewCopies( $c->get( PreviewRepository::class ) ) );
		$container->singleton(
			PreviewExclusion::class,
			static fn( Container $c ): PreviewExclusion => new PreviewExclusion( $c->get( PreviewLink::class ), $c->get( PreviewRepository::class ) )
		);
		$container->singleton( PreviewCleanupJob::class, static fn( Container $c ): PreviewCleanupJob => new PreviewCleanupJob( $c->get( PreviewCopies::class ) ) );
		$container->singleton( PreviewsCommand::class, static fn( Container $c ): PreviewsCommand => new PreviewsCommand( $c->get( PreviewCopies::class ) ) );
	}

	/**
	 * Hook the exclusions (hooks.md §2), the signed rendering, the job and the command.
	 */
	public function boot(): void {
		add_filter( 'request', array( $this, 'request' ), 99 );
		add_action( 'pre_get_posts', array( $this, 'pre_get_posts' ), 10 );
		add_filter( 'posts_results', array( $this, 'posts_results' ), 10, 2 );
		add_filter( 'wp_sitemaps_posts_query_args', array( $this, 'query_args' ), 10 );
		add_filter( 'wpseo_exclude_from_sitemap_by_post_ids', array( $this, 'yoast_excluded_ids' ), 10 );
		add_filter( 'rank_math/sitemap/entry', array( $this, 'rank_math_entry' ), 10, 3 );
		add_filter( 'wp_revisions_to_keep', array( $this, 'revisions_to_keep' ), 10, 2 );
		add_action( 'rest_api_init', array( $this, 'rest_query_filters' ) );
		add_action( 'template_redirect', array( $this, 'template_redirect' ), 0 );
		add_action( PreviewCleanupJob::HOOK, array( $this, 'run_cleanup' ) );
		add_action( 'action_scheduler_init', array( $this, 'ensure_recurring' ) );

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( WP_CLI::class ) ) {
			WP_CLI::add_command( 'editorialorbit previews', $this->container()->get( PreviewsCommand::class ) );
		}
	}

	/**
	 * Schedule the hourly cleanup.
	 */
	public function activate(): void {
		$this->schedule();
	}

	/**
	 * Nothing to undo (JobsServiceProvider stops every recurring job on deactivation).
	 */
	public function deactivate(): void {}

	/**
	 * Recurring jobs are re-checked on admin, cron and WP-CLI requests only.
	 */
	public function ensure_recurring(): void {
		if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			$this->schedule();
		}
	}

	/**
	 * Job `eorb_preview_cleanup` (`{}`).
	 *
	 * @param mixed $payload Job payload.
	 */
	public function run_cleanup( $payload = array() ): void {
		$this->container()->get( PreviewCleanupJob::class )->run( is_array( $payload ) ? $payload : array() );
	}

	/**
	 * `request`.
	 *
	 * @param mixed $query_vars Query vars.
	 * @return mixed
	 */
	public function request( $query_vars ) {
		return $this->exclusion()->request( $query_vars );
	}

	/**
	 * `pre_get_posts`.
	 *
	 * @param mixed $query Query.
	 */
	public function pre_get_posts( $query ): void {
		$this->exclusion()->pre_get_posts( $query );
	}

	/**
	 * `posts_results`.
	 *
	 * @param mixed $posts Posts.
	 * @param mixed $query Query.
	 * @return mixed
	 */
	public function posts_results( $posts, $query = null ) {
		return $this->exclusion()->posts_results( $posts, $query );
	}

	/**
	 * `wp_sitemaps_posts_query_args` and `rest_{post_type}_query`.
	 *
	 * @param mixed $args Query arguments.
	 * @return mixed
	 */
	public function query_args( $args ) {
		return $this->exclusion()->query_args( $args );
	}

	/**
	 * `wpseo_exclude_from_sitemap_by_post_ids`.
	 *
	 * @param mixed $ids IDs.
	 * @return mixed
	 */
	public function yoast_excluded_ids( $ids ) {
		return $this->exclusion()->yoast_excluded_ids( $ids );
	}

	/**
	 * `rank_math/sitemap/entry`.
	 *
	 * @param mixed $url    Entry.
	 * @param mixed $type   Type.
	 * @param mixed $item   Object.
	 * @return mixed
	 */
	public function rank_math_entry( $url, $type = '', $item = null ) {
		return $this->exclusion()->rank_math_entry( $url, $type, $item );
	}

	/**
	 * `wp_revisions_to_keep`.
	 *
	 * @param mixed $num  Revisions.
	 * @param mixed $post Post.
	 * @return mixed
	 */
	public function revisions_to_keep( $num, $post = null ) {
		return $this->exclusion()->revisions_to_keep( $num, $post );
	}

	/**
	 * `rest_api_init`: `rest_{post_type}_query` for every post type in the REST API.
	 */
	public function rest_query_filters(): void {
		foreach ( get_post_types( array( 'show_in_rest' => true ) ) as $post_type ) {
			add_filter( 'rest_' . $post_type . '_query', array( $this, 'query_args' ), 10 );
		}
	}

	/**
	 * `template_redirect` priority 0.
	 */
	public function template_redirect(): void {
		$this->exclusion()->template_redirect();
	}

	/**
	 * Schedule `eorb_preview_cleanup` hourly unless it is queued.
	 */
	private function schedule(): void {
		$container = $this->container();
		$scheduler = $container->has( JobScheduler::class ) ? $container->get( JobScheduler::class ) : new JobScheduler();
		$scheduler->schedule_every( PreviewCleanupJob::HOOK, PreviewCleanupJob::INTERVAL, 'core' );
	}

	/**
	 * The exclusions.
	 */
	private function exclusion(): PreviewExclusion {
		return $this->container()->get( PreviewExclusion::class );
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
