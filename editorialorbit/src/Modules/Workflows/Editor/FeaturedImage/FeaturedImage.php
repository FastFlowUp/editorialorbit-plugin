<?php
/**
 * A task's featured image (R66, EO-WF-039; data-model.md §3.29 `featured_image_*`).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Editor\FeaturedImage;

use EditorialOrbit\Modules\Workflows\Editor\Content;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable. `imported` marks an image the task didn't choose itself: the linked post's own
 * `_thumbnail_id` (set before this feature, or by another plugin), which counts as the task's
 * featured image until the task sets or removes one (source `import`).
 */
final class FeaturedImage {

	/**
	 * Where an image came from (`eorb_contents.featured_image_source`).
	 *
	 * @var list<string>
	 */
	public const SOURCES = array( 'library', 'upload', 'link', 'ai', 'edit', 'import' );

	/**
	 * Sources a person can send with `PUT /tasks/{id}/featured-image` (`import` is set by us).
	 *
	 * @var list<string>
	 */
	public const SENDABLE_SOURCES = array( 'library', 'upload', 'link', 'ai', 'edit' );

	/**
	 * Longest alt text.
	 */
	public const ALT_MAX = 250;

	/**
	 * Longest caption.
	 */
	public const CAPTION_MAX = 500;

	/**
	 * Build an image.
	 *
	 * @param int    $attachment_id Attachment.
	 * @param string $alt           Alt text ('' only for imported or legacy images).
	 * @param string $caption       Caption ('' = none).
	 * @param string $source        One of SOURCES.
	 * @param bool   $imported      Read from the linked post, not chosen on the task.
	 */
	public function __construct(
		public readonly int $attachment_id,
		public readonly string $alt,
		public readonly string $caption,
		public readonly string $source,
		public readonly bool $imported = false
	) {}

	/**
	 * The task's own image from its content, or null.
	 *
	 * @param Content $content Content.
	 */
	public static function from_content( Content $content ): ?self {
		if ( null === $content->featured_image_id || $content->featured_image_id <= 0 ) {
			return null;
		}

		$source = (string) $content->featured_image_source;

		return new self(
			$content->featured_image_id,
			$content->featured_image_alt,
			(string) $content->featured_image_caption,
			in_array( $source, self::SOURCES, true ) ? $source : 'library'
		);
	}

	/**
	 * Whether the alt text is missing ("Needs alt text").
	 */
	public function needs_alt(): bool {
		return '' === trim( $this->alt );
	}

	/**
	 * Whether another image differs in what reaches the post (image, alt text or caption).
	 *
	 * @param FeaturedImage|null $other Other image.
	 */
	public function differs_from( ?self $other ): bool {
		return null === $other || $other->attachment_id !== $this->attachment_id || $other->alt !== $this->alt || $other->caption !== $this->caption;
	}

	/**
	 * Plain values for activity entries and the undo store.
	 *
	 * @return array{attachment_id: int, alt: string, caption: string, source: string}
	 */
	public function to_array(): array {
		return array(
			'attachment_id' => $this->attachment_id,
			'alt'           => $this->alt,
			'caption'       => $this->caption,
			'source'        => $this->source,
		);
	}
}
