<?php
/**
 * Health, structure, webhooks, "Changed on the site", Connection problems, Pause and previews
 * (M2-T36, T37, T41, T42, T43, T45).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sites;

use EditorialOrbit\Core\Previews\PreviewRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;
use EditorialOrbit\Modules\Workflows\Gate\GateResult;
use EditorialOrbit\Modules\Sites\IntegrationHealth\IntegrationHealth;
use EditorialOrbit\Modules\Sites\Jobs\SitesJobRunner;
use EditorialOrbit\Modules\Sites\Pause;
use EditorialOrbit\Modules\Sites\Site;
use EditorialOrbit\Modules\Sites\SiteRepository;
use EditorialOrbit\Modules\Sites\SitesSettings;
use EditorialOrbit\Modules\Sites\SyncEventRepository;
use EditorialOrbit\Modules\Sites\Targets\Drift;
use EditorialOrbit\Modules\Sites\Targets\PublishTargetRepository;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\KeyPair;

/**
 * EO-HUB-005, 008, 009, 014, 015, 016, 017, 003, 018.
 */
final class ConnectionsTest extends SitesTestCase {

	/**
	 * An offline site and one that no longer trusts us are flagged, with problems recorded.
	 *
	 * @covers TC-HUB-008c
	 */
	public function test_health_poll_flags_offline_and_expired(): void {
		[ $blog, $blog_id ] = $this->paired_site();
		[ $emea, $emea_id ] = $this->paired_site( 'https://emea.lumen.test' );
		$blog->unreachable  = true;
		$emea->unpaired     = true;
		$sites              = $this->container()->get( SiteRepository::class );
		// Revoked on its side well after pairing (a "not paired" answer just after is a grace, R583).
		$sites->update( $emea_id, array( 'paired_at' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ) );

		$this->runner()->health_poll();

		$this->assertSame( array( 'offline' ), $sites->find( $blog_id )?->flags() );
		$this->assertSame( array( 'expired' ), $sites->find( $emea_id )?->flags() );

		$this->sign_in( 'administrator' );
		$codes = array_column( $this->call( 'GET', '/integration-errors' )->get_data(), 'code' );
		$this->assertContains( 'site_unreachable', $codes );
		$this->assertContains( 'site_unpaired', $codes );

		$code = $this->call( 'POST', "/sites/{$emea_id}/pairing-code" );
		$this->assertSame( 200, $code->get_status(), 'Re-pair is one click.' );
	}

	/**
	 * A site below the main site's minimum connector-core is "Update the connector".
	 *
	 * @covers TC-HUB-005c
	 */
	public function test_outdated_connector_is_flagged(): void {
		[ $blog, $id ]      = $this->paired_site();
		$blog->core_version = '0.9.0';

		$this->runner()->health_poll();

		$site = $this->container()->get( SiteRepository::class )->find( $id );
		$this->assertContains( 'outdated', $site?->flags() ?? array() );
		$this->sign_in( 'administrator' );
		$this->assertContains( 'connector_outdated', array_column( $this->call( 'GET', '/integration-errors' )->get_data(), 'code' ) );
	}

	/**
	 * A mapped category deleted on the site: the mapping is flagged broken and new targets fall
	 * back to the site's defaults.
	 *
	 * @covers TC-HUB-009b
	 */
	public function test_structure_sync_flags_broken_mappings(): void {
		[ $blog, $id ] = $this->paired_site();
		$this->sign_in( 'administrator' );
		$term = self::factory()->category->create_and_get( array( 'name' => 'EMEA' ) );
		$this->call(
			'PATCH',
			"/sites/{$id}",
			array(
				'term_map' => array(
					array(
						'term_taxonomy_id' => $term->term_taxonomy_id,
						'remote_taxonomy'  => 'category',
						'remote_term_id'   => 4,
					),
				),
				'settings' => array( 'default_category' => 5 ),
			)
		);

		$blog->structure['categories'] = array(
			array(
				'id'   => 5,
				'name' => 'Guides',
			),
		);
		$this->assertSame( 202, $blog->webhook( 'structure.changed', array( 'changed' => array( 'categories' ) ) )->get_status() );
		$this->runner()->structure_sync( array( 'site_id' => $id ) );

		$detail = $this->call( 'GET', "/sites/{$id}" )->get_data();
		$this->assertCount( 1, $detail['broken_mappings'] );
		$this->assertSame( 4, $detail['broken_mappings'][0]['remote_id'] );
		$this->assertContains( 'mapping_broken', array_column( $this->call( 'GET', '/integration-errors' )->get_data(), 'code' ) );

		$task = $this->task_with_post( 'publish' );
		$post = (int) $this->container()->get( TaskRepository::class )->get( $task )?->post_id;
		wp_set_post_categories( $post, array( $term->term_id ) );
		$put = $this->call( 'PUT', "/tasks/{$task}/targets", array( 'targets' => array( array( 'site_id' => $id ) ) ) );
		$this->assertSame( array( 5 ), $put->get_data()[0]['effective']['categories'] );
	}

	/**
	 * A copy of the site at another address is refused (`site_url_changed`).
	 *
	 * @covers TC-HUB-017b
	 */
	public function test_a_clone_is_refused(): void {
		[ $blog, $id ]   = $this->paired_site();
		$blog->reply_url = 'https://staging.blog.lumen.test';

		$hook = $blog->webhook( 'post.updated', array( 'post_id' => 1 ) );
		$this->assertSame( 401, $hook->get_status() );
		$this->assertSame( 'eorb_site_url_changed', $hook->get_data()['code'] );

		$this->runner()->health_poll();
		$this->assertSame( Site::STATUS_EXPIRED, $this->container()->get( SiteRepository::class )->find( $id )?->status );
		$this->sign_in( 'administrator' );
		$this->assertContains( 'site_url_changed', array_column( $this->call( 'GET', '/integration-errors' )->get_data(), 'code' ) );
	}

	/**
	 * A webhook marks the target "Changed on the site" with who and when; History and the
	 * assignee know; the same event twice counts once.
	 *
	 * @covers TC-HUB-014
	 * @covers TC-HUB-014d
	 */
	public function test_webhook_marks_changed_on_the_site(): void {
		[ $blog, $id, $task, $target ] = $this->live_target();
		$assignee                      = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->container()->get( TaskRepository::class )->update( $task, array( 'assignee_id' => $assignee ) );

		$event_id = wp_generate_uuid4();
		$data     = array(
			'post_id'     => 40,
			'remote_id'   => 'pt_' . $target,
			'status'      => 'publish',
			'modified_at' => '2026-11-17T08:14:00Z',
			'editor'      => array(
				'id'   => 9,
				'name' => 'Ana Ruiz',
			),
		);
		$this->assertSame( 202, $blog->webhook( 'post.updated', $data, $event_id )->get_status() );
		$dupe = $blog->webhook( 'post.updated', $data, $event_id );
		$this->assertTrue( $dupe->get_data()['duplicate'] );
		$this->process_events();

		$this->sign_in( 'administrator' );
		$card = $this->call( 'GET', "/tasks/{$task}/targets" )->get_data()[0];
		$this->assertSame( 'out_of_sync', $card['display_status'] );
		$this->assertSame( 'edited', $card['drift']['state'] );
		$this->assertSame( 'Ana Ruiz', $card['drift']['detail']['editor']['name'] );
		$this->assertSame( '2026-11-17T08:14:00+00:00', $card['drift']['detail']['at'] );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$notified = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE user_id = %d AND event_type = 'site_post_changed'", $wpdb->prefix . 'eorb_notifications', $assignee ) );
		$this->assertSame( 1, $notified );
		unset( $id );
	}

	/**
	 * Missed webhooks are pulled by the hourly poll.
	 *
	 * @covers TC-HUB-014d
	 */
	public function test_poll_pulls_missed_events(): void {
		[ $blog, , $task, $target ] = $this->live_target();
		$blog->events[]             = $blog->envelope(
			'post.trashed',
			array(
				'post_id'   => 40,
				'remote_id' => 'pt_' . $target,
			)
		);

		$this->runner()->health_poll();
		$this->process_events();

		$this->sign_in( 'administrator' );
		$this->assertSame( 'trashed', $this->call( 'GET', "/tasks/{$task}/targets" )->get_data()[0]['drift']['state'] );
	}

	/**
	 * A webhook signed with the wrong key is refused and logged; nothing changes.
	 *
	 * @covers TC-HUB-014e
	 * @group security
	 */
	public function test_bad_signature_is_refused(): void {
		[ $blog, , $task, $target ] = $this->live_target();

		$hook = $blog->webhook(
			'post.updated',
			array(
				'post_id'   => 40,
				'remote_id' => 'pt_' . $target,
			),
			null,
			KeyPair::from_seed( str_repeat( 'x', 32 ) )
		);
		$this->assertSame( 401, $hook->get_status() );

		$this->sign_in( 'administrator' );
		$this->assertContains( 'webhook_invalid', array_column( $this->call( 'GET', '/integration-errors' )->get_data(), 'code' ) );
		$this->assertNull( $this->call( 'GET', "/tasks/{$task}/targets" )->get_data()[0]['drift'] );
	}

	/**
	 * "Use the EditorialOrbit version" overwrites the site's post; "Keep their edit" stops
	 * updates until "Resume updates".
	 *
	 * @covers TC-HUB-014b
	 * @covers TC-HUB-014c
	 */
	public function test_resolve_and_resume(): void {
		[ $blog, , $task, $target ] = $this->live_target();
		$drift                      = function () use ( $blog, $target ): void {
			$blog->webhook(
				'post.updated',
				array(
					'post_id'   => 40,
					'remote_id' => 'pt_' . $target,
				)
			);
			$this->process_events();
		};

		$drift();
		$this->sign_in( 'administrator' );
		$master = $this->call( 'POST', "/tasks/{$task}/targets/{$target}/resolve", array( 'winner' => 'master' ) );
		$this->assertSame( 200, $master->get_status(), (string) wp_json_encode( $master->get_data() ) );
		$this->assertSame( 'live', $master->get_data()['display_status'] );
		$this->assertCount( 1, $blog->requests_to( '/editorialorbit/v1/connector/publications/pt_' . $target . '/resolve' ) );

		$drift();
		$this->sign_in( 'administrator' );
		$site = $this->call( 'POST', "/tasks/{$task}/targets/{$target}/resolve", array( 'winner' => 'site' ) );
		$this->assertFalse( $site->get_data()['sync_from_master'] );
		$this->assertSame( 409, $this->call( 'POST', "/tasks/{$task}/targets/{$target}/sync" )->get_status() );
		$this->assertSame( 'skipped', $this->push( $target ) );

		$resume = $this->call( 'POST', "/tasks/{$task}/targets/{$target}/resume-sync" );
		$this->assertTrue( $resume->get_data()['sync_from_master'] );
		$this->assertSame( 409, $this->call( 'POST', "/tasks/{$task}/targets/{$target}/resolve", array( 'winner' => 'site' ) )->get_status() );
	}

	/**
	 * Connection problems: grouped repeats, newest first, filters, `X-EO-Open`, Mark resolved
	 * with a note, and a recurrence reopens it.
	 *
	 * @covers TC-HUB-015
	 * @covers TC-HUB-015b
	 * @covers TC-HUB-015c
	 */
	public function test_connection_problems(): void {
		[ , $id ]  = $this->paired_site();
		[ , $id2 ] = $this->paired_site( 'https://emea.lumen.test' );
		$health    = $this->container()->get( IntegrationHealth::class );
		$health->record(
			'push_rejected',
			array(
				'site_id'   => $id,
				'target_id' => 3,
				'message'   => 'Refused',
			)
		);
		$health->record(
			'push_rejected',
			array(
				'site_id'   => $id,
				'target_id' => 3,
				'message'   => 'Refused again',
			)
		);
		$health->record(
			'site_unreachable',
			array(
				'site_id' => $id2,
				'message' => 'Down',
			)
		);

		$this->sign_in( 'administrator' );
		$list = $this->call( 'GET', '/integration-errors' );
		$this->assertSame( '2', $list->get_headers()['X-EO-Open'] );
		$this->assertSame( 2, $list->get_data()[1]['occurrences'] + $list->get_data()[0]['occurrences'] - 1 );

		$only = $this->call(
			'GET',
			'/integration-errors',
			array(
				'site_id' => $id,
				'code'    => 'push_rejected',
			)
		)->get_data();
		$this->assertCount( 1, $only );
		$this->assertSame( 2, $only[0]['occurrences'] );

		$resolved = $this->call( 'POST', '/integration-errors/' . $only[0]['id'] . '/resolve', array( 'note' => 'Retried after DNS fix' ) );
		$this->assertSame( 200, $resolved->get_status() );
		$fixed = $this->call( 'GET', '/integration-errors', array( 'status' => 'resolved' ) )->get_data();
		$this->assertSame( 'Retried after DNS fix', $fixed[0]['note'] );

		$health->record(
			'push_rejected',
			array(
				'site_id'   => $id,
				'target_id' => 3,
				'message'   => 'Refused once more',
			)
		);
		$this->assertSame( '2', $this->call( 'GET', '/integration-errors' )->get_headers()['X-EO-Open'] );
	}

	/**
	 * Editors can't read Connection problems.
	 *
	 * @covers TC-HUB-015d
	 */
	public function test_editors_cannot_read_problems(): void {
		$this->sign_in( 'editor' );
		$this->assertSame( 403, $this->call( 'GET', '/integration-errors' )->get_status() );
	}

	/**
	 * While paused: Update on site is `409`, a push waits, managed posts can't publish here but a
	 * detached or unmanaged post can; resuming queues the waiting push; editors may read only.
	 *
	 * @covers TC-HUB-016b
	 * @covers TC-HUB-016c
	 * @covers TC-HUB-016e
	 */
	public function test_pause_scope(): void {
		[ , , $task, $target ] = $this->live_target();

		$this->sign_in( 'editor' );
		$this->assertSame( 200, $this->call( 'GET', '/sites/pause' )->get_status() );
		$this->assertSame( 403, $this->call( 'PUT', '/sites/pause', array( 'paused' => true, 'confirm' => true ) )->get_status() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

		$this->sign_in( 'administrator' );
		$this->assertSame( 400, $this->call( 'PUT', '/sites/pause', array( 'paused' => true ) )->get_status() );
		$paused = $this->call(
			'PUT',
			'/sites/pause',
			array(
				'paused'  => true,
				'confirm' => true,
				'reason'  => 'Embargo',
			)
		);
		$this->assertTrue( $paused->get_data()['paused'] );
		$sync = $this->call( 'POST', "/tasks/{$task}/targets/{$target}/sync" );
		$this->assertSame( 409, $sync->get_status() );
		$this->assertSame( 'eorb_publishing_paused', $sync->get_data()['code'] );
		$this->assertSame( 'waiting', $this->push( $target ) );
		$this->assertSame( array( $target ), $this->container()->get( SitesSettings::class )->waiting() );

		$pause   = $this->container()->get( Pause::class );
		$managed = get_post( (int) $this->container()->get( TaskRepository::class )->get( $this->task_with_post( 'draft' ) )?->post_id );
		$this->assertContains( 'publishing_paused', $pause->filter_gate_check( new GateResult(), $managed )->reasons() );

		$detached_task = $this->task_with_post( 'draft' );
		$content       = $this->container()->get( ContentRepository::class )->find_by_task( $detached_task );
		$this->assertNotNull( $content );
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'eorb_contents', array( 'detached_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $content->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test set-up: detached in WordPress.
		$detached = get_post( (int) $this->container()->get( TaskRepository::class )->get( $detached_task )?->post_id );
		$this->assertSame( array(), $pause->filter_gate_check( new GateResult(), $detached )->reasons() );
		register_post_type( 'eo_unmanaged', array( 'public' => true ) );
		$unmanaged = self::factory()->post->create_and_get( array( 'post_type' => 'eo_unmanaged' ) );
		$this->assertSame( array(), $pause->filter_gate_check( new GateResult(), $unmanaged )->reasons() );

		$resumed = $this->call(
			'PUT',
			'/sites/pause',
			array(
				'paused'  => false,
				'confirm' => true,
			)
		);
		$this->assertFalse( $resumed->get_data()['paused'] );
		$this->assertSame( 1, $resumed->get_data()['queued'] );
		$this->assertSame( array(), $this->container()->get( SitesSettings::class )->waiting() );
	}

	/**
	 * A push whose time passed while paused waits for confirmation per task.
	 *
	 * @covers TC-HUB-016d
	 */
	public function test_resume_holds_overdue_until_confirmed(): void {
		[ , , $task, $target ] = $this->live_target();
		$this->sign_in( 'administrator' );
		$this->call(
			'PUT',
			"/tasks/{$task}/targets",
			array(
				'targets' => array(
					array(
						'site_id'   => (int) $this->container()->get( PublishTargetRepository::class )->find( $target )?->site_id,
						'overrides' => array( 'scheduled_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() - HOUR_IN_SECONDS ) ),
					),
				),
			)
		);
		$this->call( 'PUT', '/sites/pause', array( 'paused' => true, 'confirm' => true ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( 'waiting', $this->push( $target ) );

		$resumed = $this->call( 'PUT', '/sites/pause', array( 'paused' => false, 'confirm' => true ) )->get_data(); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( 0, $resumed['queued'] );
		$this->assertSame( $task, $resumed['overdue'][0]['task_id'] );

		$confirmed = $this->call(
			'PUT',
			'/sites/pause',
			array(
				'paused'         => false,
				'confirm'        => true,
				'resume_overdue' => array( $task ),
			)
		)->get_data();
		$this->assertSame( 1, $confirmed['queued'] );
	}

	/**
	 * Preview on a connected site: one copy per task, refreshed in place, recorded for cleanup;
	 * Share preview link is logged; an unreachable site answers `502`.
	 *
	 * @covers TC-HUB-003b
	 * @covers TC-HUB-003g
	 * @covers TC-HUB-018
	 */
	public function test_preview_on_a_connected_site(): void {
		[ $blog, $id, $task, $target ] = $this->live_target();
		$this->sign_in( 'administrator' );

		$first = $this->call( 'POST', "/tasks/{$task}/targets/{$target}/preview" );
		$this->assertSame( 200, $first->get_status(), (string) wp_json_encode( $first->get_data() ) );
		$this->assertStringContainsString( 'eorb_preview=77', $first->get_data()['preview_url'] );
		$this->assertCount( 1, $blog->previews );
		$this->assertSame( 200, $this->call( 'POST', "/tasks/{$task}/targets/{$target}/preview-link" )->get_status() );
		$this->assertCount( 1, $blog->previews, 'One copy per task per site.' );
		$row = $this->container()->get( PreviewRepository::class )->find( $task, $id );
		$this->assertNotNull( $row );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$copied = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE task_id = %d AND action = 'preview.link_copied'", $wpdb->prefix . 'eorb_activity', $task ) );
		$this->assertSame( 1, $copied );

		$blog->unreachable = true;
		$down              = $this->call( 'POST', "/tasks/{$task}/targets/{$target}/preview" );
		$this->assertSame( 502, $down->get_status() );
		$this->assertSame( 'Couldn’t reach Lumen Blog', $down->get_data()['message'] );
	}

	/**
	 * 24 hours after the last preview the cleanup job deletes the copy on the site.
	 *
	 * @covers TC-HUB-003e
	 */
	public function test_preview_cleanup_deletes_the_remote_copy(): void {
		[ $blog, $id, $task, $target ] = $this->live_target();
		$this->sign_in( 'administrator' );
		$this->call( 'POST', "/tasks/{$task}/targets/{$target}/preview" );
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'eorb_preview_copies', array( 'cleanup_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ), array( 'task_id' => $task, 'site_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- test set-up.

		$this->assertSame( 1, $this->runner()->preview_cleanup() );
		$this->assertSame( array(), $blog->previews );
		$this->assertNotNull( $this->container()->get( PreviewRepository::class )->find( $task, $id )['deleted_at'] ?? null );
	}

	/**
	 * A paired site with a live target on a task.
	 *
	 * @return array{0: MockSite, 1: int, 2: int, 3: int}
	 */
	private function live_target(): array {
		[ $mock, $id ] = $this->paired_site();
		$this->sign_in( 'administrator' );
		$task = $this->task_with_post( 'publish' );
		$this->call( 'PUT', "/tasks/{$task}/targets", array( 'targets' => array( array( 'site_id' => $id ) ) ) );
		$target = (int) $this->container()->get( PublishTargetRepository::class )->find_for_site( $task, $id )?->id;
		$this->assertSame( 'live', $this->push( $target ) );
		wp_set_current_user( 0 );

		return array( $mock, $id, $task, $target );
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
		unset( $ids );
		$this->container()->get( SyncEventRepository::class );
	}

	/**
	 * The job runner.
	 */
	private function runner(): SitesJobRunner {
		return $this->container()->get( SitesJobRunner::class );
	}
}
