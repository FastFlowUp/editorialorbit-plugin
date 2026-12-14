<?php
/**
 * The block editor's Steps panel and locked Publish (M1-T35) and the Classic Editor notice
 * (M1-T91) for posts edited in WordPress instead.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Modules\Workflows\Editor\ClassicNotice;
use EditorialOrbit\Modules\Workflows\Editor\DetachedEditorSidebar;
use EditorialOrbit\Modules\Workflows\Editor\ManagedPostGuard;
use EditorialOrbit\Modules\Workflows\Gate\PublishGate;
use EditorialOrbit\Plugin;

/**
 * `GET /editor/{post_id}` gives the block editor the task, its run and the approval check for
 * this person; the sidebar script is enqueued only for moved posts; Classic Editor shows one
 * notice with no workflow controls, and the gate still refuses an unapproved publish.
 */
final class DetachedEditorsTest extends WorkflowsTestCase {

	private const REASON = 'Needs a custom block layout for the partner portal.';

	/**
	 * The moved post's task.
	 *
	 * @var int
	 */
	private int $task_id = 0;

	/**
	 * The editor who wrote the task.
	 *
	 * @var int
	 */
	private int $editor = 0;

	/**
	 * The block editor's read: task, full run, the approval check and the way back.
	 *
	 * @covers TC-WF-005b
	 * @covers TC-WF-005d
	 */
	public function test_editor_read_locks_until_approved(): void {
		$post_id = $this->detached_post();
		$this->sign_in( 'administrator' );

		$response = $this->call( 'GET', '/editor/' . $post_id );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertSame( $this->task_id, $data['task']['id'] );
		$this->assertTrue( $data['detached'] );
		$this->assertFalse( $data['managed'] );
		$this->assertNotEmpty( $data['run']['steps'], 'The Steps panel lists the steps.' );
		$this->assertArrayHasKey( 'available_actions', $data['run'] );
		$this->assertTrue( $data['gate']['applies'] );
		$this->assertFalse( $data['gate']['passed'] );
		$this->assertSame( array( 'approval_pending' ), $data['gate']['reasons'] );
		$this->assertSame( 'Needs approval before publishing', $data['gate']['lock_message'] );
		$this->assertTrue( $data['can']['reattach'] );
		$this->assertStringContainsString( 'page=eorb-task', (string) $data['task_page_url'] );

		$this->approve( $this->task_id );

		$data = $this->call( 'GET', '/editor/' . $post_id )->get_data();
		$this->assertTrue( $data['gate']['passed'], 'Approval unlocks Publish on the next read.' );
		$this->assertSame( '', $data['gate']['lock_message'] );
	}

	/**
	 * People who can't edit the post get nothing; people who can but can't see the task get the
	 * approval check only.
	 *
	 * @covers TC-WF-005g
	 */
	public function test_editor_read_needs_edit_post_and_hides_the_task(): void {
		$post_id = $this->detached_post();

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'GET', '/editor/' . $post_id )->get_status() );

		$this->sign_in( 'contributor' ); // Carla: can't edit someone else's post.
		$response = $this->call( 'GET', '/editor/' . $post_id );
		$this->assertSame( 403, $response->get_status() );
		$this->assertStringNotContainsString( 'Q4 pricing explainer', (string) wp_json_encode( $response->get_data() ) );

		$this->sign_in( 'subscriber' );
		$this->assertSame( 403, $this->call( 'GET', '/editor/' . $post_id )->get_status() );

		$this->sign_in( 'administrator' );
		$this->assertSame( 404, $this->call( 'GET', '/editor/999999' )->get_status() );

		// The editor who wrote it sees the task but can't move it back.
		wp_set_current_user( $this->editor );
		$data = $this->call( 'GET', '/editor/' . $post_id )->get_data();
		$this->assertSame( $this->task_id, $data['task']['id'] );
		$this->assertFalse( $data['can']['reattach'] );
	}

	/**
	 * The sidebar script loads for moved posts only, never for managed ones.
	 *
	 * @covers TC-WF-005h
	 */
	public function test_sidebar_only_for_moved_posts(): void {
		$sidebar = new DetachedEditorSidebar( $this->guard(), null );

		$this->sign_in( 'editor' );
		$this->task_id = $this->make_task();
		$post_id       = $this->write_post();
		$this->assertNull( $sidebar->data( get_post( $post_id ) ), 'Managed posts never open in the block editor.' );

		$this->sign_in( 'administrator' );
		$this->assertSame( 200, $this->call( 'POST', '/tasks/' . $this->task_id . '/detach', array( 'reason' => self::REASON ) )->get_status() );
		$this->assertSame( array( 'postId' => $post_id ), $sidebar->data( get_post( $post_id ) ) );

		$this->sign_in( 'subscriber' );
		$this->assertNull( $sidebar->data( get_post( $post_id ) ), 'Only people who can edit the post.' );

		$plain = self::factory()->post->create();
		$this->sign_in( 'administrator' );
		$this->assertNull( $sidebar->data( get_post( $plain ) ), 'Posts EditorialOrbit never wrote.' );
	}

	/**
	 * Classic Editor: only the notice, with the approval reason; no metabox and no step control.
	 *
	 * @covers TC-WF-032
	 * @covers TC-WF-032b
	 * @covers TC-WF-032e
	 * @covers TC-WF-032g
	 */
	public function test_classic_notice(): void {
		$post_id = $this->detached_post();
		$notice  = $this->notice( true );

		$this->sign_in( 'administrator' );
		$html = $this->render( $notice, $post_id );
		$this->assertStringContainsString( 'class="notice notice-warning inline eo-classic-notice"', $html );
		$this->assertStringContainsString( 'Editing in WordPress', $html );
		$this->assertStringContainsString( 'Needs approval before publishing', $html );
		$this->assertStringContainsString( 'Edit in EditorialOrbit again…', $html );
		$this->assertMatchesRegularExpression( '#href="[^"]*page=eorb-task[^"]*reattach=1#', $html );
		$this->assertStringNotContainsStringIgnoringCase( 'detach', wp_strip_all_tags( $html ), 'Never "detach" in the UI.' );
		foreach ( array( 'Submit for review', 'Approve', 'Ask for changes', '<button', '<select', '<input' ) as $control ) {
			$this->assertStringNotContainsString( $control, $html, 'No workflow controls (R64e).' );
		}

		// The editor who wrote it: the notice and the task link, without the way back.
		wp_set_current_user( $this->editor );
		$html = $this->render( $notice, $post_id );
		$this->assertStringContainsString( 'Editing in WordPress', $html );
		$this->assertStringContainsString( 'Open the task', $html );
		$this->assertStringNotContainsString( 'reattach=1', $html );

		// Approved: no reason, an info notice.
		$this->approve( $this->task_id );
		$this->sign_in( 'administrator' );
		$html = $this->render( $notice, $post_id );
		$this->assertStringContainsString( 'notice-info', $html );
		$this->assertStringNotContainsString( 'Needs approval before publishing', $html );
	}

	/**
	 * Managed posts and posts EditorialOrbit never wrote get no Classic notice.
	 *
	 * @covers TC-WF-032d
	 */
	public function test_no_classic_notice_for_managed_posts(): void {
		$this->sign_in( 'editor' );
		$this->task_id = $this->make_task();
		$post_id       = $this->write_post();
		$notice        = $this->notice( true );

		$this->assertTrue( $this->guard()->is_managed( $post_id ) );
		$this->assertSame( '', $this->render( $notice, $post_id ) );
		$this->assertSame( '', $this->render( $notice, self::factory()->post->create() ) );
	}

	/**
	 * Classic Publish is still refused by the gate; the post keeps its status.
	 *
	 * @covers TC-WF-032b
	 */
	public function test_classic_publish_is_refused(): void {
		$post_id = $this->detached_post();
		$this->sign_in( 'administrator' );

		$result = wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			),
			true
		);
		$this->assertNotInstanceOf( \WP_Error::class, $result );
		clean_post_cache( $post_id );
		$this->assertSame( 'draft', get_post_status( $post_id ), 'Saved in its previous status.' );

		$this->assertNotSame( '', $this->render( $this->notice( true ), $post_id ), 'The notice stays.' );
	}

	/**
	 * Classic's own buttons save as WordPress always does; no step action runs and former
	 * metabox fields are ignored.
	 *
	 * @covers TC-WF-032c
	 * @covers TC-WF-032f
	 */
	public function test_classic_saves_run_no_step_action(): void {
		global $wp_meta_boxes;

		$post_id = $this->detached_post();
		$before  = $this->step_states( $this->task_id );
		$actions = $this->actions( $this->task_id );

		$this->sign_in( 'administrator' );
		$wp_meta_boxes = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- reset for the test.
		do_action( 'add_meta_boxes', 'post', get_post( $post_id ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
		do_action( 'add_meta_boxes_post', get_post( $post_id ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
		$this->assertStringNotContainsString( 'eorb', (string) wp_json_encode( array_keys( (array) ( $wp_meta_boxes['post'] ?? array() ) ) ) );
		$boxes = array();
		foreach ( (array) ( $wp_meta_boxes['post'] ?? array() ) as $contexts ) {
			foreach ( (array) $contexts as $priorities ) {
				$boxes = array_merge( $boxes, array_keys( (array) $priorities ) );
			}
		}
		foreach ( $boxes as $box ) {
			$this->assertStringNotContainsString( 'eorb', (string) $box );
			$this->assertStringNotContainsString( 'editorialorbit', (string) $box );
		}

		// Save Draft with the former metabox fields, as someone who can't publish.
		get_userdata( $this->editor )->add_cap( 'publish_posts', false );
		wp_set_current_user( $this->editor );
		$this->assertFalse( current_user_can( 'publish_posts' ) );
		$_POST['eorb_step_action'] = 'approve';
		$_POST['eorb_nonce']       = wp_create_nonce( 'eorb_step_action' );
		$result                    = wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => '<!-- wp:paragraph --><p>Changed in Classic.</p><!-- /wp:paragraph -->',
				'post_status'  => 'draft',
			),
			true
		);
		unset( $_POST['eorb_step_action'], $_POST['eorb_nonce'] );
		$this->assertNotInstanceOf( \WP_Error::class, $result );

		clean_post_cache( $post_id );
		$this->assertStringContainsString( 'Changed in Classic.', (string) get_post_field( 'post_content', $post_id ), 'WordPress saves as usual.' );
		$this->assertSame( $before, $this->step_states( $this->task_id ), 'The step and run are unchanged.' );
		$new = array_slice( $this->actions( $this->task_id ), count( $actions ) );
		foreach ( $new as $action ) {
			$this->assertDoesNotMatchRegularExpression( '#^(run|step)\.|approved|submitted#', $action );
		}
		$this->assertNotSame( 'passed', $this->run_of( $this->task_id )?->gate_state );
	}

	/**
	 * `use_block_editor_for_post`: moved posts open in Classic Editor when it's the site's
	 * choice; otherwise WordPress decides.
	 *
	 * @covers TC-WF-032
	 */
	public function test_classic_is_used_when_it_is_the_site_choice(): void {
		$post_id = $this->detached_post();
		$post    = get_post( $post_id );

		$this->assertTrue( $this->notice( false )->use_block_editor( true, $post ), 'No Classic Editor plugin.' );
		$this->assertFalse( $this->notice( true )->use_block_editor( true, $post ) );

		update_option( 'classic-editor-replace', 'block' );
		$this->assertTrue( $this->notice( true )->use_block_editor( true, $post ), 'The site chose the block editor.' );
		delete_option( 'classic-editor-replace' );

		$this->assertTrue( $this->notice( true )->use_block_editor( true, get_post( self::factory()->post->create() ) ), 'Other posts are left alone.' );
	}

	/**
	 * The notice service, with the Classic Editor plugin active or not.
	 *
	 * @param bool $classic Classic Editor active.
	 */
	private function notice( bool $classic ): ClassicNotice {
		return new ClassicNotice( $this->guard(), Plugin::instance()->container()->get( PublishGate::class ), static fn(): bool => $classic );
	}

	/**
	 * The notice's HTML for a post.
	 *
	 * @param ClassicNotice $notice  Notice.
	 * @param int           $post_id Post.
	 */
	private function render( ClassicNotice $notice, int $post_id ): string {
		ob_start();
		$notice->render( get_post( $post_id ) );

		return trim( (string) ob_get_clean() );
	}

	/**
	 * A task whose post was written by EditorialOrbit, then moved to WordPress by an administrator.
	 */
	private function detached_post(): int {
		$this->editor  = $this->sign_in( 'editor' );
		$this->task_id = $this->make_task();
		$post_id       = $this->write_post();

		$this->sign_in( 'administrator' );
		$response = $this->call( 'POST', '/tasks/' . $this->task_id . '/detach', array( 'reason' => self::REASON ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertNotSame( '', (string) get_post_meta( $post_id, ManagedPostGuard::DETACHED_META, true ) );
		wp_set_current_user( $this->editor );

		return $post_id;
	}

	/**
	 * Save the task's content so EditorialOrbit writes its post.
	 */
	private function write_post(): int {
		$response = $this->call(
			'PUT',
			'/tasks/' . $this->task_id . '/content',
			array(
				'doc'              => ContentControllerTest::fixture( 'paragraph' ),
				'expected_version' => 1,
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return (int) $this->task( $this->task_id )->post_id;
	}

	/**
	 * The guard in use.
	 */
	private function guard(): ManagedPostGuard {
		return Plugin::instance()->container()->get( ManagedPostGuard::class );
	}
}
