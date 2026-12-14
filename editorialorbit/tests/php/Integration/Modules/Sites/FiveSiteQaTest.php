<?php
/**
 * Bugs found by the five-site QA run (M7-T11): one main site and four connected sites.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sites;

use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Sites\SiteRepository;
use EditorialOrbit\Modules\Sites\SiteService;
use EditorialOrbit\Modules\Sites\SitesClient;
use EditorialOrbit\Modules\Sites\Targets\PublishTargetRepository;

/**
 * EO-HUB-010, EO-HUB-013.
 */
final class FiveSiteQaTest extends SitesTestCase {

	public function set_up(): void {
		parent::set_up();
		register_post_type(
			'recipe',
			array(
				'label'   => 'Recipes',
				'labels'  => array( 'singular_name' => 'Recipe' ),
				'public'  => true,
				'show_ui' => true,
			)
		);
	}

	public function tear_down(): void {
		unregister_post_type( 'recipe' );
		parent::tear_down();
	}

	/**
	 * A site on a UTC offset (WordPress's default, reported as `+00:00`) can save its settings;
	 * an unknown zone is still refused.
	 *
	 * @covers TC-HUB-009
	 */
	public function test_site_settings_save_with_a_utc_offset_time_zone(): void {
		[ $mock, $id ] = $this->paired_site();
		$this->sign_in( 'administrator' );

		foreach ( array( '+00:00', '-03:30', '+05:45', 'Europe/Berlin' ) as $zone ) {
			$saved = $this->call( 'PATCH', "/sites/{$id}", array( 'settings' => array( 'timezone' => $zone ) ) );
			$this->assertSame( 200, $saved->get_status(), $zone . ' ' . (string) wp_json_encode( $saved->get_data() ) );
			$this->assertSame( $zone, $saved->get_data()['settings']['timezone'] );
		}
		foreach ( array( 'Mars/Olympus', '+25:00', '05:30' ) as $zone ) {
			$this->assertSame( 400, $this->call( 'PATCH', "/sites/{$id}", array( 'settings' => array( 'timezone' => $zone ) ) )->get_status(), $zone );
		}
		unset( $mock );
	}

	/**
	 * Right after pairing, the site may answer "not paired" while it is still saving the pairing:
	 * that doesn't turn it into "Connect again". The first structure sync waits a little. Later,
	 * the same answer still does.
	 *
	 * @covers TC-HUB-008c
	 */
	public function test_a_site_still_saving_its_pairing_is_not_marked_expired(): void {
		[ $mock, $id ] = $this->paired_site();
		$sites         = $this->container()->get( SiteRepository::class );
		$service       = $this->container()->get( SiteService::class );

		$scheduled = as_next_scheduled_action( 'eorb_site_structure_sync', array( array( 'site_id' => $id ) ), 'editorialorbit-sites' );
		$this->assertIsInt( $scheduled );
		$this->assertGreaterThanOrEqual( time() + 20, $scheduled );

		$mock->unpaired = true;
		$service->check_health( $sites->find( $id ) );
		$this->assertSame( 'paired', $sites->find( $id )->status );

		$sites->update( $id, array( 'paired_at' => gmdate( 'Y-m-d H:i:s', time() - 6 * MINUTE_IN_SECONDS ) ) );
		$service->check_health( $sites->find( $id ) );
		$this->assertSame( 'expired', $sites->find( $id )->status );
	}

	/**
	 * A site that never answered: the card says so in plain words; the transport error is kept
	 * for Integration Health only.
	 *
	 * @covers TC-HUB-013b
	 */
	public function test_an_unreachable_site_is_explained_without_the_transport_error(): void {
		[ $mock, $id ] = $this->paired_site();
		$this->sign_in( 'administrator' );
		$task = $this->task_with_post( 'publish' );
		$this->call( 'PUT', "/tasks/{$task}/targets", array( 'targets' => array( array( 'site_id' => $id ) ) ) );
		$target = $this->container()->get( PublishTargetRepository::class )->find_for_site( $task, $id );
		$this->assertNotNull( $target );

		$mock->unreachable = true;
		$this->assertSame( 'retry', $this->push( $target->id ) );
		$this->assertSame( 'failed', $this->push( $target->id, 'upsert', count( \EditorialOrbit\Modules\Sites\Jobs\SiteJobs::BACKOFF ) + 1 ) );

		$card = $this->call( 'GET', "/tasks/{$task}/targets" )->get_data()[0];
		$this->assertSame( 'It didn’t answer. Try again when it’s back online.', $card['last_error'] );
		$errors = $this->call( 'GET', '/integration-errors' )->get_data();
		$this->assertSame( 'site_unreachable', $errors[0]['code'] );
	}

	/**
	 * SSRF through a connected site's own address: the main site never calls an API address on
	 * another host than the site's, nor a link-local (cloud metadata), unspecified or multicast
	 * address. Private and loopback addresses typed as such still work.
	 *
	 * @covers TC-HUB-002i
	 * @group security
	 */
	public function test_a_connected_site_cannot_point_the_main_site_elsewhere(): void {
		[ $mock, $id ] = $this->paired_site();
		$sites         = $this->container()->get( SiteRepository::class );

		$sites->update( $id, array( 'api_url' => 'http://169.254.169.254/wp-json/' ) );
		$outcome = $this->container()->get( SitesClient::class )->call( $sites->find( $id ), static fn( $c, array $ref ) => $c->health( $ref ) );
		$this->assertSame( 'eorb_site_address_blocked', $outcome['code'], 'Another host than the site\'s.' );
		$this->assertSame( 403, $outcome['status'] );

		foreach ( array( 'http://169.254.169.254', 'http://0.0.0.0', 'http://[fe80::1]', 'http://[::ffff:169.254.169.254]', 'http://224.0.0.1', 'http://[fd00:ec2::254]' ) as $address ) {
			$sites->update(
				$id,
				array(
					'url'     => $address,
					'api_url' => $address . '/wp-json/',
				)
			);
			$this->assertNotNull( SitesClient::address_refused( $sites->find( $id ) ), $address );
		}
		foreach ( array( 'http://10.0.0.5', 'http://127.0.0.1:8080', 'http://localhost:8980', 'https://blog.lumen.test' ) as $address ) {
			$sites->update(
				$id,
				array(
					'url'     => $address,
					'api_url' => $address . '/index.php?rest_route=/',
				)
			);
			$this->assertNull( SitesClient::address_refused( $sites->find( $id ) ), $address );
		}
		unset( $mock );
	}

	/**
	 * "Not sent: this is a staging site" stays open only while it's true: once the copy goes out
	 * (the main site is production again), the problem is resolved like the others.
	 *
	 * @covers TC-HUB-019
	 */
	public function test_a_staging_block_clears_when_the_copy_goes_out(): void {
		[ $mock, $id ]               = $this->paired_site();
		$mock->health['environment'] = 'production';
		$this->container()->get( SiteService::class )->check_health( $this->container()->get( SiteRepository::class )->find( $id ) );
		$this->sign_in( 'administrator' );
		$task = $this->task_with_post( 'publish' );
		$this->call( 'PUT', "/tasks/{$task}/targets", array( 'targets' => array( array( 'site_id' => $id ) ) ) );
		$target = $this->container()->get( PublishTargetRepository::class )->find_for_site( $task, $id );
		$this->assertNotNull( $target );

		$staging = static fn(): string => 'staging';
		add_filter( 'eorb_instance_environment', $staging, 99 );
		$this->assertSame( 'blocked', $this->push( $target->id ) );
		$this->assertContains( 'environment_blocked', array_column( $this->call( 'GET', '/integration-errors' )->get_data(), 'code' ) );

		remove_filter( 'eorb_instance_environment', $staging, 99 );
		add_filter( 'eorb_instance_environment', static fn(): string => 'production', 99 );
		$this->assertSame( 'live', $this->push( $target->id ) );
		$this->assertNotContains( 'environment_blocked', array_column( $this->call( 'GET', '/integration-errors' )->get_data(), 'code' ) );
	}

	/**
	 * A featured image wider than the `large` size is sent as that size, with the SHA-256 of
	 * that file: the site checks the download against it, so the hash of the original made
	 * every big image fail with `media_failed`.
	 *
	 * @covers TC-HUB-002c
	 */
	public function test_a_large_featured_image_is_sent_with_the_hash_of_the_file_sent(): void {
		[ $mock, $id ] = $this->paired_site();
		$this->sign_in( 'administrator' );
		$task = $this->task_with_post( 'publish', 'Spring launch roundup' );
		$post = (int) $this->container()->get( TaskRepository::class )->get( $task )->post_id;

		$file  = get_temp_dir() . 'qa5-hero.jpg';
		$image = imagecreatetruecolor( 1600, 900 );
		imagefill( $image, 0, 0, (int) imagecolorallocate( $image, 40, 90, 200 ) );
		imagejpeg( $image, $file, 88 );
		$attachment = self::factory()->attachment->create_upload_object( $file, $post );
		set_post_thumbnail( $post, $attachment );
		$large = image_get_intermediate_size( $attachment, 'large' );
		$this->assertIsArray( $large, 'WordPress made a large size' );

		$this->call( 'PUT', "/tasks/{$task}/targets", array( 'targets' => array( array( 'site_id' => $id ) ) ) );
		$target = $this->container()->get( PublishTargetRepository::class )->find_for_site( $task, $id );
		$this->assertNotNull( $target );
		$this->assertSame( 'live', $this->push( $target->id ) );

		$sent = json_decode( (string) $mock->requests_to( '/editorialorbit/v1/connector/publications' )[0]['body'], true )['featured_image'];
		$this->assertStringEndsWith( (string) $large['file'], $sent['url'] );
		$this->assertSame( hash_file( 'sha256', path_join( wp_get_upload_dir()['basedir'], (string) $large['path'] ) ), $sent['sha256'] );
		$this->assertNotSame( hash_file( 'sha256', (string) get_attached_file( $attachment ) ), $sent['sha256'] );
	}

	/**
	 * A post type the site lacks is never sent as a Post: the push fails at once, says why on
	 * the card and in Integration Health, and sends nothing. A site with the type gets it.
	 *
	 * @covers TC-HUB-013
	 * @covers TC-HUB-002h
	 */
	public function test_a_post_type_the_site_lacks_is_not_sent_as_a_post(): void {
		[ $lacks, $lacks_id ]           = $this->paired_site();
		[ $has, $has_id ]               = $this->paired_site( 'https://emea.lumen.test' );
		$has->structure['post_types'][] = array(
			'name'  => 'recipe',
			'label' => 'Recipes',
		);
		foreach ( array( $lacks_id, $has_id ) as $id ) {
			$site = $this->container()->get( SiteRepository::class )->find( $id );
			$this->assertNotNull( $site );
			$this->container()->get( SiteService::class )->sync_structure( $site );
		}

		$this->sign_in( 'administrator' );
		$task = $this->task_with_post( 'publish', 'Sourdough starter' );
		$post = (int) $this->container()->get( TaskRepository::class )->get( $task )->post_id;
		set_post_type( $post, 'recipe' );
		$this->call(
			'PUT',
			"/tasks/{$task}/targets",
			array(
				'targets' => array(
					array( 'site_id' => $lacks_id ),
					array( 'site_id' => $has_id ),
				),
			)
		);
		$targets = $this->container()->get( PublishTargetRepository::class );
		$missing = $targets->find_for_site( $task, $lacks_id );
		$fine    = $targets->find_for_site( $task, $has_id );
		$this->assertNotNull( $missing );
		$this->assertNotNull( $fine );

		$this->assertSame( 'failed', $this->push( $missing->id ) );
		$this->assertSame( array(), $lacks->requests_to( '/editorialorbit/v1/connector/publications' ) );
		$card = $targets->find( $missing->id );
		$this->assertNotNull( $card );
		$this->assertStringContainsString( '“Recipe” post type', (string) $card->last_error );
		$shown = array_values( array_filter( $this->call( 'GET', "/tasks/{$task}/targets" )->get_data(), static fn( array $t ): bool => $missing->id === $t['id'] ) );
		$this->assertSame( 'rejected', $shown[0]['failure'], 'The site answered: the card says it didn\'t accept the post (R740).' );
		$errors = $this->call( 'GET', '/integration-errors' )->get_data();
		$this->assertContains( 'push_rejected', array_column( $errors, 'code' ) );

		$this->assertSame( 'live', $this->push( $fine->id ) );
		$sent = $has->requests_to( '/editorialorbit/v1/connector/publications' );
		$this->assertCount( 1, $sent );
		$this->assertSame( 'recipe', json_decode( (string) $sent[0]['body'], true )['post_type'] );
	}

	/**
	 * The Failed card knows whether the site never answered or refused the post, and Connection
	 * problems words `site_unreachable` per state: while retries run posts wait; after the last
	 * retry the post needs Try again (R740, R745).
	 *
	 * @covers TC-HUB-013b
	 */
	public function test_a_failed_card_says_whether_the_site_answered_or_refused(): void {
		[ $mock, $id ] = $this->paired_site();
		$this->sign_in( 'administrator' );
		$sites   = $this->container()->get( SiteRepository::class );
		$service = $this->container()->get( SiteService::class );

		$mock->unreachable = true;
		$service->check_health( $sites->find( $id ) );
		$errors = $this->call( 'GET', '/integration-errors' )->get_data();
		$this->assertSame( 'site_unreachable', $errors[0]['code'] );
		$this->assertStringContainsString( 'Posts will wait', $errors[0]['message'], 'While the site is only down, posts wait.' );

		$task = $this->task_with_post( 'publish' );
		$this->call( 'PUT', "/tasks/{$task}/targets", array( 'targets' => array( array( 'site_id' => $id ) ) ) );
		$target = $this->container()->get( PublishTargetRepository::class )->find_for_site( $task, $id );
		$this->assertNotNull( $target );
		$this->assertSame( 'failed', $this->push( $target->id, 'upsert', count( \EditorialOrbit\Modules\Sites\Jobs\SiteJobs::BACKOFF ) + 1 ) );

		$card = $this->call( 'GET', "/tasks/{$task}/targets" )->get_data()[0];
		$this->assertSame( 'unreachable', $card['failure'] );
		$after = array_values( array_filter( $this->call( 'GET', '/integration-errors' )->get_data(), static fn( array $e ): bool => $target->id === $e['target_id'] ) );
		$this->assertCount( 1, $after );
		$this->assertStringContainsString( 'Use Try again on the task', $after[0]['message'] );
		$this->assertStringNotContainsString( 'Posts will wait', $after[0]['message'] );

		// Back online: Try again sends it, and the card forgets the failure.
		$mock->unreachable = false;
		$this->assertSame( 'live', $this->push( $target->id ) );
		$this->assertNull( $this->call( 'GET', "/tasks/{$task}/targets" )->get_data()[0]['failure'], 'Cleared once it went out.' );
		$this->assertSame( array(), array_values( array_filter( $this->call( 'GET', '/integration-errors' )->get_data(), static fn( array $e ): bool => 'site_unreachable' === $e['code'] ) ) );
	}

	/**
	 * A refusal about the site itself (no task, e.g. a refused structure sync) clears when the
	 * next push to that site works, and when the site connects again; a refusal about one post
	 * stays until that post goes out (R744).
	 *
	 * @covers TC-HUB-015
	 */
	public function test_a_site_level_refusal_clears_on_the_next_push_and_on_reconnect(): void {
		[ $mock, $id ] = $this->paired_site();
		$this->sign_in( 'administrator' );
		$sites   = $this->container()->get( SiteRepository::class );
		$service = $this->container()->get( SiteService::class );
		$refused = array(
			'kind'    => 'rejected',
			'status'  => 400,
			'code'    => 'eorb_connector_invalid',
			'message' => 'The site refused the request.',
			'data'    => null,
		);
		$open    = fn(): array => array_values( array_filter( $this->call( 'GET', '/integration-errors' )->get_data(), static fn( array $e ): bool => 'push_rejected' === $e['code'] ) );

		$task_a = $this->task_with_post( 'publish', 'First' );
		$task_b = $this->task_with_post( 'publish', 'Second' );
		$this->call( 'PUT', "/tasks/{$task_a}/targets", array( 'targets' => array( array( 'site_id' => $id ) ) ) );
		$this->call( 'PUT', "/tasks/{$task_b}/targets", array( 'targets' => array( array( 'site_id' => $id ) ) ) );
		$targets = $this->container()->get( PublishTargetRepository::class );
		$a       = $targets->find_for_site( $task_a, $id );
		$b       = $targets->find_for_site( $task_b, $id );
		$this->assertNotNull( $a );
		$this->assertNotNull( $b );

		$service->record_failure( $sites->find( $id ), $refused, null, null );
		$service->record_failure( $sites->find( $id ), $refused, $task_b, $b->id );
		$this->assertCount( 2, $open() );

		$this->assertSame( 'live', $this->push( $a->id ) );
		$left = $open();
		$this->assertCount( 1, $left, 'The site-level refusal cleared; the other post\'s stays.' );
		$this->assertSame( $b->id, $left[0]['target_id'] );

		// Connect again through a new pairing code.
		$service->record_failure( $sites->find( $id ), $refused, null, null );
		$this->assertCount( 2, $open() );
		$code = $this->call( 'POST', "/sites/{$id}/pairing-code" );
		$this->assertSame( 200, $code->get_status() );
		$this->assertSame( 200, $mock->pair( (string) $code->get_data()['code'] )->get_status() );
		$left = $open();
		$this->assertCount( 1, $left );
		$this->assertSame( $b->id, $left[0]['target_id'] );
	}
}
