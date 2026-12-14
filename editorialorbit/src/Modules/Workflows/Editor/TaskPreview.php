<?php
/**
 * Preview a task on this site, and share the link (EO-WF-034, EO-WF-035, R38, R47d).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Editor;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Previews\PreviewCopies;
use EditorialOrbit\Core\Previews\PreviewLink;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Seo\SeoMetaWriter;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use RuntimeException;
use WP_Post;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

/**
 * Builds the copy from the **saved** editor content (not the last synced `post_content`,
 * TC-WF-034f): the doc converted to core blocks, the task title, the excerpt, the featured image
 * and the SEO fields; post type, author and terms come from the linked post (or the task).
 * Returns a signed link. Sharing logs `preview.link_copied`.
 */
class TaskPreview {

	/**
	 * Content rules.
	 *
	 * @var ContentService
	 */
	private ContentService $contents;

	/**
	 * Doc → blocks.
	 *
	 * @var ContentSync
	 */
	private ContentSync $sync;

	/**
	 * Copies.
	 *
	 * @var PreviewCopies
	 */
	private PreviewCopies $copies;

	/**
	 * Links.
	 *
	 * @var PreviewLink
	 */
	private PreviewLink $links;

	/**
	 * Activity log.
	 *
	 * @var ActivityLogger
	 */
	private ActivityLogger $activity;

	/**
	 * SEO meta on the copy.
	 *
	 * @var SeoMetaWriter|null
	 */
	private ?SeoMetaWriter $seo;

	/**
	 * Build the service.
	 *
	 * @param ContentService     $contents Content rules.
	 * @param ContentSync        $sync     Doc → blocks.
	 * @param PreviewCopies      $copies   Copies.
	 * @param PreviewLink        $links    Links.
	 * @param ActivityLogger     $activity Activity log.
	 * @param SeoMetaWriter|null $seo      SEO meta on the copy.
	 */
	public function __construct( ContentService $contents, ContentSync $sync, PreviewCopies $copies, PreviewLink $links, ActivityLogger $activity, ?SeoMetaWriter $seo = null ) {
		$this->contents = $contents;
		$this->sync     = $sync;
		$this->copies   = $copies;
		$this->links    = $links;
		$this->activity = $activity;
		$this->seo      = $seo;
	}

	/**
	 * Create or refresh the copy and sign a link to it.
	 *
	 * @param Task $task  Task.
	 * @param bool $share "Share preview link": log who shared it.
	 * @return array{post_id: int, created: bool, url: string, expires: int}
	 * @throws RestError `409 eorb_no_content`; `500 eorb_preview_failed`.
	 */
	public function preview( Task $task, bool $share ): array {
		$content = $this->contents->find( $task->id );
		$markup  = null === $content ? '' : trim( $this->sync->to_blocks( $content->doc, $content )['markup'] );
		if ( null === $content || '' === $markup ) {
			throw new RestError( 'eorb_no_content', __( 'Write something first', 'editorialorbit' ), 409 );
		}

		$post   = null === $task->post_id ? null : get_post( $task->post_id );
		$linked = $post instanceof WP_Post && ! PreviewCopies::is_copy( $post ) ? $post : null;

		$post_type = null !== $linked ? $linked->post_type : $task->post_type;
		if ( ! post_type_exists( $post_type ) ) {
			$post_type = 'post';
		}

		$thumbnail = $content->featured_image_id;
		if ( null === $thumbnail && null !== $linked ) {
			$linked_thumbnail = (int) get_post_thumbnail_id( $linked );
			$thumbnail        = $linked_thumbnail > 0 ? $linked_thumbnail : null;
		}

		try {
			$saved = $this->copies->save(
				$task->id,
				array(
					'post_type'    => $post_type,
					'post_title'   => $task->title,
					'post_content' => $markup,
					'post_excerpt' => $content->excerpt(),
					'post_author'  => null !== $linked ? (int) $linked->post_author : ( $task->assignee_id ?? $task->created_by ),
					'terms'        => null === $linked ? array() : self::terms_of( $linked ),
					'thumbnail_id' => $thumbnail,
					'content_hash' => '' === $content->content_hash ? null : $content->content_hash,
				)
			);
		} catch ( RuntimeException $error ) {
			throw new RestError( 'eorb_preview_failed', __( 'Couldn\'t create the preview on this site', 'editorialorbit' ), 500 );
		}

		if ( null !== $this->seo ) {
			$seo = $content->seo;
			unset( $seo['excerpt'], $seo['slug'] );
			$this->seo->write( $saved['post_id'], $seo );
		}

		$link = $this->links->create( $saved['post_id'] );

		if ( $share ) {
			$this->activity->log(
				'preview.link_copied',
				'task',
				$task->id,
				array(
					'task_id' => $task->id,
					'meta'    => array(
						'site_id'    => 0,
						'expires_at' => gmdate( DATE_ATOM, $link['expires'] ),
					),
				)
			);
		}

		return array(
			'post_id' => $saved['post_id'],
			'created' => $saved['created'],
			'url'     => $link['url'],
			'expires' => $link['expires'],
		);
	}

	/**
	 * The linked post's terms, by taxonomy.
	 *
	 * @param WP_Post $post Post.
	 * @return array<string, list<int>>
	 */
	private static function terms_of( WP_Post $post ): array {
		$terms = array();
		foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
			$ids = wp_get_object_terms( $post->ID, $taxonomy, array( 'fields' => 'ids' ) );
			if ( is_array( $ids ) && array() !== $ids ) {
				$terms[ $taxonomy ] = array_values( array_map( 'intval', $ids ) );
			}
		}

		return $terms;
	}
}
