<?php
/**
 * Content versions and restore (M1-T83, EO-WF-027).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Modules\Workflows\Editor\ContentService;
use EditorialOrbit\Plugin;

/**
 * Versions are kept at most every `editor_version_interval_minutes` of editing, at every step
 * event and before and after a restore; a restore of approved content resets the approval (R18).
 *
 * @covers TC-WF-027
 * @covers TC-WF-027c
 */
final class ContentVersionsTest extends WorkflowsTestCase {

	/**
	 * The fake clock (Unix time).
	 *
	 * @var int
	 */
	private int $now = 1796000000;

	public function set_up(): void {
		parent::set_up();
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global: routes again, on the services registered above.
		rest_get_server();

		$now = &$this->now;
		Plugin::instance()->container()->get( ContentService::class )->set_clock(
			static function () use ( &$now ): int {
				return $now;
			}
		);
	}

	public function tear_down(): void {
		remove_all_filters( 'eorb_version_interval' );
		parent::tear_down();
	}

	public function test_versions_every_ten_minutes_of_editing_plus_step_events(): void {
		$this->sign_in( 'editor' );
		$id = $this->make_task();

		// 25 minutes of editing, a save every minute.
		$version = 1;
		for ( $minute = 0; $minute <= 25; $minute++ ) {
			$version    = $this->save( $id, 'Draft at minute ' . $minute, $version );
			$this->now += 60;
		}
		$this->assertSame( array( '', '', '' ), array_column( $this->versions( $id ), 'step_event' ), 'Minutes 0, 10 and 20.' );

		$this->approve( $id );

		$list = $this->versions( $id );
		$this->assertSame( array( 'approved', 'submitted', null, null, null ), array_map( static fn( array $row ) => '' === $row['step_event'] ? null : $row['step_event'], $list ) );
		$this->assertSame( array( 5, 4, 3, 2, 1 ), array_column( $list, 'version' ) );
		$this->assertNotNull( $list[0]['author'] );
		$this->assertSame( 'Q4 pricing explainer', $list[0]['title'] );

		$response = $this->call( 'GET', '/tasks/' . $id . '/content/versions', array( 'per_page' => 2 ) );
		$this->assertSame( '5', $response->get_headers()['X-WP-Total'] );
		$this->assertCount( 2, $response->get_data() );
		$this->assertArrayNotHasKey( 'doc', $response->get_data()[0] );

		$v2 = $this->call( 'GET', '/tasks/' . $id . '/content/versions/2' );
		$this->assertSame( 200, $v2->get_status() );
		$this->assertSame( 'Draft at minute 10', $v2->get_data()['doc']['content'][0]['content'][0]['text'] );

		$this->assertSame( 404, $this->call( 'GET', '/tasks/' . $id . '/content/versions/99' )->get_status() );
		$this->assertContains( 'content.saved', $this->actions( $id ) );
	}

	public function test_interval_follows_the_filter(): void {
		$this->sign_in( 'editor' );
		$id = $this->make_task();
		add_filter( 'eorb_version_interval', static fn(): int => 120 );

		$version = 1;
		for ( $minute = 0; $minute < 6; $minute++ ) {
			$version    = $this->save( $id, 'Minute ' . $minute, $version );
			$this->now += 60;
		}

		$this->assertCount( 3, $this->versions( $id ) );
	}

	public function test_restore_keeps_both_sides_and_resets_the_approval(): void {
		$this->sign_in( 'editor' );
		$id         = $this->make_task();
		$version    = $this->save( $id, 'First draft', 1 );
		$this->now += 900;
		$version    = $this->save( $id, 'Second draft', $version );
		$this->approve( $id );
		$this->assertSame( 'approved', $this->task( $id )->status );

		$this->assertSame( 400, $this->call( 'POST', '/tasks/' . $id . '/content/versions/1/restore' )->get_status(), 'Needs confirm.' );

		$response = $this->call( 'POST', '/tasks/' . $id . '/content/versions/1/restore', array( 'confirm' => true ) );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertSame( 1, $data['restored_from'] );
		$this->assertSame( $version + 1, $data['version'] );
		$this->assertSame( 'First draft', $data['content']['doc']['content'][0]['content'][0]['text'] );
		$this->assertStringContainsString( 'First draft', (string) get_post_field( 'post_content', (int) $this->task( $id )->post_id ) );

		$labels = array_column( $this->versions( $id ), 'label' );
		$this->assertSame( 'Restored from version 1', $labels[0] );
		$this->assertSame( 'Before restoring version 1', $labels[1] );
		$this->assertSame( $data['kept_as'], $this->versions( $id )[0]['version'] );

		$this->assertSame( 'in-review', $this->task( $id )->status, 'R18 applies to a restore.' );
		$this->assertContains( 'content.restored', $this->actions( $id ) );
		$this->assertSame( 404, $this->call( 'POST', '/tasks/' . $id . '/content/versions/42/restore', array( 'confirm' => true ) )->get_status() );
	}

	public function test_viewer_can_list_but_not_restore(): void {
		$this->sign_in( 'editor' );
		$contributor = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$id          = $this->make_task( array( 'assignee_id' => $contributor ) );
		$this->save( $id, 'Draft', 1 );

		wp_set_current_user( $contributor );
		$this->assertSame( 200, $this->call( 'GET', '/tasks/' . $id . '/content/versions' )->get_status() );
		$this->assertSame( 403, $this->call( 'POST', '/tasks/' . $id . '/content/versions/1/restore', array( 'confirm' => true ) )->get_status() );
	}

	/**
	 * Save a one-paragraph doc; returns the new version.
	 *
	 * @param int    $id       Task.
	 * @param string $text     Paragraph text.
	 * @param int    $expected Expected version.
	 */
	private function save( int $id, string $text, int $expected ): int {
		$response = $this->call(
			'PUT',
			'/tasks/' . $id . '/content',
			array(
				'doc'              => array(
					'type'    => 'doc',
					'content' => array(
						array(
							'type'    => 'paragraph',
							'content' => array(
								array(
									'type' => 'text',
									'text' => $text,
								),
							),
						),
					),
				),
				'expected_version' => $expected,
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return (int) $response->get_data()['version'];
	}

	/**
	 * The versions list of a task (first 100).
	 *
	 * @param int $id Task.
	 * @return list<array<string, mixed>>
	 */
	private function versions( int $id ): array {
		$response = $this->call( 'GET', '/tasks/' . $id . '/content/versions', array( 'per_page' => 100 ) );
		$this->assertSame( 200, $response->get_status() );

		return array_map(
			static fn( array $row ): array => array( 'step_event' => $row['step_event'] ?? '' ) + $row,
			$response->get_data()
		);
	}
}
