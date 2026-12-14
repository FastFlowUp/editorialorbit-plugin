<?php
/**
 * The editor's SEO fields and slug to the linked post on every sync (EO-WF-029).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Editor;

use EditorialOrbit\Core\Seo\SeoMetaWriter;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Runs on `eorb_content_synced` (after the post was written or found up to date), so a detached
 * or held post is never touched. The fields go to Yoast, Rank Math or EditorialOrbit meta
 * (SeoMetaWriter); the slug goes to `post_name`, marked as a sync (ContentSync::is_syncing()).
 * Neither changes the approved hash (title, content, excerpt), so neither resets an approval.
 */
class SeoSync {

	/**
	 * Meta writer.
	 *
	 * @var SeoMetaWriter
	 */
	private SeoMetaWriter $writer;

	/**
	 * Build the sync.
	 *
	 * @param SeoMetaWriter $writer Meta writer.
	 */
	public function __construct( SeoMetaWriter $writer ) {
		$this->writer = $writer;
	}

	/**
	 * Write the SEO fields and slug of the content to its post.
	 *
	 * @param Content $content Content (as synced).
	 * @param int     $post_id Post.
	 * @return array{plugin: string, written: list<string>}
	 */
	public function sync( Content $content, int $post_id ): array {
		$seo = $content->seo;
		unset( $seo['excerpt'] );

		$result = $this->writer->write( $post_id, $seo );

		$slug = is_string( $seo['slug'] ?? null ) ? sanitize_title( $seo['slug'] ) : '';
		if ( '' !== $slug ) {
			$this->write_slug( $post_id, $slug );
		}

		return $result;
	}

	/**
	 * Set `post_name` unless it already is the slug (or its unique form).
	 *
	 * @param int    $post_id Post.
	 * @param string $slug    Sanitized slug.
	 */
	private function write_slug( int $post_id, string $slug ): void {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || $post->post_name === $slug ) {
			return;
		}
		if ( wp_unique_post_slug( $slug, $post->ID, $post->post_status, $post->post_type, $post->post_parent ) === $post->post_name ) {
			return;
		}

		ContentSync::while_syncing(
			$post_id,
			static fn() => wp_update_post(
				array(
					'ID'        => $post_id,
					'post_name' => $slug,
				),
				true
			)
		);
	}
}
