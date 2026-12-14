<?php
/**
 * `GET|PUT /statuses`, `DELETE /statuses/{slug}` and the post statuses (M1-T17, EO-SET-002).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Statuses;

use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Tests\Integration\Modules\Plan\PlanTestCase;

/**
 * EO-SET-002 (R51a, R70).
 */
final class StatusesControllerTest extends PlanTestCase {

	/**
	 * The six built-ins as a PUT body, plus extra rows.
	 *
	 * @param array<int, array<string, mixed>> $extra Extra rows.
	 * @return array<int, array<string, mixed>>
	 */
	private function body( array $extra = array() ): array {
		$rows = array();
		foreach ( StatusRegistry::defaults() as $row ) {
			$rows[] = array(
				'slug'     => $row['slug'],
				'label'    => $row['label'],
				'color'    => $row['color'],
				'position' => $row['position'],
			);
		}

		return array_merge( $rows, $extra );
	}

	/**
	 * Add `legal-check` as an administrator.
	 */
	private function add_legal_check(): void {
		$response = $this->call(
			'PUT',
			'/statuses',
			array(
				'statuses' => $this->body(
					array(
						array(
							'slug'     => 'legal-check',
							'label'    => 'Legal check',
							'color'    => '#8a2be2',
							'position' => 0,
						),
					)
				),
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
	}

	/**
	 * Fresh install: six built-ins with colours, `needs-changes` derived, no Pitch or Brief.
	 *
	 * @covers TC-SET-002i
	 * @covers TC-SET-002
	 */
	public function test_fresh_install_lists_six_builtins(): void {
		$this->sign_in( 'author' );

		$response = $this->call( 'GET', '/statuses' );
		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertSame( array( 'draft', 'in-review', 'needs-changes', 'approved', 'scheduled', 'published' ), array_column( $data, 'slug' ) );
		$this->assertSame( array( true, true, true, true, true, true ), array_column( $data, 'builtin' ) );
		$this->assertSame( array( 'draft', 'eorb-in-review', 'draft', 'eorb-approved', 'future', 'publish' ), array_column( $data, 'post_status' ) );
		$this->assertTrue( $data[2]['derived'] );
		$this->assertFalse( $data[0]['derived'] );
		$this->assertSame( '#7F8A9C', $data[0]['color'] );
		// Other suites may leave draft tasks in the shared test database: compare with the real count.
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test assertion.
		$drafts = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}eorb_tasks WHERE status = 'draft' AND is_sent_back = 0 AND archived_at IS NULL" );
		$this->assertSame( $drafts, $data[0]['task_count'] );

		$this->assertNotNull( get_post_status_object( 'eorb-in-review' ) );
		$this->assertNotNull( get_post_status_object( 'eorb-approved' ) );
		$this->assertNull( get_post_status_object( 'eorb-pitch' ) );
		$this->assertNull( get_post_status_object( 'eorb-brief' ) );

		$preview = get_post_status_object( 'eorb-preview' );
		$this->assertNotNull( $preview );
		$this->assertFalse( $preview->public );
		$this->assertFalse( $preview->show_in_admin_all_list );
	}

	/**
	 * A built-in can't be deleted.
	 *
	 * @covers TC-SET-002b
	 */
	public function test_deleting_a_builtin_is_refused(): void {
		$this->sign_in( 'administrator' );

		$response = $this->call( 'DELETE', '/statuses/draft' );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'eorb_status_builtin', $response->get_data()['code'] );
	}

	/**
	 * A custom status is stored, registered as a post status and placed in order; built-ins
	 * can be renamed and recoloured.
	 *
	 * @covers TC-SET-002c
	 * @covers TC-SET-002g
	 */
	public function test_adding_and_reordering_statuses(): void {
		$this->sign_in( 'administrator' );
		$this->add_legal_check();

		$status = get_post_status_object( 'eorb-legal-check' );
		$this->assertNotNull( $status );
		$this->assertSame( 'Legal check', $status->label );

		$body                = $this->body(
			array(
				array(
					'slug'     => 'legal-check',
					'label'    => 'Legal check',
					'color'    => '#8a2be2',
					'position' => 6,
				),
			)
		);
		$body[0]['position'] = 4; // Draft after Approved.
		$body[1]['position'] = 0;
		$body[0]['label']    = 'Writing';
		$body[0]['color']    = '#123456';

		$response = $this->call( 'PUT', '/statuses', array( 'statuses' => $body ) );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( array( 'in-review', 'needs-changes', 'approved', 'draft', 'scheduled', 'published', 'legal-check' ), array_column( $data, 'slug' ) );
		$this->assertSame( 'Writing', $data[3]['label'] );
		$this->assertSame( '#123456', $data[3]['color'] );
		$this->assertSame( array( 0, 1, 2, 3, 4, 5, 6 ), array_column( $data, 'position' ) );
	}

	/**
	 * Duplicate, badly formed, over-length and reserved slugs are refused; nothing is stored.
	 *
	 * @covers TC-SET-002d
	 */
	public function test_invalid_slugs_are_refused(): void {
		$this->sign_in( 'administrator' );
		$this->add_legal_check();
		$before = get_option( StatusRegistry::OPTION );

		$cases = array(
			'legal-check',
			'Legal_Check',
			'a-very-long-slug',
			'publish',
			'pitch',
		);

		foreach ( $cases as $slug ) {
			$response = $this->call(
				'PUT',
				'/statuses',
				array(
					'statuses' => $this->body(
						array(
							array(
								'slug'  => 'legal-check',
								'label' => 'Legal check',
								'color' => '#8a2be2',
							),
							array(
								'slug'  => $slug,
								'label' => 'Other',
								'color' => '#8a2be2',
							),
						)
					),
				)
			);

			$this->assertSame( 400, $response->get_status(), $slug );
			$this->assertSame( 'rest_invalid_param', $response->get_data()['code'], $slug );
			$this->assertArrayHasKey( 'statuses[7].slug', $response->get_data()['data']['params'], $slug );
		}

		$this->assertSame( $before, get_option( StatusRegistry::OPTION ) );
	}

	/**
	 * Built-ins can't be left out of a PUT; colours and names are checked.
	 *
	 * @covers TC-SET-002d
	 */
	public function test_builtins_labels_and_colours_are_checked(): void {
		$this->sign_in( 'administrator' );

		$body = $this->body();
		array_pop( $body );
		$response = $this->call( 'PUT', '/statuses', array( 'statuses' => $body ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertArrayHasKey( 'statuses', $response->get_data()['data']['params'] );

		$body             = $this->body();
		$body[0]['color'] = 'red';
		$body[1]['label'] = '';
		$response         = $this->call( 'PUT', '/statuses', array( 'statuses' => $body ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertArrayHasKey( 'statuses[0].color', $response->get_data()['data']['params'] );
		$this->assertArrayHasKey( 'statuses[1].label', $response->get_data()['data']['params'] );
		$this->assertFalse( get_option( StatusRegistry::OPTION ) );
	}

	/**
	 * Deleting a status that tasks use needs a replacement; the tasks and their posts move.
	 *
	 * @covers TC-SET-002f
	 * @covers TC-SET-002e
	 */
	public function test_delete_in_use_needs_a_replacement(): void {
		$this->sign_in( 'administrator' );
		$this->add_legal_check();

		$ids = array();
		for ( $i = 0; $i < 6; $i++ ) {
			$ids[] = $this->make_task( array( 'status' => 'legal-check' ) );
		}
		$post_id = (int) $this->repository()->get( $ids[0] )?->post_id;
		$this->assertSame( 'eorb-legal-check', get_post_status( $post_id ) );

		$response = $this->call( 'DELETE', '/statuses/legal-check' );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'eorb_replacement_required', $response->get_data()['code'] );

		$response = $this->call( 'DELETE', '/statuses/legal-check', array( 'replacement' => 'published' ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );

		$response = $this->call( 'DELETE', '/statuses/legal-check', array( 'replacement' => 'draft' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'deleted' => 'legal-check',
				'moved'   => 6,
			),
			$response->get_data()
		);

		$this->repository()->forget();
		foreach ( $ids as $id ) {
			$this->assertSame( 'draft', $this->repository()->get( $id )?->status );
		}
		$this->assertSame( 'draft', get_post_status( $post_id ) );
		$this->assertContains( 'task.status_changed', $this->actions( $ids[0] ) );
		$this->assertNotContains( 'legal-check', array_column( $this->call( 'GET', '/statuses' )->get_data(), 'slug' ) );
	}

	/**
	 * A status no task uses is deleted without a replacement.
	 *
	 * @covers TC-SET-002f
	 */
	public function test_delete_unused_status(): void {
		$this->sign_in( 'administrator' );
		$this->add_legal_check();

		$response = $this->call( 'DELETE', '/statuses/legal-check' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 0, $response->get_data()['moved'] );
		$this->assertSame( 404, $this->call( 'DELETE', '/statuses/legal-check' )->get_status() );
	}

	/**
	 * Authors can read statuses but not change them; signed out gets 401.
	 *
	 * @covers TC-SET-002h
	 */
	public function test_authors_cannot_change_statuses(): void {
		$this->assertSame( 401, $this->call( 'GET', '/statuses' )->get_status() );
		$this->assertSame( 401, $this->call( 'PUT', '/statuses', array( 'statuses' => $this->body() ) )->get_status() );

		$this->sign_in( 'author' );

		$response = $this->call( 'PUT', '/statuses', array( 'statuses' => $this->body() ) );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'rest_forbidden', $response->get_data()['code'] );
		$this->assertSame( 403, $this->call( 'DELETE', '/statuses/legal-check' )->get_status() );
	}
}
