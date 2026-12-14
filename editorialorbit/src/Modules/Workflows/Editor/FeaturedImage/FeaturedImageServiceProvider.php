<?php
/**
 * The task's featured image back end (M1-T132, R66, EO-WF-039).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Editor\FeaturedImage;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Activity\ActivityRepository;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Media\ImageVersionService;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Editor\Content;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;
use EditorialOrbit\Modules\Workflows\Editor\ContentService;
use EditorialOrbit\Modules\Workflows\Gate\ApprovalResetWatcher;
use EditorialOrbit\Modules\Workflows\Rest\FeaturedImageController;
use EditorialOrbit\Modules\Workflows\Rest\ImageVersionController;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * A child of WorkflowsServiceProvider, after the editor's. boot() only adds hooks: every
 * callback resolves its services from the container when it runs.
 */
final class FeaturedImageServiceProvider implements ServiceProvider {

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

		$container->singleton( FeaturedImageSync::class, static fn(): FeaturedImageSync => new FeaturedImageSync() );
		$container->singleton(
			FeaturedImageService::class,
			static fn( Container $c ): FeaturedImageService => new FeaturedImageService(
				$c->get( ContentService::class ),
				$c->get( ContentRepository::class ),
				$c->get( FeaturedImageSync::class ),
				$c->get( ActivityLogger::class ),
				$c->has( ActivityRepository::class ) ? $c->get( ActivityRepository::class ) : null,
				static fn(): ?ApprovalResetWatcher => $c->has( ApprovalResetWatcher::class ) ? $c->get( ApprovalResetWatcher::class ) : null
			)
		);
		$container->singleton(
			FeaturedImageController::class,
			static fn( Container $c ): FeaturedImageController => new FeaturedImageController( $c->get( FeaturedImageService::class ), $c->get( TaskRepository::class ) )
		);
		$container->singleton(
			ImageVersionController::class,
			static fn( Container $c ): ImageVersionController => new ImageVersionController( $c->get( ImageVersionService::class ), $c->get( FeaturedImageService::class ), $c->get( TaskRepository::class ) )
		);
	}

	/**
	 * Hook the routes, the sync after the content's, the post's alt text and caption, and the
	 * History labels.
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'eorb_content_synced', array( $this, 'content_synced' ), 20, 2 );
		add_filter( 'eorb_activity_labels', array( $this, 'activity_labels' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'print_types' ), 20 );

		// The alt text and caption filter, shared with a connected site's receiving side.
		ThumbnailAltFilter::register_once();
	}

	/**
	 * `rest_api_init`.
	 */
	public function register_routes(): void {
		$this->container()->get( FeaturedImageController::class )->register_routes();
		$this->container()->get( ImageVersionController::class )->register_routes(); // M1-T135.
	}

	/**
	 * `eorb_content_synced` (20, after the SEO fields): write the featured image too.
	 *
	 * @param mixed $content Content.
	 * @param mixed $post_id Post.
	 */
	public function content_synced( $content, $post_id = 0 ): void {
		if ( ! $content instanceof Content || ! is_numeric( $post_id ) || (int) $post_id <= 0 ) {
			return;
		}

		try {
			$tasks = $this->container()->get( TaskRepository::class );
			$tasks->forget( $content->task_id );
			$task = $tasks->get( $content->task_id );
			if ( null !== $task ) {
				$this->container()->get( FeaturedImageService::class )->content_synced( $content, $task );
			}
		} catch ( Throwable $error ) {
			unset( $error ); // The content is synced; the image follows on the next sync.
		}
	}

	/**
	 * `admin_enqueue_scripts` (20, after the task page's script): the image types the featured
	 * image accepts (R60), for the picker's Library filter and upload check (M1-T133).
	 */
	public function print_types(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading the page slug only.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'eorb-task' !== $page || ! wp_script_is( 'editorialorbit-task', 'enqueued' ) ) {
			return;
		}

		$types = $this->container()->get( FeaturedImageService::class )->allowed_mime_types();
		wp_add_inline_script(
			'editorialorbit-task',
			'window.eorbFeaturedImage = ' . wp_json_encode( array( 'types' => $types ) ) . ';',
			'before'
		);
	}

	/**
	 * `eorb_activity_labels`: History words for the featured image entries.
	 *
	 * @param mixed $labels Action => label.
	 * @return mixed
	 */
	public function activity_labels( $labels ) {
		if ( ! is_array( $labels ) ) {
			return $labels;
		}

		return $labels + array(
			'featured_image.set'         => __( 'Set the featured image', 'editorialorbit' ),
			'featured_image.alt_changed' => __( 'Changed the featured image text', 'editorialorbit' ),
			'featured_image.removed'     => __( 'Removed the featured image', 'editorialorbit' ),
		);
	}

	/**
	 * Nothing to install: the columns come with the schema (R74).
	 */
	public function activate(): void {}

	/**
	 * Nothing to undo.
	 */
	public function deactivate(): void {}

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
