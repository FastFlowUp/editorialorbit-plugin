<?php
/**
 * The Brief in the block editor's EditorialOrbit sidebar for detached posts (EO-BRF-002).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Briefs\Editor;

use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Modules\Briefs\BriefsServiceProvider;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Support\Url;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * A post edited in WordPress instead (`_eorb_detached`, EO-WF-031) keeps its brief beside the
 * draft: the `editor-sidebar` script adds an "EditorialOrbit" sidebar (PluginSidebar) with
 * the same read-only brief as the Write tab's Brief panel (`task/brief/BriefView`). Only for
 * people who can read the task's brief (`eorb_view_brief`). Managed posts never open in the
 * block editor, so they don't get it (R35).
 */
class DetachedBriefSidebar {

	/**
	 * The script's entry (assets/src/editor-sidebar).
	 */
	public const ENTRY = 'editor-sidebar';

	/**
	 * Post meta set while a post is detached (M1-T90).
	 */
	public const DETACHED_META = '_eorb_detached';

	/**
	 * Build the service.
	 *
	 * @param TaskRepository   $tasks  Tasks.
	 * @param AssetLoader|null $assets Enqueues the script (absent outside wp-admin).
	 */
	public function __construct( private TaskRepository $tasks, private ?AssetLoader $assets ) {}

	/**
	 * `enqueue_block_editor_assets`: enqueue the sidebar with `{taskId, taskUrl}`.
	 */
	public function enqueue(): void {
		$post = get_post();
		if ( null === $this->assets || ! $post instanceof WP_Post || '' === (string) get_post_meta( $post->ID, self::DETACHED_META, true ) ) {
			return;
		}

		$task = $this->tasks->find_by_post( $post->ID );
		if ( null === $task || ! current_user_can( BriefsServiceProvider::VIEW_BRIEF, $task->id ) ) {
			return;
		}

		if ( ! $this->assets->enqueue_entry( self::ENTRY ) ) {
			return;
		}

		wp_add_inline_script(
			'editorialorbit-' . self::ENTRY,
			'window.editorialOrbitEditorSidebar = ' . wp_json_encode(
				array(
					'taskId'  => $task->id,
					'taskUrl' => Url::task( $task->id, 'write' ),
				)
			) . ';',
			'before'
		);
	}
}
