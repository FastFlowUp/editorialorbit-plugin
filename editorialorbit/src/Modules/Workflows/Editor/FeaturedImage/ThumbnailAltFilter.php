<?php
/**
 * The task's alt text and caption on its post's featured image (R66, EO-WF-039; data-model.md
 * §5 `_eorb_featured_image`).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Editor\FeaturedImage;

use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * The attachment's own alt text and caption stay as they are, so other posts that use the same
 * image keep them (TC-WF-039h). For the post a task synced to:
 *
 * - `the_post_thumbnail()` / `get_the_post_thumbnail()`: between `begin_fetch_post_thumbnail_html`
 *   and `end_fetch_post_thumbnail_html`, `wp_get_attachment_image_attributes` swaps in the
 *   task's alt text;
 * - `the_post_thumbnail_caption()` / `get_the_post_thumbnail_caption()`: `wp_get_attachment_caption`
 *   returns the task's caption while the current post's featured image is that attachment.
 *
 * Empty task values leave the attachment's own.
 */
final class ThumbnailAltFilter {

	/**
	 * The post whose featured image is being printed, and that image.
	 *
	 * @var array{0: int, 1: int}|null
	 */
	private ?array $fetching = null;

	/**
	 * The one hooked instance: the editor (Workflows) and the receiving side of a connected site
	 * (R791) both need it, and it must run once.
	 *
	 * @var self|null
	 */
	private static ?self $hooked = null;

	/**
	 * Hook the shared instance in, once per request.
	 */
	public static function register_once(): self {
		if ( null === self::$hooked ) {
			self::$hooked = new self();
			self::$hooked->register_hooks();
		}

		return self::$hooked;
	}

	/**
	 * Hook into WordPress.
	 */
	public function register_hooks(): void {
		add_action( 'begin_fetch_post_thumbnail_html', array( $this, 'begin' ), 10, 2 );
		add_action( 'end_fetch_post_thumbnail_html', array( $this, 'end' ), 10, 0 );
		add_filter( 'wp_get_attachment_image_attributes', array( $this, 'attributes' ), 20, 2 );
		add_filter( 'wp_get_attachment_caption', array( $this, 'caption' ), 20, 2 );
	}

	/**
	 * `begin_fetch_post_thumbnail_html`.
	 *
	 * @param mixed $post_id      Post.
	 * @param mixed $thumbnail_id Its featured image.
	 */
	public function begin( $post_id, $thumbnail_id = 0 ): void {
		$this->fetching = is_numeric( $post_id ) && is_numeric( $thumbnail_id ) ? array( (int) $post_id, (int) $thumbnail_id ) : null;
	}

	/**
	 * `end_fetch_post_thumbnail_html`.
	 */
	public function end(): void {
		$this->fetching = null;
	}

	/**
	 * `wp_get_attachment_image_attributes`: the task's alt text for the post's featured image.
	 *
	 * @param mixed $attr       Attributes.
	 * @param mixed $attachment Attachment.
	 * @return mixed
	 */
	public function attributes( $attr, $attachment = null ) {
		if ( ! is_array( $attr ) || null === $this->fetching || ! $attachment instanceof WP_Post || $attachment->ID !== $this->fetching[1] ) {
			return $attr;
		}

		$texts = FeaturedImageSync::texts_for( $this->fetching[0] );
		if ( null !== $texts && '' !== $texts['alt'] ) {
			$attr['alt'] = $texts['alt'];
		}

		return $attr;
	}

	/**
	 * `wp_get_attachment_caption`: the task's caption for the current post's featured image.
	 *
	 * @param mixed $caption       Caption.
	 * @param mixed $attachment_id Attachment.
	 * @return mixed
	 */
	public function caption( $caption, $attachment_id = 0 ) {
		$post = $this->fetching[0] ?? get_post();
		$post = $post instanceof WP_Post || is_int( $post ) ? get_post( $post ) : null;
		if ( ! $post instanceof WP_Post || ! is_numeric( $attachment_id ) || (int) $attachment_id <= 0 || (int) get_post_thumbnail_id( $post ) !== (int) $attachment_id ) {
			return $caption;
		}

		$texts = FeaturedImageSync::texts_for( $post->ID );

		return null !== $texts && '' !== $texts['caption'] ? $texts['caption'] : $caption;
	}
}
