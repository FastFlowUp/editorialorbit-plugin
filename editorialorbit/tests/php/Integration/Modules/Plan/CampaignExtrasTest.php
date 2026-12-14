<?php
/**
 * Campaign comments, files, following and History (M1-T105, EO-PLAN-028).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

/**
 * Routes under `/campaigns/{id}`: comments, attachments, watch; and the campaign History
 * entries this task adds (tasks joining and leaving, files).
 */
final class CampaignExtrasTest extends CampaignsTestCase {

	/**
	 * An author who can't edit the campaign reads and writes comments but can't add files.
	 *
	 * @covers TC-PLAN-028c
	 */
	public function test_author_reads_comments_but_cannot_attach(): void {
		$this->sign_in( 'editor' );
		$campaign = $this->make_campaign();
		$this->assertSame( 201, $this->call( 'POST', "/campaigns/$campaign/comments", array( 'body' => 'Kick-off on Monday.' ) )->get_status() );

		$this->sign_in( 'author' );
		$read = $this->call( 'GET', "/campaigns/$campaign/comments" );
		$this->assertSame( 200, $read->get_status() );
		$this->assertSame( array( 'Kick-off on Monday.' ), array_column( $read->get_data(), 'body' ) );
		$this->assertSame( 201, $this->call( 'POST', "/campaigns/$campaign/comments", array( 'body' => 'Noted.' ) )->get_status() );

		$media  = self::factory()->attachment->create( array( 'post_mime_type' => 'application/pdf' ) );
		$attach = $this->call( 'POST', "/campaigns/$campaign/attachments", array( 'attachment_ids' => array( $media ) ) );
		$this->assertSame( 403, $attach->get_status() );
		$this->assertSame( 200, $this->call( 'GET', "/campaigns/$campaign/attachments" )->get_status() );
	}

	/**
	 * Comments and replies are stored on the campaign; a mentioned person who can view it is
	 * notified, one who can't is neither stored nor notified.
	 *
	 * @covers TC-PLAN-028
	 */
	public function test_comment_reply_and_mention(): void {
		$editor2  = self::factory()->user->create(
			array(
				'role'       => 'editor',
				'user_login' => 'editor2',
			)
		);
		$outsider = self::factory()->user->create(
			array(
				'role'       => 'author',
				'user_login' => 'outsider',
			)
		);
		$this->sign_in( 'editor' );
		$campaign = $this->make_campaign(
			array(
				'members' => array(
					'users' => array( $editor2 ),
					'roles' => array( 'editor' ),
				),
			)
		);

		$posted = $this->call( 'POST', "/campaigns/$campaign/comments", array( 'body' => "Ready? @[user:$editor2] @[user:$outsider]" ) );
		$this->assertSame( 201, $posted->get_status(), (string) wp_json_encode( $posted->get_data() ) );
		$comment = $posted->get_data();
		$this->assertSame( array( $editor2 ), $comment['mentions'] );

		$reply = $this->call(
			'POST',
			"/campaigns/$campaign/comments",
			array(
				'body'      => 'Yes.',
				'parent_id' => $comment['id'],
			)
		);
		$this->assertSame( 201, $reply->get_status() );
		$this->assertSame( $comment['id'], $reply->get_data()['parent_id'] );

		$threads = $this->call( 'GET', "/campaigns/$campaign/comments" )->get_data();
		$this->assertCount( 1, $threads );
		$this->assertSame( array( 'Yes.' ), array_column( $threads[0]['replies'], 'body' ) );
		$this->assertSame( 2, $this->rows( "SELECT COUNT(*) FROM %i WHERE object_type = 'campaign' AND object_id = %d", 'eorb_comments', $campaign ) );
		$this->assertSame( 1, $this->rows( "SELECT COUNT(*) FROM %i WHERE user_id = %d AND event_type = 'mentioned'", 'eorb_notifications', $editor2 ) );
		$this->assertSame( 0, $this->rows( "SELECT COUNT(*) FROM %i WHERE user_id = %d AND event_type = 'mentioned'", 'eorb_notifications', $outsider ) );

		// An empty comment is refused.
		$this->assertSame( 400, $this->call( 'POST', "/campaigns/$campaign/comments", array( 'body' => '' ) )->get_status() );
	}

	/**
	 * Files: link Media Library items, upload is the shared path; list, include, remove (the
	 * media stays) and History entries.
	 *
	 * @covers TC-PLAN-028
	 */
	public function test_files_are_listed_and_removed(): void {
		$this->sign_in( 'editor' );
		$campaign = $this->make_campaign();
		$media    = array(
			self::factory()->attachment->create(
				array(
					'post_mime_type' => 'application/pdf',
					'post_title'     => 'Launch brief',
				)
			),
			self::factory()->attachment->create(
				array(
					'post_mime_type' => 'image/jpeg',
					'post_title'     => 'Hero',
				)
			),
		);

		$added = $this->call( 'POST', "/campaigns/$campaign/attachments", array( 'attachment_ids' => $media ) );
		$this->assertSame( 201, $added->get_status(), (string) wp_json_encode( $added->get_data() ) );
		$this->assertSame( array( 'Launch brief', 'Hero' ), array_column( $this->call( 'GET', "/campaigns/$campaign/attachments" )->get_data(), 'title' ) );
		$this->assertCount( 2, $this->call( 'GET', "/campaigns/$campaign", array( 'include' => array( 'attachments' ) ) )->get_data()['attachments'] );

		$row = $added->get_data()[0];
		$this->assertSame( array( 'deleted' => true ), $this->call( 'DELETE', "/campaigns/$campaign/attachments/{$row['id']}" )->get_data() );
		$this->assertSame( 'attachment', get_post_type( $media[0] ) );
		$this->assertSame( 404, $this->call( 'DELETE', "/campaigns/$campaign/attachments/{$row['id']}" )->get_status() );

		$actions = $this->history( $campaign );
		$this->assertSame( 2, count( array_keys( $actions, 'campaign.attachment_added', true ) ) );
		$this->assertContains( 'campaign.attachment_removed', $actions );

		$entries = $this->call(
			'GET',
			'/activity',
			array(
				'object_type' => 'campaign',
				'object_id'   => $campaign,
			)
		)->get_data();
		$this->assertSame( 'Removed a file', $entries[0]['label'] );
		$this->assertSame( 'Launch brief', $entries[0]['before']['title'] );
	}

	/**
	 * History: created, dates, tasks joining and leaving and sub-campaigns, newest first.
	 *
	 * @covers TC-PLAN-028b
	 */
	public function test_history_shows_campaign_events_newest_first(): void {
		$this->sign_in( 'editor' );
		$campaign = $this->make_campaign();
		$this->call(
			'PATCH',
			"/campaigns/$campaign",
			array(
				'start_date' => '2026-11-09',
				'end_date'   => '2026-11-15',
			)
		);
		$this->make_campaign(
			array(
				'title'     => 'Emails',
				'parent_id' => $campaign,
			)
		);

		$created = $this->call(
			'POST',
			'/tasks',
			array(
				'title'       => 'Launch FAQ',
				'create_post' => false,
				'campaign_id' => $campaign,
			)
		);
		$this->assertSame( 201, $created->get_status(), (string) wp_json_encode( $created->get_data() ) );
		$task = (int) $created->get_data()['id'];
		$this->call( 'PATCH', "/tasks/$task", array( 'campaign_id' => null ) );

		$entries = $this->call(
			'GET',
			'/activity',
			array(
				'object_type' => 'campaign',
				'object_id'   => $campaign,
			)
		)->get_data();
		$this->assertSame( 'campaign.created', $entries[ count( $entries ) - 1 ]['action'] );

		$removed = $entries[0];
		$this->assertSame( 'campaign.updated', $removed['action'] );
		$this->assertSame( $task, $removed['before']['task_removed'] );
		$this->assertSame( 'Launch FAQ', $removed['meta']['task']['title'] );
		$this->assertSame( $task, $entries[1]['after']['task_added'] );
		$this->assertArrayHasKey( 'sub_campaign_added', $entries[2]['after'] );
		$this->assertSame( '2026-11-09', $entries[3]['after']['start_date'] );
	}

	/**
	 * Follow and stop following; `include[]=watchers` says whether I follow.
	 */
	public function test_follow_and_stop(): void {
		$this->sign_in( 'editor' );
		$campaign = $this->make_campaign();

		$this->assertSame(
			array(
				'watching'      => true,
				'watcher_count' => 1,
			),
			$this->call( 'PUT', "/campaigns/$campaign/watch" )->get_data()
		);
		$data = $this->call( 'GET', "/campaigns/$campaign", array( 'include' => array( 'watchers' ) ) )->get_data();
		$this->assertTrue( $data['watching'] );
		$this->assertSame( array( get_current_user_id() ), array_column( $data['watchers'], 'id' ) );

		$this->assertFalse( $this->call( 'DELETE', "/campaigns/$campaign/watch" )->get_data()['watching'] );
		$this->assertFalse( $this->call( 'GET', "/campaigns/$campaign", array( 'include' => array( 'watchers' ) ) )->get_data()['watching'] );
	}

	/**
	 * Signed out: 401 before anything else; a campaign the user can't see, or a deleted one:
	 * 404; mention search is limited to people who can view the campaign.
	 */
	public function test_permissions_and_hidden_campaigns(): void {
		$this->sign_in( 'editor' );
		$member = self::factory()->user->create(
			array(
				'role'         => 'author',
				'display_name' => 'Mira Member',
			)
		);
		self::factory()->user->create(
			array(
				'role'         => 'author',
				'display_name' => 'Mira Outside',
			)
		);
		$hidden = $this->make_campaign(
			array(
				'members' => array(
					'users' => array( $member ),
					'roles' => array( 'editor' ),
				),
			)
		);
		$names  = array_column(
			$this->call(
				'GET',
				'/users',
				array(
					'search'      => 'Mira',
					'can'         => 'view_campaign',
					'campaign_id' => $hidden,
				)
			)->get_data(),
			'name'
		);
		$this->assertSame( array( 'Mira Member' ), $names );

		$gone = $this->make_campaign( array( 'title' => 'Gone' ) );
		$this->call( 'DELETE', "/campaigns/$gone" );
		$this->assertSame( 404, $this->call( 'GET', "/campaigns/$gone/comments" )->get_status() );

		wp_set_current_user( 0 );
		foreach ( array( array( 'GET', 'comments' ), array( 'POST', 'comments' ), array( 'GET', 'attachments' ), array( 'POST', 'attachments' ), array( 'PUT', 'watch' ), array( 'DELETE', 'watch' ) ) as $route ) {
			$this->assertSame( 401, $this->call( $route[0], "/campaigns/$hidden/{$route[1]}" )->get_status(), implode( ' ', $route ) );
		}
		$this->assertSame( 401, $this->call( 'DELETE', "/campaigns/$hidden/attachments/1" )->get_status() );

		$this->sign_in( 'author' );
		$this->assertSame( 404, $this->call( 'GET', "/campaigns/$hidden/comments" )->get_status() );
		$this->assertSame( 404, $this->call( 'POST', "/campaigns/$hidden/comments", array( 'body' => 'Hi' ) )->get_status() );
		$this->assertSame( 404, $this->call( 'PUT', "/campaigns/$hidden/watch" )->get_status() );
		$this->assertSame(
			404,
			$this->call(
				'GET',
				'/users',
				array(
					'search'      => 'Mira',
					'can'         => 'view_campaign',
					'campaign_id' => $hidden,
				)
			)->get_status()
		);
	}

	/**
	 * Activity actions on a campaign (its own entries), oldest first.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return list<string>
	 */
	private function history( int $campaign_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$actions = $wpdb->get_col( $wpdb->prepare( 'SELECT action FROM %i WHERE campaign_id = %d ORDER BY id', $wpdb->prefix . 'eorb_activity', $campaign_id ) );

		return array_values( array_map( 'strval', $actions ) );
	}

	/**
	 * A count from one of our tables.
	 *
	 * @param string $sql   Query with `%i` for the table and one `%d`.
	 * @param string $table Table without the prefix.
	 * @param int    $id    The `%d` value.
	 */
	private function rows( string $sql, string $table, int $id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- test read; the query is a literal from this class.
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $wpdb->prefix . $table, $id ) );
	}
}
