<?php
/**
 * Task briefs: the brief routes, history, "Updated since you started" and privacy (M1-T47).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Briefs;

use EditorialOrbit\Core\Activity\ActivityAccess;
use EditorialOrbit\Modules\Briefs\BriefRepository;
use EditorialOrbit\Modules\Briefs\BriefService;
use EditorialOrbit\Modules\Briefs\BriefsServiceProvider;
use EditorialOrbit\Modules\Briefs\BriefTemplates;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Modules\Plan\PlanTestCase;
use WP_REST_Response;

/**
 * Integration tests for the Briefs module.
 */
final class BriefsControllerTest extends PlanTestCase {

	public function set_up(): void {
		parent::set_up();

		$container = Plugin::instance()->container();
		$briefs    = null;
		foreach ( Plugin::instance()->providers() as $provider ) {
			if ( $provider instanceof BriefsServiceProvider ) {
				$briefs = $provider;
			}
		}
		if ( null === $briefs ) {
			Plugin::instance()->add_provider( new BriefsServiceProvider() );
		} else {
			$briefs->register( $container ); // Fresh services: Plan's repository was just rebuilt.
			$briefs->boot();
		}
		delete_option( BriefTemplates::OPTION );

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();
	}

	/**
	 * Save a brief as the current user.
	 *
	 * @param int                  $task_id Task.
	 * @param array<string, mixed> $body    Body.
	 */
	private function put( int $task_id, array $body ): WP_REST_Response {
		return $this->call( 'PUT', '/tasks/' . $task_id . '/brief', $body );
	}

	/**
	 * Activity rows of one action on a task.
	 *
	 * @param int    $task_id Task.
	 * @param string $action  Action.
	 * @return list<array<string, mixed>>
	 */
	private function entries( int $task_id, string $action ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE task_id = %d AND action = %s ORDER BY id', $wpdb->prefix . 'eorb_activity', $task_id, $action ), ARRAY_A );

		return array_values( (array) $rows );
	}

	/**
	 * An editor's task with a brief, and the editor's ID.
	 *
	 * @param array<string, mixed> $sections Sections.
	 * @return array{0: int, 1: int} Task ID, editor ID.
	 */
	private function task_with_brief( array $sections = array( 'objective' => 'Explain the new pricing tiers' ) ): array {
		$maya = $this->sign_in( 'editor' );
		$task = $this->make_task( array( 'create_post' => false ) ); // Edit access then follows creator and assignee.
		$this->assertSame( 201, $this->put( $task, array( 'sections' => $sections ) )->get_status() );

		return array( $task, $maya );
	}

	/**
	 * Saving a first brief: 201, "Brief attached", status unchanged, logged.
	 *
	 * @covers TC-BRF-001b
	 */
	public function test_create_brief(): void {
		$this->sign_in( 'editor' );
		$task = $this->make_task();

		$response = $this->put(
			$task,
			array(
				'sections' => array(
					'objective'         => 'Explain the new pricing tiers',
					'target_word_count' => 1200,
				),
				'links'    => array(
					array(
						'url'   => 'https://example.com/benchmarks',
						'label' => 'Benchmarks',
					),
				),
			)
		);

		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertSame( 1, $data['version'] );
		$this->assertSame( 'standard', $data['template']['key'] );
		$this->assertSame( 1200, ( (array) $data['sections'] )['target_word_count'] );
		$this->assertTrue( $data['can_edit'] );

		$this->repository()->forget();
		$stored = $this->repository()->get( $task );
		$this->assertNotNull( $stored );
		$this->assertTrue( $stored->has_brief );
		$this->assertSame( 'draft', $stored->status );
		$this->assertCount( 1, $this->entries( $task, 'brief.created' ) );

		$shape = $this->call( 'GET', '/tasks/' . $task, array( 'include' => array( 'brief' ) ) )->get_data();
		$this->assertTrue( $shape['has_brief'] );
		$this->assertSame( 'Explain the new pricing tiers', $shape['brief_summary'] );
		$this->assertSame( $data['id'], $shape['brief']['id'] );
	}

	/**
	 * Saving a brief never changes the task's status.
	 *
	 * @covers TC-BRF-001c
	 */
	public function test_saving_keeps_status_in_review(): void {
		$this->sign_in( 'editor' );
		$task = $this->make_task();
		$this->repository()->update( $task, array( 'status' => 'in-review' ) );

		$this->assertSame( 201, $this->put( $task, array( 'sections' => array( 'objective' => 'Why' ) ) )->get_status() );

		$this->repository()->forget();
		$this->assertSame( 'in-review', $this->repository()->get( $task )?->status );
	}

	/**
	 * An empty objective is refused per field and nothing is saved.
	 *
	 * @covers TC-BRF-001d
	 */
	public function test_objective_required(): void {
		$this->sign_in( 'editor' );
		$task = $this->make_task();

		$response = $this->put( $task, array( 'sections' => array( 'audience' => 'Developers' ) ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertArrayHasKey( 'sections.objective', $response->get_data()['data']['params'] );
		$this->assertSame( 404, $this->call( 'GET', '/tasks/' . $task . '/brief' )->get_status() );
	}

	/**
	 * Only http and https links.
	 *
	 * @covers TC-BRF-001f
	 */
	public function test_links_must_be_http(): void {
		$this->sign_in( 'editor' );
		$task = $this->make_task();

		foreach ( array( 'javascript:alert(1)', 'ftp://x', 'benchmarks page' ) as $url ) {
			$response = $this->put(
				$task,
				array(
					'sections' => array( 'objective' => 'Why' ),
					'links'    => array(
						array(
							'url'   => $url,
							'label' => 'x',
						),
					),
				)
			);
			$this->assertSame( 400, $response->get_status(), $url );
			$this->assertArrayHasKey( 'links.0.url', $response->get_data()['data']['params'] );
		}
	}

	/**
	 * 10,000 characters and 20 links pass; one more of either is refused (BRF rule 4).
	 *
	 * @covers TC-BRF-001g
	 */
	public function test_limits(): void {
		$this->sign_in( 'editor' );
		$task  = $this->make_task();
		$link  = array(
			'url'   => 'https://example.com/',
			'label' => 'x',
		);
		$long  = str_repeat( 'a', BriefService::MAX_SECTION_LENGTH );
		$base  = array( 'objective' => 'Why' );
		$links = array_fill( 0, BriefService::MAX_LINKS, $link );

		$this->assertSame( 400, $this->put( $task, array( 'sections' => $base + array( 'notes' => $long . 'a' ) ) )->get_status() );
		$this->assertSame(
			400,
			$this->put(
				$task,
				array(
					'sections' => $base,
					'links'    => array_merge( $links, array( $link ) ),
				)
			)->get_status()
		);
		$this->assertSame(
			201,
			$this->put(
				$task,
				array(
					'sections' => $base + array( 'notes' => $long ),
					'links'    => $links,
				)
			)->get_status()
		);
	}

	/**
	 * A user who can't see the task gets 404 (existence hidden, rest-api.md §1). Anyone who can
	 * edit the task edits its brief (R91), but only the author or `eorb_edit_all_tasks` deletes it.
	 *
	 * @covers TC-BRF-001i
	 * @covers TC-BRF-002b
	 */
	public function test_edit_access_follows_the_task(): void {
		list( $task ) = $this->task_with_brief();

		$this->sign_in( 'contributor' );
		$this->assertSame( 404, $this->put( $task, array( 'sections' => array( 'objective' => 'Mine' ) ) )->get_status() );

		// Daniel is the assignee: he can edit the task but isn't the brief's author.
		$daniel = $this->sign_in( 'author' );
		$this->repository()->update( $task, array( 'assignee_id' => $daniel ) );
		$this->repository()->forget();
		Plugin::instance()->container()->get( BriefRepository::class )->forget();

		$this->assertTrue( current_user_can( 'eorb_edit_task', $task ) );
		$read = $this->call( 'GET', '/tasks/' . $task . '/brief' );
		$this->assertSame( 200, $read->get_status() );
		$this->assertTrue( $read->get_data()['can_edit'] );
		$this->assertFalse( $read->get_data()['can_delete'] );
		$this->assertSame( 200, $this->put( $task, array( 'sections' => array( 'objective' => 'Mine' ) ) )->get_status() );
	}

	/**
	 * Text is stored as plain text: tags and handlers are stripped.
	 *
	 * @covers TC-BRF-001j
	 */
	public function test_sections_are_sanitised(): void {
		$this->sign_in( 'editor' );
		$task = $this->make_task();

		$data     = $this->put(
			$task,
			array(
				'sections' => array(
					'objective' => 'Hello <script>alert(1)</script> world',
					'notes'     => "Line one\n<img src=x onerror=alert(1)>Line two",
				),
			)
		)->get_data();
		$sections = (array) $data['sections'];

		$this->assertStringNotContainsString( '<script', $sections['objective'] );
		$this->assertStringNotContainsString( 'onerror', $sections['notes'] );
		$this->assertStringContainsString( "\n", $sections['notes'] );
	}

	/**
	 * Unsigned-in requests get 401 before any validation.
	 *
	 * @covers TC-BRF-001i
	 */
	public function test_signed_out(): void {
		$this->sign_in( 'editor' );
		$task = $this->make_task();
		wp_set_current_user( 0 );

		$this->assertSame( 401, $this->put( $task, array( 'sections' => 'nope' ) )->get_status() );
		$this->assertSame( 401, $this->call( 'GET', '/tasks/' . $task . '/brief' )->get_status() );
	}

	/**
	 * No template for the post type: the Standard brief is used.
	 *
	 * @covers TC-BRF-003c
	 */
	public function test_standard_template_by_default(): void {
		list( $task ) = $this->task_with_brief();

		$data = $this->call( 'GET', '/tasks/' . $task . '/brief' )->get_data();

		$this->assertSame( 'standard', $data['template']['key'] );
		$this->assertSame( 'objective', $data['template']['sections'][0]['key'] );
		$this->assertTrue( $data['template']['sections'][0]['required'] );
		$this->assertCount( 10, $data['template']['sections'] ); // Reference links is the tenth (M1-T48).
		$this->assertContains( 'links', array_column( $data['template']['sections'], 'key' ) );
	}

	/**
	 * No brief yet: the 404 tells the Brief panel which template a new brief follows and
	 * whether to offer Add brief (SCR-BRF-04).
	 *
	 * @covers TC-BRF-002e
	 * @covers TC-BRF-002f
	 */
	public function test_no_brief_carries_the_template(): void {
		$this->sign_in( 'editor' );
		$task = $this->make_task( array( 'create_post' => false ) );

		$response = $this->call( 'GET', '/tasks/' . $task . '/brief' );
		$data     = $response->get_data();

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'eorb_no_brief', $data['code'] );
		$this->assertSame( 'standard', $data['data']['template']['key'] );
		$this->assertSame( 'objective', $data['data']['template']['sections'][0]['key'] );
		$this->assertTrue( $data['data']['can_edit'] );

		// Someone who can view the task but not edit it gets no Add brief.
		$deny = static fn( $caps, $cap ) => 'eorb_edit_task' === $cap ? array( 'do_not_allow' ) : $caps;
		add_filter( 'map_meta_cap', $deny, 20, 2 );
		$this->assertTrue( current_user_can( 'eorb_view_task', $task ) );
		$this->assertFalse( current_user_can( 'eorb_edit_task', $task ) );
		$this->assertFalse( $this->call( 'GET', '/tasks/' . $task . '/brief' )->get_data()['data']['can_edit'] );
		remove_filter( 'map_meta_cap', $deny, 20 );

		// Comments about the brief are task comments tagged `brief` (EO-BRF-007 AC3).
		$this->sign_in( 'editor' );
		$this->assertSame(
			201,
			$this->call(
				'POST',
				'/tasks/' . $task . '/comments',
				array(
					'body' => 'About the objective',
					'tag'  => 'brief',
				)
			)->get_status()
		);
		$this->assertSame( 201, $this->call( 'POST', '/tasks/' . $task . '/comments', array( 'body' => 'About the draft' ) )->get_status() );
		$tagged = $this->call( 'GET', '/tasks/' . $task . '/comments', array( 'tag' => 'brief' ) )->get_data();
		$this->assertCount( 1, $tagged );
		$this->assertSame( 'brief', $tagged[0]['tag'] );
		$this->assertCount( 2, $this->call( 'GET', '/tasks/' . $task . '/comments' )->get_data() );
	}

	/**
	 * Answers to a section removed from the template stay, under "Other".
	 *
	 * @covers TC-BRF-003d
	 */
	public function test_removed_section_moves_to_other(): void {
		list( $task ) = $this->task_with_brief(
			array(
				'objective' => 'Why',
				'audience'  => 'Developers',
			)
		);
		update_option(
			BriefTemplates::OPTION,
			array(
				array(
					'key'        => 'short',
					'name'       => 'Short brief',
					'post_types' => array( 'post' ),
					'sections'   => array(
						array(
							'key'      => 'objective',
							'label'    => 'Objective',
							'required' => true,
						),
					),
				),
			)
		);
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test set-up.
		$wpdb->update( $wpdb->prefix . 'eorb_briefs', array( 'template_key' => 'short' ), array( 'task_id' => $task ) );
		Plugin::instance()->container()->get( BriefRepository::class )->forget();

		$data = $this->call( 'GET', '/tasks/' . $task . '/brief' )->get_data();

		$this->assertSame( 'short', $data['template']['key'] );
		$this->assertSame( array( 'objective' => 'Why' ), (array) $data['sections'] );
		$this->assertSame( array( 'audience' => 'Developers' ), (array) $data['other_sections'] );
	}

	/**
	 * Edits are logged with the changed sections and their previous values.
	 *
	 * @covers TC-BRF-007
	 */
	public function test_edit_is_logged_with_previous_values(): void {
		list( $task ) = $this->task_with_brief(
			array(
				'objective' => 'Why',
				'audience'  => 'Developers',
			)
		);

		$response = $this->put(
			$task,
			array(
				'sections' => array(
					'audience'     => 'Site owners',
					'key_messages' => 'It is faster',
				),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 2, $response->get_data()['version'] );

		$entries = $this->entries( $task, 'brief.updated' );
		$this->assertCount( 1, $entries );
		$this->assertSame( get_current_user_id(), (int) $entries[0]['actor_id'] );
		$this->assertSame(
			array(
				'audience'     => 'Developers',
				'key_messages' => '',
			),
			json_decode( (string) $entries[0]['before_value'], true )
		);
		$this->assertSame( array( 'audience', 'key_messages' ), json_decode( (string) $entries[0]['meta'], true )['changed_sections'] );

		// Saving the same values again is not a new version.
		$again = $this->put( $task, array( 'sections' => array( 'audience' => 'Site owners' ) ) );
		$this->assertSame( 2, $again->get_data()['version'] );
		$this->assertCount( 1, $this->entries( $task, 'brief.updated' ) );
	}

	/**
	 * Brief history follows the task's history rule.
	 *
	 * @covers TC-BRF-007b
	 */
	public function test_brief_history_access(): void {
		list( $task, $maya ) = $this->task_with_brief();
		$brief               = Plugin::instance()->container()->get( BriefRepository::class )->find_by_task( $task );
		$this->assertNotNull( $brief );
		$access = Plugin::instance()->container()->get( ActivityAccess::class );

		$this->assertTrue( $access->check( $maya, 'brief', $brief->id ) );
		$carla = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$this->assertFalse( $access->check( $carla, 'brief', $brief->id ) );
		$this->assertNull( $access->check( $maya, 'brief', $brief->id + 1000 ) );
	}

	/**
	 * "Updated since you started": only for edits after drafting started, until opened.
	 *
	 * @covers TC-BRF-007c
	 * @covers TC-BRF-007d
	 */
	public function test_updated_since_start(): void {
		list( $task ) = $this->task_with_brief();
		$this->put( $task, array( 'sections' => array( 'audience' => 'Developers' ) ) ); // Version 2, before drafting.

		$this->assertFalse( $this->call( 'GET', '/tasks/' . $task . '/brief' )->get_data()['updated_since_start'] );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- drafting starts (M1-T49 writes this).
		$wpdb->update( $wpdb->prefix . 'eorb_tasks', array( 'brief_version_at_draft' => 2 ), array( 'id' => $task ) );
		$this->assertFalse( $this->call( 'GET', '/tasks/' . $task . '/brief' )->get_data()['updated_since_start'] );

		$this->put( $task, array( 'sections' => array( 'audience' => 'Site owners' ) ) ); // Version 3.
		// Maya saved it, so it isn't news to her.
		$this->assertFalse( $this->call( 'GET', '/tasks/' . $task . '/brief' )->get_data()['updated_since_start'] );

		// Daniel, the writer, sees the notice until he opens the brief.
		$daniel = $this->sign_in( 'author' );
		$this->repository()->update( $task, array( 'assignee_id' => $daniel ) );
		$this->repository()->forget();
		$this->assertTrue( $this->call( 'GET', '/tasks/' . $task . '/brief' )->get_data()['updated_since_start'] );

		$seen = $this->call( 'POST', '/tasks/' . $task . '/brief/seen' );
		$this->assertSame( array( 'seen_version' => 3 ), $seen->get_data() );
		$data = $this->call( 'GET', '/tasks/' . $task . '/brief' )->get_data();
		$this->assertFalse( $data['updated_since_start'] );
		$this->assertSame( 3, $data['seen_version'] );
	}

	/**
	 * Only the author or `eorb_edit_all_tasks` deletes; the full contents are logged.
	 *
	 * @covers TC-BRF-007f
	 */
	public function test_delete(): void {
		list( $task, $maya ) = $this->task_with_brief(
			array(
				'objective' => 'Why',
				'notes'     => 'Keep it short',
			)
		);

		$daniel = $this->sign_in( 'author' );
		$this->repository()->update( $task, array( 'assignee_id' => $daniel ) );
		$this->repository()->forget();
		$this->assertSame( 403, $this->call( 'DELETE', '/tasks/' . $task . '/brief' )->get_status() );

		wp_set_current_user( $maya );
		$response = $this->call( 'DELETE', '/tasks/' . $task . '/brief' );
		$this->assertSame( array( 'deleted' => true ), $response->get_data() );

		$entries = $this->entries( $task, 'brief.deleted' );
		$this->assertCount( 1, $entries );
		$before = json_decode( (string) $entries[0]['before_value'], true );
		$this->assertSame( 'Keep it short', $before['sections']['notes'] );

		$this->repository()->forget();
		$this->assertFalse( $this->repository()->get( $task )?->has_brief );
		$this->assertSame( 'eorb_no_brief', $this->call( 'GET', '/tasks/' . $task . '/brief' )->get_data()['code'] );
	}

	/**
	 * No brief content for people who can't read the task.
	 *
	 * @covers TC-BRF-007g
	 */
	public function test_brief_is_private(): void {
		list( $task ) = $this->task_with_brief();

		$this->sign_in( 'contributor' );
		$this->assertSame( 404, $this->call( 'GET', '/tasks/' . $task . '/brief' )->get_status() );
		$list = $this->call( 'GET', '/tasks' )->get_data();
		foreach ( (array) $list as $item ) {
			$this->assertNotSame( $task, $item['id'] );
		}
		$this->assertStringNotContainsString( 'Explain the new pricing tiers', (string) wp_json_encode( $list ) );
	}
}
