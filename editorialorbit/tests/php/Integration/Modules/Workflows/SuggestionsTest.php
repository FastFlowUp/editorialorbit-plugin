<?php
/**
 * Suggested edits (M1-T82): the decisions route, what syncs to the post and the open count.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

/**
 * `POST /tasks/{id}/content/suggestions/decisions` records each accept or reject (activity
 * `suggestion.accepted` / `suggestion.rejected`, action `eorb_suggestion_decided`); pending
 * insertions never reach `post_content` while pending deletions are still there; the open count
 * and the people who suggested come with the content.
 *
 * @covers TC-WF-026
 * @covers TC-WF-026b
 * @covers TC-WF-026c
 */
final class SuggestionsTest extends WorkflowsTestCase {

	public function tear_down(): void {
		remove_all_actions( 'eorb_suggestion_decided' );
		parent::tear_down();
	}

	public function test_pending_suggestions_stay_out_of_the_post_and_are_counted(): void {
		$maya = $this->sign_in( 'editor' );
		wp_update_user(
			array(
				'ID'           => $maya,
				'display_name' => 'Maya Chen',
			)
		);
		$id = $this->make_task();

		$this->save( $id, self::doc( $maya ), 1 );

		$post = (string) get_post_field( 'post_content', (int) $this->task( $id )->post_id );
		$this->assertStringContainsString( 'The plan ships in Q4.', $post, 'A pending deletion is still in the post.' );
		$this->assertStringNotContainsString( 'quietly', $post, 'A pending insertion is not.' );

		$content = $this->call( 'GET', '/tasks/' . $id . '/content' )->get_data();
		$this->assertSame( 2, $content['open_suggestions'] );
		$this->assertSame( array( 'Maya Chen' ), array_column( $content['suggesters'], 'name' ) );

		$task = $this->call( 'GET', '/tasks/' . $id, array( 'include' => array( 'content' ) ) )->get_data();
		$this->assertSame( 2, $task['content']['open_suggestions'], 'The task page can warn before Submit.' );
	}

	public function test_decisions_are_logged_and_fire_the_action(): void {
		$daniel = $this->sign_in( 'editor' );
		$id     = $this->make_task();
		$seen   = array();
		add_action(
			'eorb_suggestion_decided',
			static function ( $task_id, $mark_id, $decision, $user_id ) use ( &$seen ): void {
				$seen[] = array( $task_id, $mark_id, $decision, $user_id );
			},
			10,
			4
		);

		$response = $this->call(
			'POST',
			'/tasks/' . $id . '/content/suggestions/decisions',
			array(
				'decisions' => array(
					array(
						'mark_id'  => 's_ins',
						'decision' => 'accept',
						'kind'     => 'insertion',
						'text'     => 'quietly',
					),
					array(
						'mark_id'  => 's_del',
						'decision' => 'reject',
						'kind'     => 'deletion',
						'text'     => '<b>in Q4</b>',
					),
					array(
						'mark_id'  => 's_ins',
						'decision' => 'accept',
					),
				),
			)
		);

		$this->assertSame( 204, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame(
			array(
				array( $id, 's_ins', 'accept', $daniel ),
				array( $id, 's_del', 'reject', $daniel ),
			),
			$seen,
			'One action per suggestion; a repeated mark counts once.'
		);
		$this->assertContains( 'suggestion.accepted', $this->actions( $id ) );
		$this->assertContains( 'suggestion.rejected', $this->actions( $id ) );

		$rejected = $this->gate_entries( 'suggestion.rejected' );
		$this->assertSame( 'deletion', $rejected[0]['kind'] );
		$this->assertSame( 'in Q4', $rejected[0]['text'], 'Tags are stripped from the text.' );
		$this->assertSame( $daniel, $rejected[0]['actor_id'] );
	}

	public function test_bad_decisions_are_refused(): void {
		$this->sign_in( 'editor' );
		$id = $this->make_task();

		foreach ( array(
			array(),
			array(
				array(
					'mark_id'  => 'bad id!',
					'decision' => 'accept',
				),
			),
			array(
				array(
					'mark_id'  => 's1',
					'decision' => 'maybe',
				),
			),
			array(
				array(
					'mark_id'  => 's1',
					'decision' => 'accept',
					'kind'     => 'format',
				),
			),
		) as $decisions ) {
			$response = $this->call( 'POST', '/tasks/' . $id . '/content/suggestions/decisions', array( 'decisions' => $decisions ) );
			$this->assertSame( 400, $response->get_status(), (string) wp_json_encode( $decisions ) );
		}
		$this->assertNotContains( 'suggestion.accepted', $this->actions( $id ) );
	}

	public function test_only_people_who_can_edit_decide(): void {
		$this->sign_in( 'editor' );
		$contributor = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$id          = $this->make_task( array( 'assignee_id' => $contributor ) );
		$body        = array(
			'decisions' => array(
				array(
					'mark_id'  => 's1',
					'decision' => 'accept',
				),
			),
		);

		wp_set_current_user( $contributor );
		$this->assertSame( 403, $this->call( 'POST', '/tasks/' . $id . '/content/suggestions/decisions', $body )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertSame( 404, $this->call( 'POST', '/tasks/' . $id . '/content/suggestions/decisions', $body )->get_status() );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'POST', '/tasks/' . $id . '/content/suggestions/decisions', $body )->get_status() );
	}

	/**
	 * "The plan ships in Q4." with a pending insertion ("quietly ") and a pending deletion ("in Q4").
	 *
	 * @param int $user_id Who suggested.
	 * @return array<string, mixed>
	 */
	private static function doc( int $user_id ): array {
		$mark = static fn( string $type, string $id ): array => array(
			'type'  => $type,
			'attrs' => array(
				'mark_id' => $id,
				'user_id' => $user_id,
				'at'      => '2026-12-04T10:00:00Z',
			),
		);

		return array(
			'type'    => 'doc',
			'content' => array(
				array(
					'type'    => 'paragraph',
					'content' => array(
						array(
							'type' => 'text',
							'text' => 'The plan ',
						),
						array(
							'type'  => 'text',
							'text'  => 'quietly ',
							'marks' => array( $mark( 'eoInsertion', 's_ins' ) ),
						),
						array(
							'type' => 'text',
							'text' => 'ships ',
						),
						array(
							'type'  => 'text',
							'text'  => 'in Q4',
							'marks' => array( $mark( 'eoDeletion', 's_del' ) ),
						),
						array(
							'type' => 'text',
							'text' => '.',
						),
					),
				),
			),
		);
	}

	/**
	 * Save through the route and assert it worked.
	 *
	 * @param int                  $id       Task.
	 * @param array<string, mixed> $doc      Doc.
	 * @param int                  $expected Expected version.
	 */
	private function save( int $id, array $doc, int $expected ): void {
		$response = $this->call(
			'PUT',
			'/tasks/' . $id . '/content',
			array(
				'doc'              => $doc,
				'expected_version' => $expected,
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
	}
}
