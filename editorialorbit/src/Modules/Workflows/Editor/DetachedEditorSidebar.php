<?php
/**
 * The Steps panel and the locked Publish button in the block editor for posts edited in
 * WordPress instead (M1-T35, EO-WF-005, R197).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Editor;

use EditorialOrbit\Core\Admin\AssetLoader;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Managed posts never open in the block editor (EO-WF-030), so this runs only for a post moved
 * to WordPress (`_eorb_detached`, EO-WF-031) that still has its task. It enqueues the same
 * `editor-sidebar` script as the Brief (Briefs' `DetachedBriefSidebar`) with
 * `window.editorialOrbitEditorWorkflow = {postId}`; the script reads `GET /editor/{post_id}`
 * for the Steps panel, the checklist and the approval check, and locks Publish and Schedule
 * with `lockPostSaving` until the check passes. The server refuses an unapproved publish
 * either way (EO-WF-004).
 */
final class DetachedEditorSidebar {

	/**
	 * The script's entry (assets/src/editor-sidebar), shared with the Brief.
	 */
	public const ENTRY = 'editor-sidebar';

	/**
	 * The global the script reads.
	 */
	public const DATA_GLOBAL = 'editorialOrbitEditorWorkflow';

	/**
	 * Build the service.
	 *
	 * @param ManagedPostGuard $guard  Managed and moved posts.
	 * @param AssetLoader|null $assets Enqueues the script (absent outside wp-admin).
	 */
	public function __construct( private ManagedPostGuard $guard, private ?AssetLoader $assets ) {}

	/**
	 * Whether a post was moved to WordPress.
	 *
	 * @param int $post_id Post.
	 */
	public static function is_detached( int $post_id ): bool {
		return $post_id > 0 && '' !== (string) get_post_meta( $post_id, ManagedPostGuard::DETACHED_META, true );
	}

	/**
	 * The data the script gets, or null when the post doesn't get the sidebar.
	 *
	 * @param WP_Post|null $post The post being edited.
	 * @return array{postId: int}|null
	 */
	public function data( ?WP_Post $post ): ?array {
		if ( ! $post instanceof WP_Post || ! self::is_detached( $post->ID ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return null;
		}
		if ( null === $this->guard->task_of( $post->ID ) ) {
			return null;
		}

		return array( 'postId' => $post->ID );
	}

	/**
	 * `enqueue_block_editor_assets`: the script and its data.
	 */
	public function enqueue(): void {
		$post = get_post();
		$data = $this->data( $post instanceof WP_Post ? $post : null );
		if ( null === $data || null === $this->assets || ! $this->assets->enqueue_entry( self::ENTRY ) ) {
			return;
		}

		wp_add_inline_script(
			'editorialorbit-' . self::ENTRY,
			'window.' . self::DATA_GLOBAL . ' = ' . wp_json_encode( $data ) . ';',
			'before'
		);
	}
}
