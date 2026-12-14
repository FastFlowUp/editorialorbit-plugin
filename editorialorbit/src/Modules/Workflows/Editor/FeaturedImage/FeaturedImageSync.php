<?php
/**
 * The task's featured image → the linked post's `_thumbnail_id` and `_eorb_featured_image`
 * (R66, EO-WF-039, EO-WF-028).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Editor\FeaturedImage;

use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Workflows\Editor\Content;
use EditorialOrbit\Modules\Workflows\Editor\ContentSync;
use EditorialOrbit\Modules\Workflows\Gate\ApprovalResetWatcher;
use EditorialOrbit\Support\Json;
use JsonException;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Runs after every content sync (`eorb_content_synced`) and right after the image is set or
 * removed. With an image: `set_post_thumbnail()` and post meta `_eorb_featured_image`
 * `{alt, caption, task_id}`, which ThumbnailAltFilter uses for this post's featured image.
 * Without one: `delete_post_thumbnail()`, but only when EditorialOrbit put the post's image
 * there (the meta exists) or the task removed an imported one; a thumbnail another plugin set
 * on a post whose task never had an image is left alone. Nothing about the attachment changes.
 *
 * Nothing is written for detached content, held syncs or tasks without a post. Writes happen
 * outside the approval-reset watch: FeaturedImageService decides about R18 itself.
 */
class FeaturedImageSync {

	/**
	 * Post meta with the task's alt text and caption (data-model.md §5).
	 */
	public const META = '_eorb_featured_image';

	/**
	 * Write the task's featured image to its linked post.
	 *
	 * @param Content $content         Content (as saved).
	 * @param Task    $task            Its task.
	 * @param bool    $remove_imported Also remove a thumbnail EditorialOrbit didn't set (the task removed it).
	 * @return bool Whether the post changed.
	 */
	public function apply( Content $content, Task $task, bool $remove_imported = false ): bool {
		$post = null === $task->post_id ? null : get_post( $task->post_id );
		if ( ! $post instanceof WP_Post || $content->is_detached() || $content->hold_sync ) {
			return false;
		}

		$image   = FeaturedImage::from_content( $content );
		$post_id = $post->ID;

		return (bool) ApprovalResetWatcher::without_watching(
			$post_id,
			fn(): bool => ContentSync::while_syncing( $post_id, fn(): bool => $this->write( $post_id, $image, $task->id, $remove_imported ) )
		);
	}

	/**
	 * The task's alt text and caption stored on a post, or null.
	 *
	 * @param int $post_id Post.
	 * @return array{alt: string, caption: string, task_id: int}|null
	 */
	public static function texts_for( int $post_id ): ?array {
		$raw = get_post_meta( $post_id, self::META, true );
		if ( ! is_string( $raw ) || '' === $raw ) {
			return null;
		}

		$value = Json::decode_or( $raw, null );
		if ( ! is_array( $value ) ) {
			return null;
		}

		return array(
			'alt'     => is_string( $value['alt'] ?? null ) ? $value['alt'] : '',
			'caption' => is_string( $value['caption'] ?? null ) ? $value['caption'] : '',
			'task_id' => is_numeric( $value['task_id'] ?? null ) ? (int) $value['task_id'] : 0,
		);
	}

	/**
	 * Write the thumbnail and the meta when they differ.
	 *
	 * @param int                $post_id         Post.
	 * @param FeaturedImage|null $image           The task's image.
	 * @param int                $task_id         Task.
	 * @param bool               $remove_imported Remove a thumbnail we didn't set.
	 */
	private function write( int $post_id, ?FeaturedImage $image, int $task_id, bool $remove_imported ): bool {
		$changed   = false;
		$owned     = metadata_exists( 'post', $post_id, self::META );
		$thumbnail = (int) get_post_thumbnail_id( $post_id );

		if ( null === $image ) {
			if ( $thumbnail > 0 && ( $owned || $remove_imported ) ) {
				$changed = (bool) delete_post_thumbnail( $post_id );
			}
			if ( $owned ) {
				delete_post_meta( $post_id, self::META );
				$changed = true;
			}

			return $changed;
		}

		if ( $thumbnail !== $image->attachment_id ) {
			$changed = false !== set_post_thumbnail( $post_id, $image->attachment_id );
		}

		try {
			$value = Json::encode(
				array(
					'alt'     => $image->alt,
					'caption' => $image->caption,
					'task_id' => $task_id,
				)
			);
		} catch ( JsonException $error ) {
			return $changed;
		}

		if ( get_post_meta( $post_id, self::META, true ) !== $value ) {
			update_post_meta( $post_id, self::META, wp_slash( $value ) );
			$changed = true;
		}

		return $changed;
	}
}
