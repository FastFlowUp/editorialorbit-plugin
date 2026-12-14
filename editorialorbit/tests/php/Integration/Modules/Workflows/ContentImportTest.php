<?php
/**
 * Existing post text becomes the editor's first doc (R229).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Modules\Plan\Home\HomeServiceProvider;
use EditorialOrbit\Modules\Plan\Tasks\PostLinker;
use EditorialOrbit\Modules\Workflows\Editor\ContentService;
use EditorialOrbit\Modules\Workflows\Editor\DocSchema;
use EditorialOrbit\Plugin;

/**
 * A task whose post already has text starts with that text in the editor, kept as version 1
 * "Imported from the post"; content made blank before the post had text takes it on first
 * load, so a save from the blank doc is refused instead of wiping the post. The post isn't
 * written and the approval isn't reset.
 */
final class ContentImportTest extends WorkflowsTestCase {

	private const HTML = "<!-- wp:paragraph -->\n<p>Written <strong>before</strong> EditorialOrbit.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Second part</h2>\n<!-- /wp:heading -->";

	/**
	 * A post saved with text (REST, XML-RPC, an import, an older draft) gets a task whose content
	 * is the post's text, kept as version 1; the post is untouched.
	 *
	 * @covers TC-WF-024i
	 */
	public function test_a_post_with_text_starts_the_editor_with_its_text(): void {
		$this->sign_in( 'editor' );
		$post_id = self::factory()->post->create(
			array(
				'post_status'  => 'draft',
				'post_title'   => 'From another app',
				'post_content' => self::HTML,
				'post_excerpt' => 'The summary.',
			)
		);
		$task    = $this->repository()->find_by_post( $post_id );
		$this->assertNotNull( $task );

		$content = $this->call( 'GET', '/tasks/' . $task->id . '/content' )->get_data();
		$this->assertSame( 1, $content['version'] );
		$this->assertSame( 'From another app', $content['title'] );
		$this->assertSame( 'The summary.', $content['excerpt'] );
		$text = (string) wp_json_encode( $content['doc'] );
		$this->assertStringContainsString( 'EditorialOrbit.', $text );
		$this->assertStringContainsString( '"bold"', $text );
		$this->assertStringContainsString( '"heading"', $text );

		$versions = $this->call( 'GET', '/tasks/' . $task->id . '/content/versions' )->get_data();
		$this->assertCount( 1, $versions );
		$this->assertSame( 1, $versions[0]['version'] );
		$this->assertSame( 'Imported from the post', $versions[0]['label'] );

		clean_post_cache( $post_id );
		$this->assertSame( self::HTML, get_post_field( 'post_content', $post_id ), 'Importing writes nothing to the post.' );
		$this->assertNotContains( 'content.saved', $this->actions( $task->id ) );
	}

	/**
	 * Posts without content or excerpt (Add New, a title only) start empty, with no version.
	 *
	 * @covers TC-WF-024i
	 */
	public function test_a_post_without_text_starts_empty(): void {
		$this->sign_in( 'editor' );
		$post_id = self::factory()->post->create(
			array(
				'post_status'  => 'draft',
				'post_title'   => 'Only a title',
				'post_content' => '',
				'post_excerpt' => '',
			)
		);
		$task    = $this->repository()->find_by_post( $post_id );
		$this->assertNotNull( $task );

		$this->assertSame( array(), $this->call( 'GET', '/tasks/' . $task->id . '/content/versions' )->get_data() );
		$this->assertSame( 0, $this->service_content()->for_task( $task )->word_count );
	}

	/**
	 * A post over the editor's 2 MB limit isn't converted at all (that took about 140 MB for
	 * 3 MB of HTML): its content starts edited in WordPress, the post is untouched, and
	 * bringing it back to the editor is refused as too large.
	 *
	 * @covers TC-WF-024i
	 */
	public function test_a_post_over_the_limit_is_not_converted(): void {
		$this->sign_in( 'administrator' );
		$html = str_repeat( "<!-- wp:paragraph -->\n<p>[gallery ids=\"1,2\"] Long legacy text.</p>\n<!-- /wp:paragraph -->\n\n", 30000 );
		$this->assertTrue( DocSchema::html_too_large( $html ) );
		$this->assertFalse( DocSchema::html_too_large( self::HTML ) );

		$task_id = $this->make_task( array( 'create_post' => false ) );
		$post_id = $this->post_without_task( $html );
		Plugin::instance()->container()->get( PostLinker::class )->link( $this->task( $task_id ), $post_id, 'ui' );

		$content = $this->call( 'GET', '/tasks/' . $task_id . '/content' )->get_data();
		$this->assertNotNull( $content['detached'] );
		$this->assertSame( array( array( 'type' => 'paragraph' ) ), $content['doc']['content'] );

		$back = $this->call( 'POST', '/tasks/' . $task_id . '/reattach', array( 'confirm' => true ) );
		$this->assertSame( 400, $back->get_status() );
		$this->assertSame( 'too_large', $back->get_data()['data']['reason'] );

		clean_post_cache( $post_id );
		$this->assertSame( $html, get_post_field( 'post_content', $post_id ) );
	}

	/**
	 * Link existing post: the blank content takes the post's text on first load (a save, so
	 * the version moves on), and a save from the blank doc it had is refused.
	 *
	 * @covers TC-WF-024j
	 */
	public function test_linking_a_post_with_text_never_wipes_it(): void {
		$this->sign_in( 'administrator' );
		$task_id = $this->make_task( array( 'create_post' => false ) );
		$this->assertSame( 1, $this->call( 'GET', '/tasks/' . $task_id . '/content' )->get_data()['version'] );

		$post_id = $this->post_without_task( self::HTML );
		Plugin::instance()->container()->get( PostLinker::class )->link( $this->task( $task_id ), $post_id, 'ui' );

		$content = $this->call( 'GET', '/tasks/' . $task_id . '/content' )->get_data();
		$this->assertSame( 2, $content['version'] );
		$this->assertStringContainsString( 'EditorialOrbit.', (string) wp_json_encode( $content['doc'] ) );
		$this->assertContains( 'Imported from the post', array_column( $this->call( 'GET', '/tasks/' . $task_id . '/content/versions' )->get_data(), 'label' ) );

		$stale = $this->call(
			'PUT',
			'/tasks/' . $task_id . '/content',
			array(
				'doc'              => array(
					'type'    => 'doc',
					'content' => array( array( 'type' => 'paragraph' ) ),
				),
				'expected_version' => 1,
			)
		);
		$this->assertSame( 409, $stale->get_status() );
		$this->assertSame( 'eorb_conflict', $stale->get_data()['code'] );

		clean_post_cache( $post_id );
		$this->assertSame( self::HTML, get_post_field( 'post_content', $post_id ) );
	}

	/**
	 * Content that was saved stays as it is, even when it is blank and the post has text.
	 *
	 * @covers TC-WF-024j
	 */
	public function test_saved_content_is_never_replaced(): void {
		$this->sign_in( 'administrator' );
		$task_id = $this->make_task( array( 'create_post' => false ) );
		$blank   = array(
			'type'    => 'doc',
			'content' => array( array( 'type' => 'paragraph' ) ),
		);
		$this->assertSame(
			200,
			$this->call(
				'PUT',
				'/tasks/' . $task_id . '/content',
				array(
					'doc'              => $blank,
					'expected_version' => 1,
				)
			)->get_status()
		);

		$post_id = $this->post_without_task( self::HTML );
		Plugin::instance()->container()->get( PostLinker::class )->link( $this->task( $task_id ), $post_id, 'ui' );

		$content = $this->call( 'GET', '/tasks/' . $task_id . '/content' )->get_data();
		$this->assertSame( 2, $content['version'] );
		$this->assertStringNotContainsString( 'EditorialOrbit.', (string) wp_json_encode( $content['doc'] ) );
	}

	/**
	 * Importing into the content of an approved task doesn't reset the approval (R18).
	 *
	 * @covers TC-WF-024j
	 */
	public function test_importing_does_not_reset_the_approval(): void {
		global $wpdb;

		$this->sign_in( 'administrator' );
		$task_id = $this->make_task();
		$this->approve( $task_id );
		$status  = $this->task( $task_id )->status;
		$post_id = (int) $this->task( $task_id )->post_id;

		// Text written to the post by a path that skips the editor.
		$wpdb->update( $wpdb->posts, array( 'post_content' => self::HTML ), array( 'ID' => $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- test fixture.
		clean_post_cache( $post_id );

		$content = $this->call( 'GET', '/tasks/' . $task_id . '/content' )->get_data();
		$this->assertStringContainsString( 'EditorialOrbit.', (string) wp_json_encode( $content['doc'] ) );

		$this->repository()->forget();
		$this->assertSame( $status, $this->task( $task_id )->status );
		$this->assertNotContains( 'approval.reset', $this->actions( $task_id ) );
		$this->assertSame( self::HTML, get_post_field( 'post_content', $post_id ) );
	}

	/**
	 * A gated draft saved with the gated-post hooks off, as if it existed before activation.
	 *
	 * @param string $html Post content.
	 */
	private function post_without_task( string $html ): int {
		global $wp_filter;

		$removed = array();
		foreach ( $wp_filter['wp_after_insert_post']->callbacks[10] ?? array() as $callback ) {
			if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof HomeServiceProvider ) {
				$removed[] = $callback['function'];
				remove_action( 'wp_after_insert_post', $callback['function'], 10 );
			}
		}
		try {
			return self::factory()->post->create(
				array(
					'post_status'  => 'draft',
					'post_title'   => 'Older draft',
					'post_content' => $html,
				)
			);
		} finally {
			foreach ( $removed as $function ) {
				add_action( 'wp_after_insert_post', $function, 10, 2 );
			}
		}
	}

	/**
	 * The content service.
	 */
	private function service_content(): ContentService {
		return Plugin::instance()->container()->get( ContentService::class );
	}
}
