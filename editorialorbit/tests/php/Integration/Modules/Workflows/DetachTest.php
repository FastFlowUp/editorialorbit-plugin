<?php
/**
 * Edit in WordPress instead and back (M1-T90, EO-WF-031).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Modules\Workflows\Editor\ContentService;
use EditorialOrbit\Modules\Workflows\Editor\ContentSync;
use EditorialOrbit\Modules\Workflows\Editor\ManagedPostGuard;
use EditorialOrbit\Plugin;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `POST /tasks/{id}/detach` keeps the post's text, stops syncing, unlocks the WordPress editor
 * and logs the reason; the approval check still applies; `POST /tasks/{id}/reattach` converts
 * the post's current text into a new version and syncs again.
 */
final class DetachTest extends WorkflowsTestCase {

	private const REASON = 'Needs a custom block layout for the partner portal.';

	/**
	 * The managed post's task.
	 *
	 * @var int
	 */
	private int $task_id = 0;

	/**
	 * Hook calls: `[hook, task ID, user ID, reason]`.
	 *
	 * @var list<array{0: string, 1: int, 2: int, 3: string}>
	 */
	private array $fired = array();

	public function set_up(): void {
		parent::set_up();
		$this->fired = array();
		add_action( 'eorb_post_detached', array( $this, 'record_detached' ), 10, 3 );
		add_action( 'eorb_post_reattached', array( $this, 'record_reattached' ), 10, 3 );
	}

	/**
	 * `eorb_post_detached`.
	 *
	 * @param mixed $task    Task.
	 * @param mixed $user_id User.
	 * @param mixed $reason  Reason.
	 */
	public function record_detached( $task, $user_id, $reason ): void {
		$this->fired[] = array( 'detached', (int) $task->id, (int) $user_id, (string) $reason );
	}

	/**
	 * `eorb_post_reattached`.
	 *
	 * @param mixed $task    Task.
	 * @param mixed $user_id User.
	 * @param mixed $reason  Reason.
	 */
	public function record_reattached( $task, $user_id, $reason ): void {
		$this->fired[] = array( 'reattached', (int) $task->id, (int) $user_id, (string) $reason );
	}

	/**
	 * Detach keeps the post's text, stops syncing, unlocks WordPress and logs the reason.
	 *
	 * @covers TC-WF-031b
	 */
	public function test_detach_keeps_the_text_and_unlocks_wordpress(): void {
		$post_id = $this->managed_post();
		$before  = (string) get_post_field( 'post_content', $post_id );
		$admin   = $this->sign_in( 'administrator' );

		$response = $this->call( 'POST', '/tasks/' . $this->task_id . '/detach', array( 'reason' => '  ' . self::REASON . '  ' ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertSame( self::REASON, $data['detached']['reason'] );
		$this->assertSame( $admin, $data['detached']['by']['id'] );
		$this->assertTrue( $data['task']['detached'] );
		$this->assertStringContainsString( 'post.php?post=' . $post_id . '&action=edit', $data['edit_url'] );

		clean_post_cache( $post_id );
		$this->assertSame( $before, (string) get_post_field( 'post_content', $post_id ), 'The last synced text is kept.' );
		$this->assertFalse( $this->guard()->is_managed( $post_id ), 'The block editor and Classic Editor load again.' );
		$this->assertStringContainsString( 'post.php?post=' . $post_id, (string) get_edit_post_link( $post_id, 'raw' ) );
		$meta = json_decode( (string) get_post_meta( $post_id, ManagedPostGuard::DETACHED_META, true ), true );
		$this->assertSame( $admin, $meta['by'] );
		$this->assertSame( self::REASON, $meta['reason'] );

		$content = $this->call( 'GET', '/tasks/' . $this->task_id . '/content' )->get_data();
		$this->assertSame( self::REASON, $content['detached']['reason'] );
		$save = $this->call(
			'PUT',
			'/tasks/' . $this->task_id . '/content',
			array(
				'doc'              => ContentControllerTest::fixture( 'paragraph' ),
				'expected_version' => $content['version'],
			)
		);
		$this->assertSame( 409, $save->get_status(), 'Syncing stops.' );
		$this->assertSame( 'eorb_detached', $save->get_data()['code'] );

		$this->assertContains( 'content.detached', $this->actions( $this->task_id ) );
		$logged = $this->gate_entries( 'content.detached' );
		$this->assertSame( self::REASON, end( $logged )['reason'] );
		$this->assertSame( array( array( 'detached', $this->task_id, $admin, self::REASON ) ), $this->fired );
	}

	/**
	 * Only people with `eorb_detach_post` may move a post; signed-out calls answer 401 first.
	 *
	 * @covers TC-WF-031c
	 */
	public function test_people_without_the_capability_are_refused(): void {
		$post_id = $this->managed_post(); // Signed in as an editor.

		$task = $this->call( 'GET', '/tasks/' . $this->task_id )->get_data();
		$this->assertFalse( $task['can']['detach'], 'No menu item.' );

		$response = $this->call( 'POST', '/tasks/' . $this->task_id . '/detach', array( 'reason' => self::REASON ) );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 403, $this->call( 'POST', '/tasks/' . $this->task_id . '/reattach', array( 'confirm' => true ) )->get_status() );
		$this->assertTrue( $this->guard()->is_managed( $post_id ) );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'POST', '/tasks/' . $this->task_id . '/detach', array( 'reason' => 'x' ) )->get_status(), 'Authorized before the reason is checked.' );

		$this->sign_in( 'administrator' );
		$this->assertTrue( $this->call( 'GET', '/tasks/' . $this->task_id )->get_data()['can']['detach'] );
	}

	/**
	 * A reason of 10–5,000 characters; already moved, never managed or not moved answer 409.
	 *
	 * @covers TC-WF-031f
	 */
	public function test_short_reason_and_wrong_state(): void {
		$post_id = $this->managed_post();
		$this->sign_in( 'administrator' );
		$path = '/tasks/' . $this->task_id;

		$short = $this->call( 'POST', $path . '/detach', array( 'reason' => 'Too short' ) );
		$this->assertSame( 400, $short->get_status() );
		$this->assertSame( 'eorb_reason_required', $short->get_data()['code'] );
		$this->assertSame( 400, $this->call( 'POST', $path . '/detach', array( 'reason' => str_repeat( 'a', 5001 ) ) )->get_status() );
		$this->assertTrue( $this->guard()->is_managed( $post_id ), 'Still managed.' );

		$not_detached = $this->call( 'POST', $path . '/reattach', array( 'confirm' => true ) );
		$this->assertSame( 409, $not_detached->get_status() );
		$this->assertSame( 'eorb_not_detached', $not_detached->get_data()['code'] );

		$this->assertSame( 200, $this->call( 'POST', $path . '/detach', array( 'reason' => self::REASON ) )->get_status() );
		$again = $this->call( 'POST', $path . '/detach', array( 'reason' => self::REASON ) );
		$this->assertSame( 409, $again->get_status() );
		$this->assertSame( 'eorb_not_managed', $again->get_data()['code'] );

		$unconfirmed = $this->call( 'POST', $path . '/reattach' );
		$this->assertSame( 400, $unconfirmed->get_status() );
		$this->assertSame( 'rest_invalid_param', $unconfirmed->get_data()['code'] );

		// A post the editor never wrote isn't managed: nothing to move.
		$unsynced = $this->make_task();
		$refused  = $this->call( 'POST', '/tasks/' . $unsynced . '/detach', array( 'reason' => self::REASON ) );
		$this->assertSame( 409, $refused->get_status() );
		$this->assertSame( 'eorb_not_managed', $refused->get_data()['code'] );
	}

	/**
	 * A moved post still needs approval before publishing.
	 *
	 * @covers TC-WF-031d
	 */
	public function test_detached_post_still_needs_approval(): void {
		$post_id = $this->managed_post();
		$this->sign_in( 'administrator' );
		$this->assertSame( 200, $this->call( 'POST', '/tasks/' . $this->task_id . '/detach', array( 'reason' => self::REASON ) )->get_status() );

		$publish = $this->core( '/posts/' . $post_id, array( 'status' => 'publish' ) );
		$this->assertSame( 403, $publish->get_status() );
		$this->assertSame( 'eorb_publish_gate', $publish->get_data()['code'] );
		$this->assertSame( 'draft', get_post_status( $post_id ) );
	}

	/**
	 * Re-attach converts the post's current text into a new version and syncs again.
	 *
	 * @covers TC-WF-031e
	 * @covers TC-WF-032e
	 */
	public function test_reattach_converts_the_post_and_syncs_again(): void {
		$post_id = $this->managed_post();
		$admin   = $this->sign_in( 'administrator' );
		$path    = '/tasks/' . $this->task_id;
		$this->assertSame( 200, $this->call( 'POST', $path . '/detach', array( 'reason' => self::REASON ) )->get_status() );

		// Edited in the block editor meanwhile.
		$edit = $this->core(
			'/posts/' . $post_id,
			array(
				'title'   => 'Pricing explained, edited in WordPress',
				'content' => "<!-- wp:paragraph -->\n<p>Written in <strong>WordPress</strong> while it was away.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">What changes</h2>\n<!-- /wp:heading -->",
				'excerpt' => 'Edited summary.',
			)
		);
		$this->assertSame( 200, $edit->get_status(), 'Detached posts are edited in WordPress.' );

		$response = $this->call( 'POST', $path . '/reattach', array( 'confirm' => true ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertIsInt( $data['version'] );
		$this->assertSame( 'ok', $data['sync_state'] );
		$this->assertFalse( $data['task']['detached'] );

		$content = $this->call( 'GET', $path . '/content' )->get_data();
		$this->assertNull( $content['detached'] );
		$this->assertSame( 'Pricing explained, edited in WordPress', $content['title'] );
		$this->assertSame( 'Edited summary.', $content['excerpt'] );
		$text = (string) wp_json_encode( $content['doc'] );
		$this->assertStringContainsString( 'while it was away.', $text );
		$this->assertStringContainsString( '"heading"', $text );

		$labels = array_column( $this->call( 'GET', $path . '/content/versions' )->get_data(), 'label' );
		$this->assertContains( 'Moved back from WordPress', $labels );
		$this->assertContains( 'Before moving back from WordPress', $labels );

		clean_post_cache( $post_id );
		$this->assertSame( '', (string) get_post_meta( $post_id, ManagedPostGuard::DETACHED_META, true ) );
		$this->assertSame( '1', get_post_meta( $post_id, ContentSync::MANAGED_META, true ) );
		$this->assertTrue( $this->guard()->is_managed( $post_id ), 'Locked to EditorialOrbit again.' );
		$this->assertStringContainsString( 'while it was away.', (string) get_post_field( 'post_content', $post_id ), 'The text survives the way back.' );

		// Syncing resumed: the next save writes the post.
		$save = $this->call(
			'PUT',
			$path . '/content',
			array(
				'doc'              => ContentControllerTest::fixture( 'paragraph' ),
				'expected_version' => $content['version'],
			)
		);
		$this->assertSame( 200, $save->get_status(), (string) wp_json_encode( $save->get_data() ) );
		$this->assertSame( 'ok', $save->get_data()['sync_state'] );
		clean_post_cache( $post_id );
		$this->assertStringNotContainsString( 'while it was away.', (string) get_post_field( 'post_content', $post_id ) );

		$this->assertContains( 'content.reattached', $this->actions( $this->task_id ) );
		$this->assertSame( array( 'reattached', $this->task_id, $admin, self::REASON ), end( $this->fired ) );
		$this->assertTrue( ContentService::can_edit( $this->task( $this->task_id ), $admin ) );
	}

	/**
	 * A task whose post the editor wrote (managed), created by an editor.
	 */
	private function managed_post(): int {
		$this->sign_in( 'editor' );
		$this->task_id = $this->make_task();

		$response = $this->call(
			'PUT',
			'/tasks/' . $this->task_id . '/content',
			array(
				'doc'              => ContentControllerTest::fixture( 'paragraph' ),
				'expected_version' => 1,
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$post_id = (int) $this->task( $this->task_id )->post_id;
		$this->assertTrue( $this->guard()->is_managed( $post_id ) );

		return $post_id;
	}

	/**
	 * `POST /wp/v2…`.
	 *
	 * @param string               $path   Path under /wp/v2.
	 * @param array<string, mixed> $params Body.
	 */
	private function core( string $path, array $params ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/wp/v2' . $path );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $params ) );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * The guard in use.
	 */
	private function guard(): ManagedPostGuard {
		return Plugin::instance()->container()->get( ManagedPostGuard::class );
	}
}
