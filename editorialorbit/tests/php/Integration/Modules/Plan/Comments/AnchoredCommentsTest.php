<?php
/**
 * Inline comments anchored to text (M1-T81).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan\Comments;

use EditorialOrbit\Core\Notifications\NotificationsServiceProvider;
use EditorialOrbit\Modules\Plan\Comments\Comment;
use EditorialOrbit\Tests\Integration\Core\Activity\ActivityControllerTest;
use EditorialOrbit\Tests\Integration\Modules\Workflows\WorkflowsTestCase;

/**
 * EO-WF-025. Cast: Leo (editor) creates the task and its post; Maya (author) is the assignee
 * and can view but not edit it; Priya (editor) can edit every task; Carla (contributor) can't
 * view it.
 */
final class AnchoredCommentsTest extends WorkflowsTestCase {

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
	 * Carla, contributor.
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
		$this->carla = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$this->leo   = $this->sign_in( 'editor' );
		$this->task  = $this->make_task( array( 'assignee_id' => $this->maya ) );
	}

	/**
	 * Post an anchored comment as a user.
	 *
	 * @param int    $user_id User.
	 * @param string $mark_id Mark ID.
	 * @param string $body    Body.
	 * @return array<string, mixed>
	 */
	private function anchor_as( int $user_id, string $mark_id, string $body = 'Can we source the 40%?' ): array {
		wp_set_current_user( $user_id );
		$response = $this->call(
			'POST',
			'/tasks/' . $this->task . '/comments',
			array(
				'body'   => $body,
				'anchor' => array(
					'mark_id' => $mark_id,
					'quote'   => 'cut onboarding time by 40%',
					'version' => 3,
				),
			)
		);
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return (array) $response->get_data();
	}

	/**
	 * Comment IDs listed with filters.
	 *
	 * @param array<string, mixed> $query Query.
	 * @return list<int>
	 */
	private function listed( array $query ): array {
		$response = $this->call( 'GET', '/tasks/' . $this->task . '/comments', $query );
		$this->assertSame( 200, $response->get_status() );

		return array_map( 'intval', array_column( (array) $response->get_data(), 'id' ) );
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
	 * An anchored comment is saved with its anchor, mentions notify, and it is listed with
	 * `anchored`; replies take no anchor.
	 *
	 * @covers TC-WF-025
	 */
	public function test_anchored_comment_is_saved_and_listed(): void {
		$comment = $this->anchor_as( $this->priya, 'c_9f2', 'Can we source the 40%? @maya' );

		$this->assertSame(
			array(
				'mark_id' => 'c_9f2',
				'quote'   => 'cut onboarding time by 40%',
				'version' => 3,
			),
			$comment['anchor']
		);
		$this->assertNull( $comment['resolved_at'] );
		$this->assertNull( $comment['resolved_by'] );
		$this->assertTrue( $comment['can']['resolve'] );
		$this->assertSame( array( $this->maya ), $comment['mentions'] );
		$this->assertSame( 1, $this->notifications( $this->maya, 'mentioned' ) );

		wp_set_current_user( $this->maya );
		$plain = $this->call( 'POST', '/tasks/' . $this->task . '/comments', array( 'body' => 'A plain one' ) )->get_data();
		$this->assertNull( $plain['anchor'] );
		$this->assertFalse( $plain['can']['resolve'] );

		$this->assertSame( array( $comment['id'] ), $this->listed( array( 'anchored' => true ) ) );
		$this->assertSame( array( $plain['id'] ), $this->listed( array( 'anchored' => false ) ) );
		$this->assertSame( array( $comment['id'], $plain['id'] ), $this->listed( array() ) );

		// Maya can view the task but not edit it: she can't resolve.
		$listed = $this->call( 'GET', '/tasks/' . $this->task . '/comments', array( 'anchored' => true ) )->get_data();
		$this->assertFalse( $listed[0]['can']['resolve'] );

		$reply = $this->call(
			'POST',
			'/tasks/' . $this->task . '/comments',
			array(
				'body'      => 'Source is the Q3 survey.',
				'parent_id' => $comment['id'],
			)
		);
		$this->assertSame( 201, $reply->get_status() );
		$this->assertNull( $reply->get_data()['anchor'] );
	}

	/**
	 * Bad anchors are refused with 400 and nothing is saved: a bad mark ID, no quote, a reply,
	 * a campaign comment.
	 *
	 * @covers TC-WF-025
	 */
	public function test_bad_anchors_are_refused(): void {
		$first = $this->anchor_as( $this->priya, 'c_1' );

		$bad = array(
			array(
				'mark_id' => 'c 1;drop',
				'quote'   => 'x',
			),
			array(
				'mark_id' => 'c_2',
				'quote'   => '   ',
			),
			array( 'quote' => 'x' ),
		);
		foreach ( $bad as $anchor ) {
			$response = $this->call(
				'POST',
				'/tasks/' . $this->task . '/comments',
				array(
					'body'   => 'Hi',
					'anchor' => $anchor,
				)
			);
			$this->assertSame( 400, $response->get_status(), (string) wp_json_encode( $anchor ) );
			$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		}

		$reply = $this->call(
			'POST',
			'/tasks/' . $this->task . '/comments',
			array(
				'body'      => 'Hi',
				'parent_id' => $first['id'],
				'anchor'    => array(
					'mark_id' => 'c_3',
					'quote'   => 'x',
				),
			)
		);
		$this->assertSame( 400, $reply->get_status() );

		$this->assertSame( array( $first['id'] ), $this->listed( array() ) );
	}

	/**
	 * A long quote is cut to 1,000 characters; tags are stripped.
	 *
	 * @covers TC-WF-025
	 */
	public function test_quote_is_plain_text_and_capped(): void {
		wp_set_current_user( $this->priya );
		$response = $this->call(
			'POST',
			'/tasks/' . $this->task . '/comments',
			array(
				'body'   => 'Long one',
				'anchor' => array(
					'mark_id' => 'c_long',
					'quote'   => '<b>Bold</b> ' . str_repeat( 'a', 1200 ),
				),
			)
		);
		$this->assertSame( 201, $response->get_status() );
		$quote = $response->get_data()['anchor']['quote'];
		$this->assertStringStartsWith( 'Bold a', $quote );
		$this->assertSame( 1000, mb_strlen( $quote ) );
		$this->assertSame( 0, $response->get_data()['anchor']['version'] );
	}

	/**
	 * Anyone who can edit the task resolves and reopens; the hook fires, both are logged, the
	 * filters follow; others get 403, people who can't view get 404, plain comments 409.
	 *
	 * @covers TC-WF-025c
	 */
	public function test_resolve_and_reopen(): void {
		$comment = $this->anchor_as( $this->maya, 'c_res' );
		$fired   = array();
		add_action(
			'eorb_comment_resolved',
			static function ( Comment $changed, bool $resolved, int $user_id ) use ( &$fired ): void {
				$fired[] = array( $changed->id, $resolved, $user_id );
			},
			10,
			3
		);

		// Maya wrote it but can't edit the task.
		wp_set_current_user( $this->maya );
		$this->assertSame( 403, $this->call( 'POST', '/comments/' . $comment['id'] . '/resolve' )->get_status() );

		wp_set_current_user( $this->carla );
		$this->assertSame( 404, $this->call( 'POST', '/comments/' . $comment['id'] . '/resolve' )->get_status() );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'POST', '/comments/' . $comment['id'] . '/resolve' )->get_status() );

		wp_set_current_user( $this->priya );
		$resolved = $this->call( 'POST', '/comments/' . $comment['id'] . '/resolve' );
		$this->assertSame( 200, $resolved->get_status() );
		$this->assertSame( $comment['id'], $resolved->get_data()['id'] );
		$this->assertNotNull( $resolved->get_data()['resolved_at'] );
		$this->assertSame(
			array(
				'id'   => $this->priya,
				'name' => 'Priya',
			),
			$resolved->get_data()['resolved_by']
		);

		// Resolving again changes nothing and fires nothing.
		$this->assertSame( 200, $this->call( 'POST', '/comments/' . $comment['id'] . '/resolve' )->get_status() );
		$this->assertSame( array( array( $comment['id'], true, $this->priya ) ), $fired );

		$this->assertSame( array( $comment['id'] ), $this->listed( array( 'resolved' => true ) ) );
		$this->assertSame( array(), $this->listed( array( 'resolved' => false ) ) );

		$reopened = $this->call( 'POST', '/comments/' . $comment['id'] . '/reopen' );
		$this->assertSame( 200, $reopened->get_status() );
		$this->assertNull( $reopened->get_data()['resolved_at'] );
		$this->assertNull( $reopened->get_data()['resolved_by'] );
		$this->assertSame( array( $comment['id'] ), $this->listed( array( 'resolved' => false ) ) );
		$this->assertSame( array( $comment['id'], false, $this->priya ), $fired[1] );

		$actions = $this->actions( $this->task );
		$this->assertContains( 'comment.resolved', $actions );
		$this->assertContains( 'comment.reopened', $actions );

		// A plain comment isn't anchored: 409.
		$plain  = $this->call( 'POST', '/tasks/' . $this->task . '/comments', array( 'body' => 'Plain' ) )->get_data();
		$answer = $this->call( 'POST', '/comments/' . $plain['id'] . '/resolve' );
		$this->assertSame( 409, $answer->get_status() );
		$this->assertSame( 'eorb_not_anchored', $answer->get_data()['code'] );
	}

	/**
	 * The comment mark stays in the editor doc, never in `post_content`.
	 *
	 * @covers TC-WF-025d
	 */
	public function test_sync_leaves_no_comment_markup(): void {
		$comment = $this->anchor_as( $this->leo, 'c_sync' );
		$this->assertSame( 'c_sync', $comment['anchor']['mark_id'] );

		$doc = array(
			'type'    => 'doc',
			'content' => array(
				array(
					'type'    => 'paragraph',
					'content' => array(
						array(
							'type' => 'text',
							'text' => 'We managed to ',
						),
						array(
							'type'  => 'text',
							'text'  => 'cut onboarding time by 40%',
							'marks' => array(
								array(
									'type'  => 'eoComment',
									'attrs' => array( 'mark_id' => 'c_sync' ),
								),
							),
						),
						array(
							'type' => 'text',
							'text' => '.',
						),
					),
				),
			),
		);

		wp_set_current_user( $this->leo );
		$saved = $this->call(
			'PUT',
			'/tasks/' . $this->task . '/content',
			array(
				'doc'              => $doc,
				'expected_version' => 1,
			)
		);
		$this->assertSame( 200, $saved->get_status(), (string) wp_json_encode( $saved->get_data() ) );

		$stored = $this->call( 'GET', '/tasks/' . $this->task . '/content' )->get_data();
		$this->assertStringContainsString( 'c_sync', (string) wp_json_encode( $stored['doc'] ) );

		$content = (string) get_post_field( 'post_content', (int) $this->task( $this->task )->post_id );
		$this->assertStringContainsString( 'cut onboarding time by 40%', $content );
		$this->assertStringNotContainsString( 'c_sync', $content );
		$this->assertStringNotContainsString( 'eoComment', $content );
		$this->assertStringNotContainsString( 'data-eo-comment', $content );
	}
}
