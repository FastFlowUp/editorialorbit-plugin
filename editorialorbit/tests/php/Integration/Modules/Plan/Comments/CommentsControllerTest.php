<?php
/**
 * Editorial comments and @mentions (M1-T38).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan\Comments;

use EditorialOrbit\Core\Notifications\NotificationsServiceProvider;
use EditorialOrbit\Modules\Plan\Comments\Comment;
use EditorialOrbit\Modules\Plan\Comments\CommentService;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Core\Activity\ActivityControllerTest;
use EditorialOrbit\Tests\Integration\Modules\Plan\PlanTestCase;
use WP_REST_Request;

/**
 * EO-WF-007, R88 (comments are part of Plan). Cast: Leo (editor, `eorb_delete_comments`) creates the task; Maya (author) is its
 * assignee; Priya (editor) can view every task; Carla (contributor) can't view it.
 */
final class CommentsControllerTest extends PlanTestCase {

	/**
	 * Leo, editor.
	 *
	 * @var int
	 */
	private int $leo;

	/**
	 * Maya, author and assignee.
	 *
	 * @var int
	 */
	private int $maya;

	/**
	 * Priya, editor.
	 *
	 * @var int
	 */
	private int $priya;

	/**
	 * Carla, contributor who can't view the task.
	 *
	 * @var int
	 */
	private int $carla;

	/**
	 * The task.
	 *
	 * @var int
	 */
	private int $task;


	public function set_up(): void {
		parent::set_up();

		ActivityControllerTest::boot_providers( array( NotificationsServiceProvider::class ) );

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();

		$this->maya  = self::factory()->user->create(
			array(
				'role'         => 'author',
				'user_login'   => 'maya',
				'display_name' => 'Maya',
			)
		);
		$this->priya = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'user_login'   => 'priya',
				'display_name' => 'Priya',
			)
		);
		$this->carla = self::factory()->user->create(
			array(
				'role'         => 'contributor',
				'user_login'   => 'carla',
				'display_name' => 'Carla',
			)
		);
		$this->leo   = $this->sign_in( 'editor' );
		$this->task  = $this->make_task( array( 'assignee_id' => $this->maya ) );
	}

	/**
	 * Post a comment as a user.
	 *
	 * @param int                  $user_id User.
	 * @param array<string, mixed> $params  Body params.
	 * @return array<string, mixed>
	 */
	private function post_as( int $user_id, array $params ): array {
		wp_set_current_user( $user_id );
		$response = $this->call( 'POST', '/tasks/' . $this->task . '/comments', $params );
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return (array) $response->get_data();
	}

	/**
	 * Notifications of a type a user received.
	 *
	 * @param int    $user_id    User.
	 * @param string $event_type Event.
	 */
	private function notifications( int $user_id, string $event_type ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d AND event_type = %s', $wpdb->prefix . 'eorb_notifications', $user_id, $event_type ) );
	}

	/**
	 * Move a comment's creation time into the past.
	 *
	 * @param int $id      Comment ID.
	 * @param int $minutes Minutes ago.
	 */
	private function age( int $id, int $minutes ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test set-up.
		$wpdb->update( $wpdb->prefix . 'eorb_comments', array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - $minutes * 60 ) ), array( 'id' => $id ) );
	}

	/**
	 * Saved, listed oldest first with author and time; logged and the hook fired.
	 *
	 * @covers TC-WF-007
	 */
	public function test_post_and_list(): void {
		$fired = array();
		add_action(
			'eorb_comment_created',
			static function ( Comment $comment, array $mentioned ) use ( &$fired ): void {
				$fired[] = array( $comment->id, $mentioned );
			},
			10,
			2
		);

		$first  = $this->post_as( $this->maya, array( 'body' => 'First draft is in.' ) );
		$second = $this->post_as( $this->leo, array( 'body' => "Looks good.\nOne note." ) );

		$this->assertSame( 'Maya', $first['author']['name'] );
		$this->assertSame( "<p>First draft is in.</p>\n", $first['body_html'] );
		$this->assertSame( 'comment', $first['kind'] );
		$this->assertNull( $first['edited_at'] );
		$this->assertNotNull( $first['created_at'] );
		$this->assertSame( array(), $first['replies'] );
		$this->assertCount( 2, $fired );

		$response = $this->call( 'GET', '/tasks/' . $this->task . '/comments' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $first['id'], $second['id'] ), array_column( $response->get_data(), 'id' ) );
		$this->assertSame( '2', (string) $response->get_headers()['X-WP-Total'] );
		$this->assertContains( 'comment.created', $this->actions( $this->task ) );

		$task = $this->call( 'GET', '/tasks/' . $this->task, array( 'include' => array( 'comments' ) ) )->get_data();
		$this->assertSame( array( $first['id'], $second['id'] ), array_column( $task['comments'], 'id' ) );
	}

	/**
	 * Signed out answers 401; someone who can't view the task gets 404.
	 *
	 * @covers TC-WF-007
	 */
	public function test_access(): void {
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'POST', '/tasks/' . $this->task . '/comments', array() )->get_status() );

		wp_set_current_user( $this->carla );
		$this->assertSame( 404, $this->call( 'GET', '/tasks/' . $this->task . '/comments' )->get_status() );
		$this->assertSame( 404, $this->call( 'POST', '/tasks/' . $this->task . '/comments', array( 'body' => 'Hi' ) )->get_status() );

		$comment = $this->post_as( $this->maya, array( 'body' => 'Mine' ) );
		wp_set_current_user( $this->carla );
		$this->assertSame( 404, $this->call( 'DELETE', '/comments/' . $comment['id'] )->get_status() );
	}

	/**
	 * Empty and over-long bodies are refused; nothing saved.
	 *
	 * @covers TC-WF-007b
	 */
	public function test_body_length(): void {
		foreach ( array( '', '   ', '<p></p>', str_repeat( 'a', 5001 ) ) as $body ) {
			$response = $this->call( 'POST', '/tasks/' . $this->task . '/comments', array( 'body' => $body ) );
			$this->assertSame( 400, $response->get_status() );
			$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		}
		$this->assertSame( 400, $this->call( 'POST', '/tasks/' . $this->task . '/comments', array() )->get_status() );

		$this->assertSame( 0, (int) $this->call( 'GET', '/tasks/' . $this->task . '/comments' )->get_headers()['X-WP-Total'] );

		$this->post_as( $this->leo, array( 'body' => str_repeat( 'a', 5000 ) ) );
	}

	/**
	 * Stored in `eorb_comments`, never in `wp_comments`.
	 *
	 * @covers TC-WF-007c
	 */
	public function test_never_on_the_front_end(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->post_as( $this->leo, array( 'body' => 'Private note' ) );

		$this->assertSame( 0, (int) wp_count_comments()->total_comments );
		$this->assertSame( array(), get_comments( array( 'post_id' => $post_id ) ) );

		wp_set_current_user( 0 );
		$response = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/wp/v2/comments' ) );
		$this->assertSame( array(), $response->get_data() );
	}

	/**
	 * Picked and typed mentions are stored and notified.
	 *
	 * @covers TC-WF-007d
	 */
	public function test_mention_notifies(): void {
		$comment = $this->post_as( $this->leo, array( 'body' => '@[user:' . $this->priya . '] and @maya please check' ) );

		$this->assertSame( array( $this->priya, $this->maya ), $comment['mentions'] );
		$this->assertStringContainsString( 'data-user-id="' . $this->priya . '">@Priya</span>', $comment['body_html'] );
		$this->assertSame( 1, $this->notifications( $this->priya, 'mentioned' ) );
		$this->assertSame( 1, $this->notifications( $this->maya, 'mentioned' ) );
	}

	/**
	 * Someone who can't view the task isn't offered and isn't notified.
	 *
	 * @covers TC-WF-007e
	 */
	public function test_mention_of_someone_who_cannot_view(): void {
		$picker = $this->call(
			'GET',
			'/users',
			array(
				'search'  => 'carl',
				'can'     => 'view_task',
				'task_id' => $this->task,
			)
		);
		$this->assertSame( 200, $picker->get_status() );
		$this->assertNotContains( $this->carla, array_column( (array) $picker->get_data(), 'id' ) );

		$comment = $this->post_as( $this->leo, array( 'body' => 'Ask @carla and @[user:' . $this->carla . ']' ) );

		$this->assertSame( array(), $comment['mentions'] );
		$this->assertStringNotContainsString( 'eo-mention', $comment['body_html'] );
		$this->assertSame( 0, $this->notifications( $this->carla, 'mentioned' ) );
	}

	/**
	 * The author edits within 15 minutes; after that `403 eorb_edit_window_closed`.
	 *
	 * @covers TC-WF-007f
	 */
	public function test_edit_window(): void {
		$comment = $this->post_as( $this->maya, array( 'body' => 'Typo here' ) );
		$this->age( $comment['id'], 14 );

		wp_set_current_user( $this->priya );
		$this->assertSame( 403, $this->call( 'PATCH', '/comments/' . $comment['id'], array( 'body' => 'Not mine' ) )->get_status() );

		wp_set_current_user( $this->maya );
		$response = $this->call( 'PATCH', '/comments/' . $comment['id'], array( 'body' => 'Fixed here' ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'Fixed here', $response->get_data()['body'] );
		$this->assertNotNull( $response->get_data()['edited_at'] );
		$this->assertContains( 'comment.edited', $this->actions( $this->task ) );

		$this->age( $comment['id'], 16 );
		$response = $this->call( 'PATCH', '/comments/' . $comment['id'], array( 'body' => 'Too late' ) );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'eorb_edit_window_closed', $response->get_data()['code'] );
		$this->assertFalse( user_can( $this->maya, 'eorb_edit_comment', $comment['id'] ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- meta capability mapped by CommentsServiceProvider.
	}

	/**
	 * Without `eorb_delete_comments`: own comment only.
	 *
	 * @covers TC-WF-007g
	 */
	public function test_delete_own_only(): void {
		$own    = $this->post_as( $this->maya, array( 'body' => 'Mine' ) );
		$others = $this->post_as( $this->priya, array( 'body' => 'Priya\'s' ) );

		wp_set_current_user( $this->maya );
		$this->assertSame( 403, $this->call( 'DELETE', '/comments/' . $others['id'] )->get_status() );
		$this->assertFalse( user_can( $this->maya, 'eorb_delete_comment', $others['id'] ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- meta capability mapped by CommentsServiceProvider.

		$response = $this->call( 'DELETE', '/comments/' . $own['id'] );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'deleted' => true ), $response->get_data() );
		$this->assertContains( 'comment.deleted', $this->actions( $this->task ) );
		$this->assertSame( array( $others['id'] ), array_column( $this->call( 'GET', '/tasks/' . $this->task . '/comments' )->get_data(), 'id' ) );
	}

	/**
	 * With `eorb_delete_comments`: anyone's comment; removed from view and logged.
	 *
	 * @covers TC-WF-007h
	 */
	public function test_delete_any_with_capability(): void {
		$daniel  = self::factory()->user->create( array( 'role' => 'author' ) );
		$service = Plugin::instance()->container()->get( CommentService::class );
		$comment = $service->create( 'task', $this->task, array( 'body' => 'Daniel was here' ), $daniel );

		wp_set_current_user( $this->leo );
		$this->assertTrue( current_user_can( 'eorb_delete_comment', $comment->id ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- meta capability mapped by CommentsServiceProvider.
		$this->assertSame( 200, $this->call( 'DELETE', '/comments/' . $comment->id )->get_status() );
		$this->assertSame( array(), $this->call( 'GET', '/tasks/' . $this->task . '/comments' )->get_data() );
		$this->assertContains( 'comment.deleted', $this->actions( $this->task ) );
		$this->assertSame( 404, $this->call( 'DELETE', '/comments/' . $comment->id )->get_status() );
	}

	/**
	 * Replies nest one level; a reply to a reply attaches to the top-level comment.
	 *
	 * @covers TC-WF-007i
	 */
	public function test_replies_one_level(): void {
		$top   = $this->post_as( $this->maya, array( 'body' => 'Question?' ) );
		$reply = $this->post_as(
			$this->leo,
			array(
				'body'      => 'Answer',
				'parent_id' => $top['id'],
			)
		);
		$deep  = $this->post_as(
			$this->priya,
			array(
				'body'      => 'Agree',
				'parent_id' => $reply['id'],
			)
		);

		$this->assertSame( $top['id'], $reply['parent_id'] );
		$this->assertSame( $top['id'], $deep['parent_id'] );
		$this->assertSame( 1, $this->notifications( $this->maya, 'comment_reply' ) );
		$this->assertSame( 1, $this->notifications( $this->leo, 'comment_reply' ) );

		$threads = $this->call( 'GET', '/tasks/' . $this->task . '/comments' )->get_data();
		$this->assertCount( 1, $threads );
		$this->assertSame( array( $reply['id'], $deep['id'] ), array_column( $threads[0]['replies'], 'id' ) );

		// Deleting the top-level comment keeps its replies under a stub.
		wp_set_current_user( $this->leo );
		$this->call( 'DELETE', '/comments/' . $top['id'] );
		$threads = $this->call( 'GET', '/tasks/' . $this->task . '/comments' )->get_data();
		$this->assertTrue( $threads[0]['deleted'] );
		$this->assertSame( '', $threads[0]['body_html'] );
		$this->assertCount( 2, $threads[0]['replies'] );

		wp_set_current_user( $this->leo );
		$this->assertSame(
			400,
			$this->call(
				'POST',
				'/tasks/' . $this->task . '/comments',
				array(
					'body'      => 'x',
					'parent_id' => $top['id'],
				)
			)->get_status()
		);
	}

	/**
	 * Scripts and `javascript:` links are removed from `body_html`.
	 *
	 * @covers TC-WF-007j
	 */
	public function test_body_is_sanitised(): void {
		$comment = $this->post_as( $this->leo, array( 'body' => '<script>alert(1)</script><a href="javascript:alert(1)">x</a> <strong>ok</strong>' ) );

		$this->assertStringNotContainsString( '<script', $comment['body_html'] );
		$this->assertStringNotContainsString( 'javascript:', $comment['body_html'] );
		$this->assertStringContainsString( '<strong>ok</strong>', $comment['body_html'] );
	}

	/**
	 * With the Workflows module off, comments still work: they belong to Plan (R88).
	 *
	 * @covers TC-WF-007
	 */
	public function test_works_with_workflows_off(): void {
		$modules              = (array) get_option( ModuleLoader::OPTION, array() );
		$modules['workflows'] = false;
		update_option( ModuleLoader::OPTION, $modules );

		// Drop every hook the Workflows module added (WP_UnitTestCase restores them afterwards).
		global $wp_filter;
		foreach ( $wp_filter as $name => $hook ) {
			foreach ( $hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];
					$owner    = is_array( $function ) && is_object( $function[0] ) ? get_class( $function[0] ) : '';
					if ( str_starts_with( $owner, 'EditorialOrbit\\Modules\\Workflows\\' ) ) {
						remove_filter( (string) $name, $function, $priority );
					}
				}
			}
		}
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();

		$comment = $this->post_as( $this->maya, array( 'body' => 'Works without Steps, @priya' ) );
		$this->assertSame( array( $this->priya ), $comment['mentions'] );

		$response = $this->call( 'GET', '/tasks/' . $this->task . '/comments' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $comment['id'] ), array_column( $response->get_data(), 'id' ) );
	}

	/**
	 * Cookie-signed-in comment writes need the REST nonce: none means signed out (`401`), a
	 * wrong one is refused (`403 rest_cookie_invalid_nonce`); nothing is saved either way.
	 *
	 * @covers TC-WF-007k
	 */
	public function test_comment_writes_need_the_nonce(): void {
		$GLOBALS['wp_rest_auth_cookie'] = true; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global.
		unset( $GLOBALS['wp_rest_application_password_status'] ); // An earlier app-password sign-in would skip the cookie check.

		try {
			// No nonce: core treats the request as signed out.
			wp_set_current_user( $this->leo );
			unset( $_REQUEST['_wpnonce'], $_SERVER['HTTP_X_WP_NONCE'] );
			$this->assertTrue( rest_get_server()->check_authentication() );
			$this->assertSame( 0, get_current_user_id() );
			$response = $this->call( 'POST', '/tasks/' . $this->task . '/comments', array( 'body' => 'No nonce' ) );
			$this->assertSame( 401, $response->get_status() );

			// A wrong nonce.
			wp_set_current_user( $this->leo );
			$_SERVER['HTTP_X_WP_NONCE'] = 'not-a-nonce';
			$result                     = rest_get_server()->check_authentication();
			$this->assertWPError( $result );
			$this->assertSame( 'rest_cookie_invalid_nonce', $result->get_error_code() );
			$this->assertSame( 403, $result->get_error_data()['status'] );

			// The right nonce lets the write through.
			$_SERVER['HTTP_X_WP_NONCE'] = wp_create_nonce( 'wp_rest' );
			$this->assertTrue( rest_get_server()->check_authentication() );
			$this->assertSame( $this->leo, get_current_user_id() );
			$response = $this->call( 'POST', '/tasks/' . $this->task . '/comments', array( 'body' => 'With the nonce' ) );
			$this->assertSame( 201, $response->get_status() );
		} finally {
			unset( $_SERVER['HTTP_X_WP_NONCE'], $GLOBALS['wp_rest_auth_cookie'] );
		}

		$listed = $this->call( 'GET', '/tasks/' . $this->task . '/comments' );
		$this->assertSame( array( 'With the nonce' ), array_column( (array) $listed->get_data(), 'body' ) );
	}

	/**
	 * Commenting on your own task, mentioning yourself and replying to yourself never notify
	 * you; the others mentioned still hear.
	 *
	 * @covers TC-WF-007l
	 */
	public function test_no_notification_to_yourself(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'eorb_notifications';
		// Only what the comments send: Maya was already told she was assigned.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$before = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(MAX(id), 0) FROM %i', $table ) );

		$top = $this->post_as( $this->maya, array( 'body' => 'Note to self @maya, and @priya' ) );
		$this->post_as(
			$this->maya,
			array(
				'body'      => 'Replying to myself',
				'parent_id' => $top['id'],
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$mine = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d AND id > %d', $table, $this->maya, $before ) );
		$this->assertSame( 0, $mine );
		$this->assertSame( 1, $this->notifications( $this->priya, 'mentioned' ) );
	}
}
