<?php
/**
 * Editor content routes and the sync to core blocks (M1-T78, M1-T85).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Modules\Workflows\Editor\Content;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;
use EditorialOrbit\Modules\Workflows\Editor\ContentSync;
use EditorialOrbit\Plugin;
use RuntimeException;

/**
 * `GET|PUT /tasks/{id}/content`: load, save with `expected_version`, schema validation, the sync
 * to `post_content` in the same request and the approval reset (R18).
 *
 * @covers TC-WF-024e
 * @covers TC-WF-024h
 * @covers TC-WF-025d
 * @covers TC-WF-028
 * @covers TC-WF-028c
 * @covers TC-WF-028d
 */
final class ContentControllerTest extends WorkflowsTestCase {

	public function tear_down(): void {
		remove_all_filters( 'eorb_content_to_blocks' );
		remove_all_actions( 'eorb_content_sync_failed' );
		remove_all_actions( 'eorb_content_saved' );
		parent::tear_down();
	}

	public function test_task_gets_empty_content_on_create(): void {
		$this->sign_in( 'editor' );
		$id = $this->make_task();

		$response = $this->call( 'GET', '/tasks/' . $id . '/content' );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 1, $data['version'] );
		$this->assertSame( 'doc', $data['doc']['type'] );
		$this->assertSame( 'Q4 pricing explainer', $data['title'] );
		$this->assertSame( '', $data['excerpt'] );
		$this->assertSame( 'pending', $data['sync_state'] );
		$this->assertTrue( $data['can_edit'] );
		$this->assertNull( $data['detached'] );
		$this->assertNull( $data['featured_image'] );
	}

	public function test_save_writes_content_and_syncs_title_excerpt_and_blocks(): void {
		$this->sign_in( 'editor' );
		$id = $this->make_task();

		$response = $this->call(
			'PUT',
			'/tasks/' . $id . '/content',
			array(
				'doc'              => self::fixture( 'list' ),
				'title'            => 'Pricing, explained',
				'excerpt'          => 'Why we changed our prices.',
				'seo'              => array(
					'title'       => 'Pricing explained',
					'description' => 'All about pricing.',
					'canonical'   => 'https://example.com/pricing',
				),
				'expected_version' => 1,
			)
		);

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertSame( 2, $data['version'] );
		$this->assertSame( 'ok', $data['sync_state'] );
		$this->assertSame( array(), $data['warnings'] );
		$this->assertSame( 64, strlen( $data['content_hash'] ) );

		$post = get_post( (int) $this->task( $id )->post_id );
		$this->assertNotNull( $post );
		$this->assertSame( self::golden( 'list' ), $post->post_content );
		$this->assertSame( 'Pricing, explained', $post->post_title );
		$this->assertSame( 'Why we changed our prices.', $post->post_excerpt );
		$this->assertSame( 'Pricing, explained', $this->task( $id )->title );
		$this->assertSame( '1', get_post_meta( $post->ID, ContentSync::MANAGED_META, true ) );

		$names = array_values( array_filter( array_column( parse_blocks( $post->post_content ), 'blockName' ) ) );
		$this->assertSame( array( 'core/list', 'core/list', 'core/list' ), $names );

		$get = $this->call( 'GET', '/tasks/' . $id . '/content' )->get_data();
		$this->assertSame( 2, $get['version'] );
		$this->assertSame( 'Why we changed our prices.', $get['excerpt'] );
		$this->assertSame( 'Pricing explained', $get['seo']->title );
		$this->assertSame( 'https://example.com/pricing', $get['seo']->canonical );
		$this->assertSame( 'bulletList', $get['doc']['content'][0]['type'] );
		$this->assertGreaterThan( 0, $get['word_count'] );
		$this->assertNotNull( $get['synced_at'] );
	}

	public function test_every_fixture_syncs_to_valid_blocks(): void {
		$admin = $this->sign_in( 'administrator' );
		if ( is_multisite() ) {
			grant_super_admin( $admin ); // Site admins have no `unfiltered_html` on a network.
			kses_init(); // The filters were set when the user signed in.
		}
		$id      = $this->make_task();
		$version = 1;

		foreach ( array( 'paragraph', 'heading', 'list', 'image', 'quote', 'table', 'embed', 'separator-code-html' ) as $name ) {
			$response = $this->call(
				'PUT',
				'/tasks/' . $id . '/content',
				array(
					'doc'              => self::fixture( $name ),
					'expected_version' => $version,
				)
			);
			$this->assertSame( 200, $response->get_status(), $name . ': ' . (string) wp_json_encode( $response->get_data() ) );
			$version = $response->get_data()['version'];

			$post = get_post( (int) $this->task( $id )->post_id );
			$this->assertNotNull( $post );
			$this->assertSame( self::golden( $name ), $post->post_content, $name );

			foreach ( parse_blocks( $post->post_content ) as $block ) {
				if ( null === $block['blockName'] ) {
					$this->assertSame( '', trim( $block['innerHTML'] ), $name . ': only whitespace between blocks' );
					continue;
				}
				$this->assertStringStartsWith( 'core/', $block['blockName'], $name );
				$this->assertNotNull( \WP_Block_Type_Registry::get_instance()->get_registered( $block['blockName'] ), $block['blockName'] );
			}
		}
	}

	public function test_comment_and_suggestion_markup_never_reaches_the_post(): void {
		$this->sign_in( 'editor' );
		$id = $this->make_task();

		$this->save( $id, self::fixture( 'editor-marks' ), 1 );

		$content = (string) get_post_field( 'post_content', (int) $this->task( $id )->post_id );
		$this->assertStringNotContainsString( 'c_1', $content );
		$this->assertStringNotContainsString( 'eoComment', $content );
		$this->assertStringNotContainsString( 'inserted', $content );
		$this->assertSame( 2, $this->content( $id )->open_suggestions );
	}

	public function test_stale_expected_version_is_a_conflict_and_keeps_the_first_save(): void {
		$this->sign_in( 'editor' );
		$id = $this->make_task();
		$this->save( $id, self::fixture( 'heading' ), 1 );

		$response = $this->call(
			'PUT',
			'/tasks/' . $id . '/content',
			array(
				'doc'              => self::fixture( 'paragraph' ),
				'expected_version' => 1,
			)
		);

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'eorb_conflict', $response->get_data()['code'] );
		$this->assertSame( 2, $response->get_data()['data']['version'] );
		$this->assertSame( 'heading', $this->content( $id )->doc['content'][0]['type'] );
		$this->assertSame( self::golden( 'heading' ), get_post_field( 'post_content', (int) $this->task( $id )->post_id ) );
	}

	public function test_invalid_and_oversized_docs_are_refused(): void {
		$this->sign_in( 'editor' );
		$id = $this->make_task();

		$unknown = $this->call(
			'PUT',
			'/tasks/' . $id . '/content',
			array(
				'doc'              => array(
					'type'    => 'doc',
					'content' => array( array( 'type' => 'callout' ) ),
				),
				'expected_version' => 1,
			)
		);
		$this->assertSame( 400, $unknown->get_status() );
		$this->assertSame( 'eorb_invalid_doc', $unknown->get_data()['code'] );

		$big = $this->call(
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
									'text' => str_repeat( 'word ', 440000 ),
								),
							),
						),
					),
				),
				'expected_version' => 1,
			)
		);
		$this->assertSame( 400, $big->get_status() );
		$this->assertSame( 'too_large', $big->get_data()['data']['reason'] );

		$no_version = $this->call( 'PUT', '/tasks/' . $id . '/content', array( 'doc' => self::fixture( 'heading' ) ) );
		$this->assertSame( 400, $no_version->get_status() );
		$this->assertSame( 'rest_invalid_param', $no_version->get_data()['code'] );

		$this->assertSame( 1, $this->content( $id )->version );
	}

	public function test_viewer_without_edit_rights_reads_only(): void {
		$this->sign_in( 'editor' );
		$contributor = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$id          = $this->make_task( array( 'assignee_id' => $contributor ) );

		wp_set_current_user( $contributor );
		$get = $this->call( 'GET', '/tasks/' . $id . '/content' );
		$this->assertSame( 200, $get->get_status() );
		$this->assertFalse( $get->get_data()['can_edit'] );

		$put = $this->call(
			'PUT',
			'/tasks/' . $id . '/content',
			array(
				'doc'              => self::fixture( 'heading' ),
				'expected_version' => 1,
			)
		);
		$this->assertSame( 403, $put->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertSame( 404, $this->call( 'GET', '/tasks/' . $id . '/content' )->get_status() );
	}

	public function test_same_content_twice_writes_identical_bytes_and_no_revision(): void {
		$this->sign_in( 'editor' );
		$id      = $this->make_task();
		$post_id = (int) $this->task( $id )->post_id;

		$this->save( $id, self::fixture( 'table' ), 1 );
		$first     = get_post_field( 'post_content', $post_id );
		$revisions = count( wp_get_post_revisions( $post_id ) );

		$this->save( $id, self::fixture( 'table' ), 2 );

		$this->assertSame( $first, get_post_field( 'post_content', $post_id ) );
		$this->assertCount( $revisions, wp_get_post_revisions( $post_id ) );
		$this->assertSame( 3, $this->content( $id )->version );
	}

	public function test_failed_conversion_leaves_the_post_unchanged(): void {
		$this->sign_in( 'editor' );
		$id      = $this->make_task();
		$post_id = (int) $this->task( $id )->post_id;
		$this->save( $id, self::fixture( 'heading' ), 1 );

		$failed = 0;
		add_action(
			'eorb_content_sync_failed',
			static function () use ( &$failed ): void {
				++$failed;
			}
		);
		add_filter(
			'eorb_content_to_blocks',
			static function (): string {
				throw new RuntimeException( 'Converter broke.' );
			}
		);

		$response = $this->call(
			'PUT',
			'/tasks/' . $id . '/content',
			array(
				'doc'              => self::fixture( 'paragraph' ),
				'expected_version' => 2,
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'error', $response->get_data()['sync_state'] );
		$this->assertSame( 1, $failed );
		$this->assertSame( self::golden( 'heading' ), get_post_field( 'post_content', $post_id ) );
		$content = $this->content( $id );
		$this->assertSame( Content::SYNC_ERROR, $content->sync_state );
		$this->assertSame( 'Converter broke.', $content->sync_error );
		$this->assertSame( 'paragraph', $content->doc['content'][0]['type'], 'The content itself is saved.' );
		$this->assertContains( 'content.sync_failed', $this->actions( $id ) );
		$this->assertSame( 'error', $this->call( 'GET', '/tasks/' . $id . '/content' )->get_data()['sync_state'] );
	}

	public function test_detached_post_refuses_saves(): void {
		$this->sign_in( 'editor' );
		$id = $this->make_task();
		Plugin::instance()->container()->get( ContentRepository::class )->update(
			$this->content( $id )->id,
			array(
				'detached_at'   => '2026-12-01 10:00:00',
				'detached_by'   => get_current_user_id(),
				'detach_reason' => 'Needs a page builder.',
			)
		);

		$response = $this->call(
			'PUT',
			'/tasks/' . $id . '/content',
			array(
				'doc'              => self::fixture( 'heading' ),
				'expected_version' => 1,
			)
		);

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'eorb_detached', $response->get_data()['code'] );
		$this->assertSame( 'Needs a page builder.', $this->call( 'GET', '/tasks/' . $id . '/content' )->get_data()['detached']['reason'] );
	}

	public function test_saved_action_fires_with_the_new_version(): void {
		$this->sign_in( 'editor' );
		$id   = $this->make_task();
		$seen = array();
		add_action(
			'eorb_content_saved',
			static function ( $content, $version, $user_id ) use ( &$seen ): void {
				$seen[] = array( $content instanceof Content, $version, $user_id );
			},
			10,
			3
		);

		$this->save( $id, self::fixture( 'heading' ), 1 );

		$this->assertSame( array( array( true, 2, get_current_user_id() ) ), $seen );
	}

	public function test_editing_approved_content_resets_the_approval_and_unchanged_does_not(): void {
		$this->sign_in( 'editor' );
		$id = $this->make_task();
		$this->save( $id, self::fixture( 'heading' ), 1 );
		$this->approve( $id );
		$this->assertSame( 'approved', $this->task( $id )->status );

		$this->save( $id, self::fixture( 'heading' ), 2 );
		$this->assertSame( 'approved', $this->task( $id )->status, 'Saving the same content keeps the approval.' );

		$this->save( $id, self::fixture( 'paragraph' ), 3 );
		$this->assertSame( 'in-review', $this->task( $id )->status );
		$this->assertContains( 'approval.reset', $this->actions( $id ) );
	}

	public function test_task_include_content_summary(): void {
		$this->sign_in( 'editor' );
		$id = $this->make_task();
		$this->save( $id, self::fixture( 'paragraph' ), 1 );

		$data = $this->call( 'GET', '/tasks/' . $id, array( 'include' => array( 'content' ) ) )->get_data();

		$this->assertSame( 'ok', $data['content']['sync_state'] );
		$this->assertGreaterThan( 0, $data['content']['word_count'] );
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

	/**
	 * The stored content of a task.
	 *
	 * @param int $id Task.
	 */
	private function content( int $id ): Content {
		$content = Plugin::instance()->container()->get( ContentRepository::class )->find_by_task( $id );
		$this->assertNotNull( $content );

		return $content;
	}

	/**
	 * A fixture doc.
	 *
	 * @param string $name Fixture name.
	 * @return array<string, mixed>
	 */
	public static function fixture( string $name ): array {
		$doc = json_decode( (string) file_get_contents( dirname( __DIR__, 4 ) . '/fixtures/content/' . $name . '.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local fixture.

		return is_array( $doc ) ? $doc : array();
	}

	/**
	 * A fixture's expected markup.
	 *
	 * @param string $name Fixture name.
	 */
	private static function golden( string $name ): string {
		return (string) file_get_contents( dirname( __DIR__, 4 ) . '/fixtures/content/' . $name . '.html' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local fixture.
	}
}
