<?php
/**
 * The task's featured image back end (M1-T132, R66, EO-WF-039).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Modules\Workflows\Checklist\ChecklistService;
use EditorialOrbit\Modules\Workflows\Editor\FeaturedImage\FeaturedImageSync;
use EditorialOrbit\Plugin;

/**
 * `PUT|DELETE /tasks/{id}/featured-image`, `featured_image` in `GET /tasks/{id}/content`, the
 * sync to `_thumbnail_id` and `_eorb_featured_image`, the alt text and caption on the post's
 * thumbnail, the Free approval-check warning and the approval reset (R18, R68b).
 *
 * @covers TC-WF-039
 * @covers TC-WF-039d
 * @covers TC-WF-039f
 * @covers TC-WF-039g
 * @covers TC-WF-039h
 * @covers TC-WF-039j
 */
final class FeaturedImageTest extends WorkflowsTestCase {

	public function tear_down(): void {
		remove_all_filters( 'eorb_featured_image_allowed' );
		remove_all_actions( 'eorb_featured_image_set' );
		remove_all_actions( 'eorb_featured_image_removed' );
		unset( $GLOBALS['post'] );
		parent::tear_down();
	}

	/**
	 * An image in the Library.
	 *
	 * @param string $file File name.
	 * @param string $mime MIME type.
	 * @param string $alt  Its own alt text.
	 */
	private function image( string $file = 'lumen-onboarding-dashboard.png', string $mime = 'image/png', string $alt = '' ): int {
		$id = self::factory()->attachment->create_object(
			$file,
			0,
			array(
				'post_mime_type' => $mime,
				'post_title'     => $file,
			)
		);
		wp_update_attachment_metadata(
			$id,
			array(
				'width'  => 1600,
				'height' => 900,
				'file'   => $file,
			)
		);
		if ( '' !== $alt ) {
			update_post_meta( $id, '_wp_attachment_image_alt', $alt );
		}

		return $id;
	}

	/**
	 * Activity entries of one action, oldest first: `{before, after, meta}`.
	 *
	 * @param string $action Action.
	 * @return list<array<string, mixed>>
	 */
	private function entries( string $action ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT before_value, after_value, meta FROM %i WHERE action = %s ORDER BY id', $wpdb->prefix . 'eorb_activity', $action ), ARRAY_A );

		return array_map(
			static fn( array $row ): array => array(
				'before' => json_decode( (string) $row['before_value'], true ),
				'after'  => json_decode( (string) $row['after_value'], true ),
				'meta'   => json_decode( (string) $row['meta'], true ),
			),
			(array) $rows
		);
	}

	/**
	 * The task's post.
	 *
	 * @param int $task_id Task.
	 */
	private function post_of( int $task_id ): int {
		$post_id = (int) $this->task( $task_id )->post_id;
		$this->assertGreaterThan( 0, $post_id );

		return $post_id;
	}

	public function test_set_from_the_library_shows_in_the_content_and_reaches_the_post(): void {
		$this->sign_in( 'editor' );
		$id    = $this->make_task( array( 'title' => 'How Lumen cut onboarding time by 40%' ) );
		$image = $this->image( 'lumen-onboarding-dashboard.png', 'image/png', 'Lumen onboarding dashboard' );

		$this->assertNull( $this->call( 'GET', '/tasks/' . $id . '/content' )->get_data()['featured_image'] );

		$put = $this->call(
			'PUT',
			'/tasks/' . $id . '/featured-image',
			array(
				'attachment_id' => $image,
				'alt'           => 'Lumen onboarding dashboard',
				'source'        => 'library',
			)
		);
		$this->assertSame( 200, $put->get_status(), (string) wp_json_encode( $put->get_data() ) );
		$data = $put->get_data();
		$this->assertSame( $image, $data['attachment_id'] );
		$this->assertSame( 'library', $data['source'] );
		$this->assertSame( 'lumen-onboarding-dashboard.png', $data['file'] );
		$this->assertSame( 1600, $data['width'] );
		$this->assertSame( 900, $data['height'] );
		$this->assertSame( 'image/png', $data['mime'] );
		$this->assertFalse( $data['needs_alt'] );
		$this->assertFalse( $data['imported'] );
		$this->assertSame( get_current_user_id(), $data['set_by']['id'] );
		$this->assertNotNull( $data['set_at'] );

		$content = $this->call( 'GET', '/tasks/' . $id . '/content' )->get_data();
		$this->assertSame( $image, $content['featured_image']['attachment_id'] );
		$this->assertSame( 'library', $content['featured_image']['source'] );
		$this->assertSame( 1, $content['version'], 'Setting the image never changes the content version.' );

		$this->assertSame( $image, (int) get_post_thumbnail_id( $this->post_of( $id ) ) );
		$this->assertContains( 'featured_image.set', $this->actions( $id ) );
		$this->assertSame( 'library', $this->entries( 'featured_image.set' )[0]['meta']['source'] );
	}

	public function test_refusals_keep_the_saved_image(): void {
		$this->sign_in( 'editor' );
		$id    = $this->make_task();
		$image = $this->image();
		$pdf   = self::factory()->attachment->create_object( 'price-list.pdf', 0, array( 'post_mime_type' => 'application/pdf' ) );
		$path  = '/tasks/' . $id . '/featured-image';

		$this->assertSame(
			200,
			$this->call(
				'PUT',
				$path,
				array(
					'attachment_id' => $image,
					'alt'           => 'A dashboard',
				)
			)->get_status()
		);

		$empty = $this->call(
			'PUT',
			$path,
			array(
				'attachment_id' => $image,
				'alt'           => '   ',
			)
		);
		$this->assertSame( 400, $empty->get_status() );
		$this->assertSame( 'eorb_featured_alt_required', $empty->get_data()['code'] );

		$long = $this->call(
			'PUT',
			$path,
			array(
				'attachment_id' => $image,
				'alt'           => str_repeat( 'a', 251 ),
			)
		);
		$this->assertSame( 400, $long->get_status() );
		$this->assertSame( 'eorb_featured_alt_too_long', $long->get_data()['code'] );

		$not_image = $this->call(
			'PUT',
			$path,
			array(
				'attachment_id' => $pdf,
				'alt'           => 'A price list',
			)
		);
		$this->assertSame( 415, $not_image->get_status() );
		$this->assertSame( 'eorb_not_an_image', $not_image->get_data()['code'] );

		$missing = $this->call(
			'PUT',
			$path,
			array(
				'attachment_id' => 999999,
				'alt'           => 'Nothing',
			)
		);
		$this->assertSame( 404, $missing->get_status() );
		$this->assertSame( 'eorb_attachment_not_found', $missing->get_data()['code'] );

		add_filter( 'eorb_featured_image_allowed', '__return_false' );
		$refused = $this->call(
			'PUT',
			$path,
			array(
				'attachment_id' => $image,
				'alt'           => 'Another text',
			)
		);
		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame( 'eorb_featured_image_not_allowed', $refused->get_data()['code'] );

		$saved = $this->call( 'GET', '/tasks/' . $id . '/content' )->get_data()['featured_image'];
		$this->assertSame( 'A dashboard', $saved['alt'] );
		$this->assertSame( array( 'featured_image.set' ), array_values( array_filter( $this->actions( $id ), static fn( string $a ): bool => str_starts_with( $a, 'featured_image.' ) ) ) );
	}

	public function test_permissions_come_before_the_body(): void {
		$this->sign_in( 'editor' );
		$contributor = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$id          = $this->make_task( array( 'assignee_id' => $contributor ) );
		$path        = '/tasks/' . $id . '/featured-image';

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'PUT', $path, array() )->get_status() );
		$this->assertSame( 401, $this->call( 'DELETE', $path )->get_status() );

		wp_set_current_user( $contributor );
		$this->assertSame( 403, $this->call( 'PUT', $path, array() )->get_status() );
		$this->assertSame( 403, $this->call( 'DELETE', $path )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertSame( 404, $this->call( 'PUT', $path, array() )->get_status() );
	}

	public function test_alt_and_caption_reach_the_post_and_the_library_when_it_has_none(): void {
		$this->sign_in( 'editor' );
		$id      = $this->make_task();
		$post_id = $this->post_of( $id );
		$image   = $this->image( 'checklist-step-4.png' );
		// WordPress 7.2's kses drops a script's text too; earlier versions keep "bad()".
		$caption = 'From <a href="https://example.com/guide">the guide</a>' . wp_kses_post( '<script>bad()</script>' );

		$put = $this->call(
			'PUT',
			'/tasks/' . $id . '/featured-image',
			array(
				'attachment_id'      => $image,
				'alt'                => 'Step four of the checklist',
				'caption'            => 'From <a href="https://example.com/guide" onclick="x()">the guide</a><script>bad()</script>',
				'source'             => 'upload',
				'save_to_attachment' => true,
			)
		);
		$this->assertSame( 200, $put->get_status(), (string) wp_json_encode( $put->get_data() ) );
		$this->assertSame( $caption, $put->get_data()['caption'] );
		$this->assertSame( get_current_user_id(), $put->get_data()['uploaded_by']['id'] );

		// A full content save keeps it there too.
		$this->assertSame( 200, $this->call( 'POST', '/tasks/' . $id . '/content/sync' )->get_status() );

		$this->assertSame( $image, (int) get_post_thumbnail_id( $post_id ) );
		$this->assertSame(
			array(
				'alt'     => 'Step four of the checklist',
				'caption' => $caption,
				'task_id' => $id,
			),
			FeaturedImageSync::texts_for( $post_id )
		);
		$this->assertSame( 'Step four of the checklist', get_post_meta( $image, '_wp_attachment_image_alt', true ) );
		$this->assertSame( $caption, get_post_field( 'post_excerpt', $image ) );
		$this->assertStringContainsString( 'alt="Step four of the checklist"', get_the_post_thumbnail( $post_id ) );

		$delete = $this->call( 'DELETE', '/tasks/' . $id . '/featured-image' );
		$this->assertSame( 200, $delete->get_status() );
		$this->assertNull( $delete->get_data()['featured_image'] );
		$this->assertSame( 0, (int) get_post_thumbnail_id( $post_id ) );
		$this->assertNull( FeaturedImageSync::texts_for( $post_id ) );
		$this->assertInstanceOf( \WP_Post::class, get_post( $image ), 'The image stays in the Library.' );
		$this->assertNull( $this->call( 'GET', '/tasks/' . $id . '/content' )->get_data()['featured_image'] );
	}

	public function test_own_alt_of_the_library_image_is_kept_for_other_posts(): void {
		$this->sign_in( 'editor' );
		$id      = $this->make_task();
		$post_id = $this->post_of( $id );
		$image   = $this->image( 'lumen-onboarding-dashboard.png', 'image/png', 'Old dashboard' );
		wp_update_post(
			array(
				'ID'           => $image,
				'post_excerpt' => 'Library caption',
			)
		);
		$other = self::factory()->post->create();
		set_post_thumbnail( $other, $image );

		$this->call(
			'PUT',
			'/tasks/' . $id . '/featured-image',
			array(
				'attachment_id'      => $image,
				'alt'                => 'New onboarding dashboard',
				'caption'            => 'Our new dashboard',
				'save_to_attachment' => true, // Ignored: the image has its own.
			)
		);

		$this->assertSame( 'Old dashboard', get_post_meta( $image, '_wp_attachment_image_alt', true ) );
		$this->assertSame( 'Library caption', get_post_field( 'post_excerpt', $image ) );
		$this->assertStringContainsString( 'alt="New onboarding dashboard"', get_the_post_thumbnail( $post_id ) );
		$this->assertStringContainsString( 'alt="Old dashboard"', get_the_post_thumbnail( $other ) );

		$GLOBALS['post'] = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the Loop's post.
		$this->assertSame( 'Our new dashboard', get_the_post_thumbnail_caption( $post_id ) );
		$GLOBALS['post'] = get_post( $other ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the Loop's post.
		$this->assertSame( 'Library caption', get_the_post_thumbnail_caption( $other ) );
	}

	public function test_an_imported_thumbnail_without_alt_text_needs_it_and_free_warns(): void {
		$this->sign_in( 'editor' );
		$id      = $this->make_task();
		$post_id = $this->post_of( $id );
		$image   = $this->image( 'team-templates.jpg', 'image/jpeg' );
		set_post_thumbnail( $post_id, $image ); // Set by another plugin, before R66.

		$featured = $this->call( 'GET', '/tasks/' . $id . '/content' )->get_data()['featured_image'];
		$this->assertSame( $image, $featured['attachment_id'] );
		$this->assertSame( 'import', $featured['source'] );
		$this->assertTrue( $featured['imported'] );
		$this->assertTrue( $featured['needs_alt'] );

		$checklist = Plugin::instance()->container()->get( ChecklistService::class );
		$results   = $checklist->check( $this->task( $id ) );
		$this->assertSame( array( 'featured_image_alt' ), array_column( $results, 'rule' ) );
		$this->assertSame( 'Featured image has no alt text', $results[0]['label'] );
		$this->assertSame( 'advisory', $results[0]['mode'] );
		$this->assertSame( 'details', $results[0]['fix'] );
		$this->assertSame( array(), $checklist->check( $this->task( $id ), 'before_publish' ) );

		// Free: a warning only, approval goes through.
		$this->approve( $id );
		$this->assertSame( 'approved', $this->task( $id )->status );

		// Adding the alt text takes the image onto the task; the warning goes.
		$this->sign_in( 'editor' );
		$put = $this->call(
			'PUT',
			'/tasks/' . $id . '/featured-image',
			array(
				'attachment_id' => $image,
				'alt'           => 'Two people sharing a template',
			)
		);
		$this->assertSame( 200, $put->get_status() );
		$this->assertFalse( $put->get_data()['imported'] );
		$this->assertSame( array(), $checklist->check( $this->task( $id ) ) );
		$this->assertSame( 'in-review', $this->task( $id )->status, 'New alt text on an approved task resets the approval (R68b).' );
		$this->assertContains( 'featured_image.alt_changed', $this->actions( $id ) );
	}

	public function test_remove_and_undo_put_the_same_image_back(): void {
		$this->sign_in( 'editor' );
		$id      = $this->make_task();
		$post_id = $this->post_of( $id );
		$image   = $this->image();
		$path    = '/tasks/' . $id . '/featured-image';
		$events  = array();
		add_action(
			'eorb_featured_image_removed',
			static function ( $task, $none, $previous ) use ( &$events ): void {
				$events[] = array( 'removed', $task->id, $none, $previous->attachment_id );
			},
			10,
			3
		);
		add_action(
			'eorb_featured_image_set',
			static function ( $task, $set ) use ( &$events ): void {
				$events[] = array( 'set', $task->id, $set->attachment_id, $set->alt );
			},
			10,
			2
		);

		$this->call(
			'PUT',
			$path,
			array(
				'attachment_id' => $image,
				'alt'           => 'A dashboard',
				'caption'       => 'The dashboard',
			)
		);
		$delete = $this->call( 'DELETE', $path );
		$this->assertSame( 200, $delete->get_status() );
		$token = $delete->get_data()['undo_token'];
		$this->assertIsString( $token );
		$this->assertNotNull( $delete->get_data()['undo_expires_at'] );
		$this->assertSame( 0, (int) get_post_thumbnail_id( $post_id ) );
		$this->assertSame( $image, $this->entries( 'featured_image.removed' )[0]['before']['attachment_id'] );

		$this->assertSame(
			array(
				array( 'set', $id, $image, 'A dashboard' ),
				array( 'removed', $id, null, $image ),
			),
			$events
		);

		// Someone else can't use the token.
		$this->sign_in( 'editor' );
		$this->assertSame( 410, $this->call( 'PUT', $path, array( 'undo_token' => $token ) )->get_status() );

		// Removing when there is nothing to remove is not an error.
		$this->call( 'DELETE', $path );
		$this->assertNull( $this->call( 'DELETE', $path )->get_data()['undo_token'] );
	}

	public function test_undo_restores_image_alt_and_caption_once(): void {
		$editor = $this->sign_in( 'editor' );
		$id     = $this->make_task();
		$image  = $this->image();
		$path   = '/tasks/' . $id . '/featured-image';

		$this->call(
			'PUT',
			$path,
			array(
				'attachment_id' => $image,
				'alt'           => 'A dashboard',
				'caption'       => 'The dashboard',
				'source'        => 'upload',
			)
		);
		$token = $this->call( 'DELETE', $path )->get_data()['undo_token'];

		wp_set_current_user( $editor );
		$undo = $this->call( 'PUT', $path, array( 'undo_token' => $token ) );
		$this->assertSame( 200, $undo->get_status(), (string) wp_json_encode( $undo->get_data() ) );
		$this->assertSame( $image, $undo->get_data()['attachment_id'] );
		$this->assertSame( 'A dashboard', $undo->get_data()['alt'] );
		$this->assertSame( 'The dashboard', $undo->get_data()['caption'] );
		$this->assertSame( 'upload', $undo->get_data()['source'] );
		$this->assertSame( $image, (int) get_post_thumbnail_id( $this->post_of( $id ) ) );
		$this->assertTrue( $this->entries( 'featured_image.set' )[1]['meta']['undo'] );

		$again = $this->call( 'PUT', $path, array( 'undo_token' => $token ) );
		$this->assertSame( 410, $again->get_status() );
		$this->assertSame( 'eorb_undo_expired', $again->get_data()['code'] );
	}

	public function test_changing_the_image_of_an_approved_task_resets_the_approval(): void {
		$this->sign_in( 'editor' );
		$id    = $this->make_task();
		$first = $this->image( 'cover.jpg', 'image/jpeg' );
		$path  = '/tasks/' . $id . '/featured-image';
		$this->call(
			'PUT',
			$path,
			array(
				'attachment_id' => $first,
				'alt'           => 'A cover',
			)
		);
		$this->approve( $id );
		$this->assertSame( 'approved', $this->task( $id )->status );

		// The same values again change nothing.
		$this->call(
			'PUT',
			$path,
			array(
				'attachment_id' => $first,
				'alt'           => 'A cover',
			)
		);
		$this->assertSame( 'approved', $this->task( $id )->status );

		$second = $this->image( 'cover-2.jpg', 'image/jpeg' );
		$put    = $this->call(
			'PUT',
			$path,
			array(
				'attachment_id' => $second,
				'alt'           => 'Another cover',
			)
		);
		$this->assertSame( 200, $put->get_status() );
		$this->assertSame( 'in-review', $this->task( $id )->status );
		$this->assertSame( 'content_changed', $this->gate_entries( 'approval.reset' )[0]['reason'] );
		$this->assertCount( 1, $this->gate_entries( 'approval.reset' ), 'One reset, not one per meta write.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'eorb_approver' ) ) );
		$this->workflows()->approve( $this->task( $id ) );
		$this->assertSame( 'approved', $this->task( $id )->status );
		$this->sign_in( 'editor' );
		$this->call( 'DELETE', $path );
		$this->assertSame( 'in-review', $this->task( $id )->status, 'Removing it resets too.' );
	}
}
