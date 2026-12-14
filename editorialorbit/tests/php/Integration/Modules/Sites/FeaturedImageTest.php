<?php
/**
 * The featured image on every site, main-site side (M2-T57, EO-WF-042, R66).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sites;

use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Sites\SyncEventRepository;
use EditorialOrbit\Modules\Sites\Targets\Drift;
use EditorialOrbit\Modules\Sites\Targets\PublishTargetRepository;

/**
 * What the main site sends and shows for the featured image: the share image's hash (so the
 * site never adds it twice), removal, a site's own edit of the image and a failed sideload.
 * The receiving side is in `ConnectedSite\FeaturedImageTest`.
 */
final class FeaturedImageTest extends SitesTestCase {

	/**
	 * The featured image and its share image go with their hashes; removing the image sends
	 * `featured_image: null` and no Open Graph image, so the site clears what it wrote.
	 *
	 * @covers TC-WF-042
	 * @covers TC-WF-042b
	 * @covers TC-WF-042h
	 */
	public function test_the_image_goes_with_hashes_and_removing_it_is_sent(): void {
		[ $blog, $site_id, $task, $post, $image ] = $this->task_with_image();
		$target                                   = $this->add_target( $task, $site_id );
		$this->assertSame( 'live', $this->push( $target ) );

		$sent = $this->last_publication( $blog );
		$this->assertSame( $image, $sent['featured_image']['master_attachment_id'] );
		$this->assertSame( 'Lumen onboarding dashboard', $sent['featured_image']['alt'] );
		$this->assertFalse( $sent['featured_image']['overridden'] );
		$og = $sent['seo']['og'];
		$this->assertStringEndsWith( '.jpg', $og['image'] );
		$this->assertSame( 'Lumen onboarding dashboard', $og['image_alt'] );
		$this->assertSame( hash_file( 'sha256', (string) get_attached_file( $image ) ), $og['image_sha256'], 'The site dedupes the share file by this hash instead of adding it again.' );

		// The same task again: same hash, nothing to send. A new alt text changes the hash.
		$hash = $sent['content_hash'];
		update_post_meta( $image, '_wp_attachment_image_alt', 'Onboarding dashboard, new layout' );
		$this->assertSame( 'live', $this->push( $target ) );
		$again = $this->last_publication( $blog );
		$this->assertSame( 'Onboarding dashboard, new layout', $again['featured_image']['alt'] );
		$this->assertNotSame( $hash, $again['content_hash'] );
		$this->assertSame( $og['image_sha256'], $again['seo']['og']['image_sha256'] );

		// Remove the image and update the site.
		delete_post_thumbnail( $post );
		$this->assertSame( 'live', $this->push( $target ) );
		$removed = $this->last_publication( $blog );
		$this->assertArrayHasKey( 'featured_image', $removed );
		$this->assertNull( $removed['featured_image'] );
		$this->assertArrayNotHasKey( 'og', (array) $removed['seo'] );
		$this->assertNotSame( $again['content_hash'], $removed['content_hash'] );
	}

	/**
	 * Someone changes the featured image on the site: its webhook marks the target "Changed on
	 * the site"; "Use the EditorialOrbit version" sends the main site's image back.
	 *
	 * @covers TC-WF-042f
	 */
	public function test_a_site_edit_of_the_image_shows_changed_on_the_site(): void {
		[ $blog, $site_id, $task, , $image ] = $this->task_with_image();
		$target                              = $this->add_target( $task, $site_id );
		$this->assertSame( 'live', $this->push( $target ) );

		// What the site's dispatcher sends when `_thumbnail_id` changes there (its local hash
		// covers the thumbnail, ConnectedSite\FeaturedImageTest).
		$hook = $blog->webhook(
			'post.updated',
			array(
				'post_id'      => 40,
				'remote_id'    => 'pt_' . $target,
				'status'       => 'publish',
				'modified_at'  => '2026-11-18T09:30:00Z',
				'content_hash' => str_repeat( 'b', 64 ),
				'editor'       => array(
					'id'   => 4,
					'name' => 'Blog Editor',
				),
			)
		);
		$this->assertSame( 202, $hook->get_status() );
		$this->process_events();

		$this->sign_in( 'administrator' );
		$card = $this->call( 'GET', "/tasks/{$task}/targets" )->get_data()[0];
		$this->assertSame( 'out_of_sync', $card['display_status'] );
		$this->assertSame( 'edited', $card['drift']['state'] );

		$resolved = $this->call( 'POST', "/tasks/{$task}/targets/{$target}/resolve", array( 'winner' => 'master' ) );
		$this->assertSame( 200, $resolved->get_status(), (string) wp_json_encode( $resolved->get_data() ) );
		$this->assertSame( 'live', $resolved->get_data()['display_status'] );
		$sent = $blog->requests_to( '/editorialorbit/v1/connector/publications/pt_' . $target . '/resolve' );
		$this->assertCount( 1, $sent );
		$body = json_decode( (string) $sent[0]['body'], true );
		$this->assertSame( 'master', $body['winner'] );
		$this->assertSame( $image, $body['payload']['featured_image']['master_attachment_id'], 'The main site\'s image goes back.' );
	}

	/**
	 * The site saved the post without the image: Integration Health gets `media_failed` and the
	 * card carries the warning for "Featured image didn't reach …" with Try again.
	 *
	 * @covers TC-WF-042g
	 */
	public function test_media_failed_reaches_integration_health(): void {
		[ $blog, $site_id, $task ]  = $this->task_with_image();
		$target                     = $this->add_target( $task, $site_id );
		$blog->publication_warnings = array(
			array(
				'code'  => 'media_failed',
				'field' => 'featured_image',
			),
		);

		$this->assertSame( 'live', $this->push( $target ) );

		$this->sign_in( 'administrator' );
		$errors = array_values( array_filter( $this->call( 'GET', '/integration-errors' )->get_data(), static fn( array $e ): bool => 'media_failed' === $e['code'] ) );
		$this->assertCount( 1, $errors );
		$this->assertStringContainsString( 'featured image didn’t reach', (string) $errors[0]['message'] );

		$card = $this->call( 'GET', "/tasks/{$task}/targets" )->get_data()[0];
		$this->assertSame( 'live', $card['display_status'], 'The post itself went.' );
		$this->assertContains( 'media_failed', array_column( (array) $card['warnings'], 'code' ) );

		// Try again once the site accepts it: the problem clears.
		$blog->publication_warnings = array();
		$this->assertSame( 'live', $this->push( $target ) );
		$this->assertCount( 2, $blog->requests_to( '/editorialorbit/v1/connector/publications/' ), 'Try again sends the unchanged task again.' );
		$this->assertSame( array(), array_values( array_filter( $this->call( 'GET', '/integration-errors' )->get_data(), static fn( array $e ): bool => 'media_failed' === $e['code'] ) ) );
	}

	/**
	 * A paired site and a published task whose post has a featured image with alt text.
	 *
	 * @return array{0: MockSite, 1: int, 2: int, 3: int, 4: int} Site, site ID, task, post, image.
	 */
	private function task_with_image(): array {
		[ $blog, $site_id ] = $this->paired_site();
		$this->sign_in( 'administrator' );
		$task  = $this->task_with_post( 'publish', 'Onboarding, explained' );
		$post  = (int) $this->container()->get( TaskRepository::class )->get( $task )?->post_id;
		$image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', $post );
		update_post_meta( $image, '_wp_attachment_image_alt', 'Lumen onboarding dashboard' );
		set_post_thumbnail( $post, $image );

		return array( $blog, $site_id, $task, $post, $image );
	}

	/**
	 * Add a target.
	 *
	 * @param int $task    Task.
	 * @param int $site_id Site.
	 */
	private function add_target( int $task, int $site_id ): int {
		$this->call( 'PUT', "/tasks/{$task}/targets", array( 'targets' => array( array( 'site_id' => $site_id ) ) ) );
		$target = $this->container()->get( PublishTargetRepository::class )->find_for_site( $task, $site_id );
		$this->assertNotNull( $target );

		return $target->id;
	}

	/**
	 * The last publication the site received.
	 *
	 * @param MockSite $site Site.
	 * @return array<string, mixed>
	 */
	private function last_publication( MockSite $site ): array {
		$sent = $site->requests_to( '/editorialorbit/v1/connector/publications/' );
		$this->assertNotSame( array(), $sent );

		return (array) json_decode( (string) end( $sent )['body'], true );
	}

	/**
	 * Process stored webhooks now.
	 */
	private function process_events(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status = 'pending' ORDER BY id", $wpdb->prefix . 'eorb_sync_events' ) );
		foreach ( $ids as $id ) {
			$this->container()->get( Drift::class )->process( (int) $id );
		}
		$this->container()->get( SyncEventRepository::class );
	}
}
