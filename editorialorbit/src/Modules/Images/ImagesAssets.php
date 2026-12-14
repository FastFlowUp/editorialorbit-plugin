<?php
/**
 * Scripts: the image panels in File details and the media modal (SCR-IMG-03, SCR-IMG-05). Settings ›
 * Images loads from ImagesGuard, so its conflict body shows while the module is off.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Images;

use EditorialOrbit\Core\Admin\AssetLoader;

defined( 'ABSPATH' ) || exit;

/**
 * Loads `image-tools` wherever the media modal or Media Library loads (Focal point, Before and after).
 */
final class ImagesAssets {

	/**
	 * `(): ?AssetLoader`.
	 *
	 * @var \Closure
	 */
	private \Closure $loader;

	/**
	 * Build the loader.
	 *
	 * @param \Closure $loader `(): ?AssetLoader`.
	 */
	public function __construct( \Closure $loader ) {
		$this->loader = $loader;
	}

	/**
	 * Add the hooks.
	 */
	public function register(): void {
		add_action( 'wp_enqueue_media', array( $this, 'media' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'task_page' ), 30 );
	}

	/**
	 * The task page: focal point and crop previews on the featured image, image sizes and the
	 * focal point in Edit image (EO-WF-040, EO-WF-046). Plugs into the task script's featured
	 * image seams, so it loads after it.
	 */
	public function task_page(): void {
		if ( wp_script_is( 'editorialorbit-task', 'enqueued' ) ) {
			$this->load( 'featured-image-pro', 'editorialorbit-task' );
		}
	}

	/**
	 * Everywhere the media modal loads, for people who upload files.
	 */
	public function media(): void {
		if ( ! current_user_can( 'upload_files' ) ) {
			return;
		}
		$this->load( 'image-tools', 'media-views' );
	}

	/**
	 * Enqueue an entry after a host script.
	 *
	 * @param string $entry Entry.
	 * @param string $after Host handle.
	 */
	private function load( string $entry, string $after ): void {
		$loader = ( $this->loader )();
		if ( ! $loader instanceof AssetLoader || ! $loader->enqueue_entry( $entry ) ) {
			return;
		}
		$script = wp_scripts()->query( 'editorialorbit-' . $entry, 'registered' );
		if ( false !== $script && ! in_array( $after, $script->deps, true ) ) {
			$script->deps[] = $after;
		}
	}
}
