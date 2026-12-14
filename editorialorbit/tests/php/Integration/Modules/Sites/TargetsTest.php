<?php
/**
 * "Where to publish": targets, overrides, pushes and their status (M2-T37…T40, T44, T57).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sites;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;
use EditorialOrbit\Modules\Workflows\Editor\ContentService;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Modules\Sites\Jobs\SiteJobs;
use EditorialOrbit\Modules\Sites\Targets\PublishTarget;
use EditorialOrbit\Modules\Sites\Targets\PublishTargetRepository;
use EditorialOrbit\Modules\Sites\Targets\PublishTargetService;

/**
 * EO-HUB-009…013, EO-HUB-017, EO-WF-042.
 */
final class TargetsTest extends SitesTestCase {

	/**
	 * Adding a site creates a target with the site's defaults; an existing target keeps its own
	 * overrides when the site's mapping changes later.
	 *
	 * @covers TC-HUB-010b
	 * @covers TC-HUB-009c
	 */
	public function test_new_targets_take_site_defaults_and_old_ones_keep_overrides(): void {
		[ , $id ] = $this->paired_site();
		$this->sign_in( 'administrator' );
		$this->call( 'PATCH', "/sites/{$id}", array( 'settings' => array( 'default_category' => 4 ) ) );

		$old = $this->task_with_post( 'publish' );
		$put = $this->call(
			'PUT',
			"/tasks/{$old}/targets",
			array(
				'targets' => array(
					array(
						'site_id'   => $id,
						'overrides' => array( 'categories' => array( 5 ) ),
					),
				),
			)
		);
		$this->assertSame( 200, $put->get_status(), (string) wp_json_encode( $put->get_data() ) );
		$this->assertSame( array( 5 ), $put->get_data()[0]['effective']['categories'] );

		$this->call( 'PATCH', "/sites/{$id}", array( 'settings' => array( 'default_category' => 5 ) ) );
		$new = $this->task_with_post( 'publish' );
		$put = $this->call( 'PUT', "/tasks/{$new}/targets", array( 'targets' => array( array( 'site_id' => $id ) ) ) );
		$this->assertSame( array( 5 ), $put->get_data()[0]['effective']['categories'] );

		$this->call( 'PATCH', "/sites/{$id}", array( 'settings' => array( 'default_category' => 4 ) ) );
		$this->assertSame( array( 5 ), $this->call( 'GET', "/tasks/{$old}/targets" )->get_data()[0]['effective']['categories'] );

		$history = array_column( $this->activity( $new ), 'action' );
		$this->assertContains( 'target.added', $history );
	}

	/**
	 * Mappings: a label or category here maps to a site category; a person to a site author.
	 *
	 * @covers TC-HUB-009
	 */
	public function test_mappings_reach_the_payload(): void {
		[ $mock, $id ] = $this->paired_site();
		$this->sign_in( 'administrator' );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$term   = self::factory()->category->create_and_get( array( 'name' => 'Region EMEA' ) );

		$patch = $this->call(
			'PATCH',
			"/sites/{$id}",
			array(
				'term_map'   => array(
					array(
						'term_taxonomy_id' => $term->term_taxonomy_id,
						'remote_taxonomy'  => 'category',
						'remote_term_id'   => 4,
					),
				),
				'author_map' => array(
					array(
						'user_id'        => $author,
						'remote_user_id' => 7,
					),
				),
				'settings'   => array(
					'default_status' => 'draft',
					'timezone'       => 'Europe/London',
					'media_mode'     => 'sideload',
					'canonical'      => 'self',
				),
			)
		);
		$this->assertSame( 200, $patch->get_status(), (string) wp_json_encode( $patch->get_data() ) );
		$this->assertSame( 'draft', $patch->get_data()['settings']['default_status'] );
		$this->assertContains( 'site.mapping_changed', array_column( $this->site_activity( $id ), 'action' ) );

		$task = $this->task_with_post( 'publish' );
		$post = (int) $this->container()->get( TaskRepository::class )->get( $task )?->post_id;
		wp_update_post(
			array(
				'ID'          => $post,
				'post_author' => $author,
			)
		);
		wp_set_post_categories( $post, array( $term->term_id ) );
		$target = $this->add_target( $task, $id );

		$this->assertSame( 'draft', $this->push( $target ) );
		$sent = $mock->posts[ 'pt_' . $target ];
		$this->assertSame( array( 4 ), $sent['terms']['category'] );
		$this->assertSame( 7, $sent['author']['remote_user_id'] );
		$this->assertSame( 'draft', $sent['status'] );
	}

	/**
	 * Update on site before the approval check passed: `409 eorb_publish_gate`, nothing sent.
	 *
	 * @covers TC-HUB-006b
	 */
	public function test_sync_refused_before_approval(): void {
		[ $mock, $id ] = $this->paired_site();
		$this->sign_in( 'administrator' );
		$task   = $this->task_with_post( 'draft' );
		$target = $this->add_target( $task, $id );

		$sync = $this->call( 'POST', "/tasks/{$task}/targets/{$target}/sync" );
		$this->assertSame( 409, $sync->get_status() );
		$this->assertSame( 'eorb_publish_gate', $sync->get_data()['code'] );
		$this->assertSame( 'skipped', $this->push( $target ) );
		$this->assertSame( array(), $mock->requests_to( '/editorialorbit/v1/connector/publications' ) );
		$this->assertSame( 'draft', $this->call( 'GET', "/tasks/{$task}/targets" )->get_data()[0]['display_status'] );
	}

	/**
	 * Update on site from the main site releases a refresh task's held edits (`hold_sync`):
	 * refused until the refresh task's own approval check passes, then the post on this site
	 * gets the edits, the push carries them and later saves sync again (M4-T43).
	 *
	 * @covers TC-ANA-025d
	 */
	public function test_update_on_site_releases_held_refresh(): void {
		[ $mock, $id ] = $this->paired_site();
		$this->sign_in( 'administrator' );
		$task_id = $this->task_with_post( 'publish' );
		$target  = $this->add_target( $task_id, $id );
		$task    = $this->container()->get( TaskRepository::class )->get( $task_id );
		$post_id = (int) $task->post_id;
		$content = $this->container()->get( ContentService::class )->for_task( $task );
		$doc     = array(
			'type'    => 'doc',
			'content' => array(
				array(
					'type'    => 'paragraph',
					'content' => array(
						array(
							'type' => 'text',
							'text' => 'Refreshed for 2027.',
						),
					),
				),
			),
		);
		$this->container()->get( ContentRepository::class )->update(
			$content->id,
			array(
				'hold_sync' => 1,
				'doc'       => (string) wp_json_encode( $doc ),
			)
		);
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_content' => '<!-- wp:paragraph --><p>Old text.</p><!-- /wp:paragraph -->' ), array( 'ID' => $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test set-up.
		clean_post_cache( $post_id );
		$this->assertTrue( $this->call( 'GET', "/tasks/{$task_id}" )->get_data()['hold_sync'] );

		$runs = $this->container()->get( RunRepository::class );
		$run  = $runs->open_for_task( $task_id );
		if ( null !== $run ) {
			$runs->update( $run->id, array( 'gate_state' => Run::GATE_PENDING ) );
			$refused = $this->call( 'POST', "/tasks/{$task_id}/targets/{$target}/sync" );
			$this->assertSame( 403, $refused->get_status() );
			$this->assertSame( 'eorb_publish_gate', $refused->get_data()['code'] );
			$this->assertTrue( $this->container()->get( ContentRepository::class )->find_by_task( $task_id )->hold_sync );
			$this->assertStringContainsString( 'Old text.', (string) get_post( $post_id )->post_content );
			$runs->update( $run->id, array( 'gate_state' => Run::GATE_PASSED_IMPORTED ) );
		}

		$this->assertSame( 202, $this->call( 'POST', "/tasks/{$task_id}/targets/{$target}/sync" )->get_status() );
		$this->assertFalse( $this->container()->get( ContentRepository::class )->find_by_task( $task_id )->hold_sync );
		clean_post_cache( $post_id );
		$this->assertStringContainsString( 'Refreshed for 2027.', (string) get_post( $post_id )->post_content );
		$this->assertSame( 'publish', get_post_status( $post_id ) );
		$this->assertSame( 'live', $this->push( $target ) );
		$sent = $mock->requests_to( '/editorialorbit/v1/connector/publications' );
		$this->assertStringContainsString( 'Refreshed for 2027.', (string) wp_json_encode( end( $sent ) ) );
		$released = array_values( array_filter( $this->activity( $task_id ), static fn( array $a ): bool => 'task.refresh_released' === $a['action'] ) );
		$this->assertCount( 1, $released );
		$this->assertFalse( $this->call( 'GET', "/tasks/{$task_id}" )->get_data()['hold_sync'] );
	}

	/**
	 * AI search readiness "Structured data" counts each connected site the task goes to by the
	 * SEO plugin its last health check found (M4-T36).
	 *
	 * @covers TC-AI-012c
	 */
	public function test_geo_structured_data_reads_connected_sites(): void {
		[ , $id ] = $this->paired_site();
		$this->sign_in( 'administrator' );
		$task = $this->task_with_post( 'draft' );
		$this->add_target( $task, $id );
		$sites = $this->container()->get( \EditorialOrbit\Modules\Sites\SiteRepository::class );
		$here  = defined( 'WPSEO_VERSION' ) || defined( 'RANK_MATH_VERSION' );
		$check = function () use ( $task ): string {
			( new \EditorialOrbit\Modules\Governance\Checks\CheckResultsRepository() )->delete_for_task( $task );
			$data = $this->call( 'GET', "/tasks/{$task}/geo-score" )->get_data();
			return (string) array_column( $data['checks'], null, 'id' )['structured_data']['rating'];
		};

		$sites->update( $id, array( 'seo_plugin' => 'yoast' ) );
		$this->assertSame( $here ? 'pass' : 'improve', $check() );
		$sites->update( $id, array( 'seo_plugin' => null ) );
		$this->assertSame( $here ? 'improve' : 'fail', $check() );
	}

	/**
	 * The card label for every status (TC-HUB-010f).
	 *
	 * @covers TC-HUB-010f
	 */
	public function test_display_status_labels(): void {
		$make = static fn( string $status, array $overrides = array() ): PublishTarget => PublishTarget::from_row(
			array(
				'id'        => 1,
				'task_id'   => 1,
				'status'    => $status,
				'overrides' => (string) wp_json_encode( $overrides ),
			)
		);

		$this->assertSame( 'draft', $make( 'draft' )->display_status( true ) );
		$this->assertSame( 'scheduled_after_approval', $make( 'draft' )->display_status( false, true ) );
		$this->assertSame( 'scheduled_after_approval', $make( 'scheduled' )->display_status( false ) );
		$this->assertSame( 'scheduled', $make( 'scheduled' )->display_status( true ) );
		$this->assertSame( 'live', $make( 'live' )->display_status( true ) );
		$this->assertSame( 'failed', $make( 'failed' )->display_status( true ) );
		$this->assertSame( 'out_of_sync', $make( 'out_of_sync' )->display_status( true ) );
		$this->assertSame( 'removed', $make( 'removed' )->display_status( true ) );
		$this->assertSame( 'unscheduled', $make( 'draft', array( '_unscheduled' => true ) )->display_status( false ) );
	}

	/**
	 * A push goes live with its address; an unchanged hash is skipped; History names the site.
	 *
	 * @covers TC-HUB-013
	 */
	public function test_push_goes_live_and_unchanged_is_skipped(): void {
		[ $mock, $id ] = $this->paired_site();
		$this->sign_in( 'administrator' );
		$task   = $this->task_with_post( 'publish' );
		$target = $this->add_target( $task, $id );

		$this->assertSame( 202, $this->call( 'POST', "/tasks/{$task}/targets/{$target}/sync" )->get_status() );
		$this->assertSame( 'live', $this->push( $target ) );
		$card = $this->call( 'GET', "/tasks/{$task}/targets" )->get_data()[0];
		$this->assertSame( 'live', $card['display_status'] );
		$this->assertSame( 'https://blog.lumen.test/q4-pricing-explainer/', $card['permalink'] );
		$this->assertFalse( $card['needs_update'] );

		$this->assertSame( 'skipped', $this->push( $target ) );
		$this->assertCount( 1, $mock->requests_to( '/editorialorbit/v1/connector/publications' ) );

		$synced = array_values( array_filter( $this->activity( $task ), static fn( array $a ): bool => 'target.synced' === $a['action'] ) );
		$this->assertNotEmpty( $synced );
		$this->assertSame( 'Lumen Blog', json_decode( (string) $synced[0]['meta'], true )['site_name'] );
	}

	/**
	 * Five failed tries, then Failed, an Integration Health row and History; another site is
	 * unaffected.
	 *
	 * @covers TC-HUB-013b
	 */
	public function test_retries_then_fails(): void {
		[ $mock, $id ]   = $this->paired_site();
		[ $other, $oid ] = $this->paired_site( 'https://emea.lumen.test' );
		$this->sign_in( 'administrator' );
		$task   = $this->task_with_post( 'publish' );
		$target = $this->add_target( $task, $id );
		$fine   = $this->add_target( $task, $oid );

		$mock->unreachable = true;
		$tries             = count( SiteJobs::BACKOFF );
		for ( $attempt = 1; $attempt <= $tries; $attempt++ ) {
			$this->assertSame( 'retry', $this->push( $target, 'upsert', $attempt ) );
		}
		$this->assertSame( 'failed', $this->push( $target, 'upsert', count( SiteJobs::BACKOFF ) + 1 ) );
		$this->assertSame( 'live', $this->push( $fine ) );

		$cards = $this->call( 'GET', "/tasks/{$task}/targets" )->get_data();
		$this->assertSame( 'failed', $cards[0]['display_status'] );
		$this->assertNotEmpty( $cards[0]['last_error'] );
		$this->assertSame( 'live', $cards[1]['display_status'] );

		$errors = $this->call( 'GET', '/integration-errors' )->get_data();
		$this->assertContains( 'site_unreachable', array_column( $errors, 'code' ) );
		$this->assertContains( 'target.failed', array_column( $this->activity( $task ), 'action' ) );
		unset( $other );
	}

	/**
	 * Approval reset: scheduled copies are taken back and say so.
	 *
	 * @covers TC-HUB-013c
	 */
	public function test_approval_reset_unschedules(): void {
		[ $mock, $id ] = $this->paired_site();
		$this->sign_in( 'administrator' );
		$task = $this->task_with_post( 'future' );
		$post = (int) $this->container()->get( TaskRepository::class )->get( $task )?->post_id;
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ), array( 'ID' => $post ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test set-up.
		clean_post_cache( $post );
		$target = $this->add_target( $task, $id );
		$this->assertSame( 'scheduled', $this->push( $target ) );

		$taskobj = $this->container()->get( TaskRepository::class )->get( $task );
		$this->assertNotNull( $taskobj );
		$this->assertSame( 1, $this->container()->get( PublishTargetService::class )->queue_unschedule( $taskobj ) );
		$this->assertSame( 'draft', $this->push( $target, 'unschedule' ) );
		$this->assertSame( 'draft', $mock->posts[ 'pt_' . $target ]['status'] ?? null );

		$wpdb->update( $wpdb->posts, array( 'post_status' => 'eorb-in-review' ), array( 'ID' => $post ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the task went back to review.
		clean_post_cache( $post );
		$card = $this->call( 'GET', "/tasks/{$task}/targets" )->get_data()[0];
		$this->assertSame( 'unscheduled', $card['display_status'] );
	}

	/**
	 * Update on site needs `eorb_publish`.
	 *
	 * @covers TC-HUB-013d
	 */
	public function test_authors_cannot_update_on_site(): void {
		[ , $id ] = $this->paired_site();
		$this->sign_in( 'administrator' );
		$task   = $this->task_with_post( 'publish' );
		$target = $this->add_target( $task, $id );

		$author = $this->sign_in( 'author' );
		$this->container()->get( TaskRepository::class )->update( $task, array( 'assignee_id' => $author ) );
		$this->assertContains( $this->call( 'POST', "/tasks/{$task}/targets/{$target}/sync" )->get_status(), array( 403, 404 ) );
	}

	/**
	 * Overrides are kept, a canonical with a parameter that isn't allowed is refused, and Reset
	 * puts the task's value back.
	 *
	 * @covers TC-HUB-011
	 * @covers TC-HUB-011b
	 */
	public function test_overrides_canonical_and_reset(): void {
		[ , $id ] = $this->paired_site();
		$this->sign_in( 'administrator' );
		$task   = $this->task_with_post( 'publish' );
		$target = $this->add_target( $task, $id );

		$bad = $this->call(
			'PUT',
			"/tasks/{$task}/targets",
			array(
				'targets' => array(
					array(
						'site_id'   => $id,
						'overrides' => array( 'canonical' => 'https://emea.lumen.com/q4/?utm_source=x' ),
					),
				),
			)
		);
		$this->assertSame( 400, $bad->get_status() );
		$this->assertStringContainsString( 'Parameter not allowed', $bad->get_data()['data']['params']['targets[0].overrides.canonical'] );

		$ok = $this->call(
			'PUT',
			"/tasks/{$task}/targets",
			array(
				'targets' => array(
					array(
						'site_id'   => $id,
						'overrides' => array(
							'title'        => 'Preisgestaltung Q4',
							'slug'         => 'preise-q4',
							'author'       => 7,
							'scheduled_at' => '2026-11-12T08:00:00Z',
						),
					),
				),
			)
		);
		$this->assertSame( 200, $ok->get_status(), (string) wp_json_encode( $ok->get_data() ) );
		$card = $ok->get_data()[0];
		$this->assertSame( 'Preisgestaltung Q4', $card['effective']['title'] );
		$this->assertSame( '2026-11-12T08:00:00Z', $card['overrides']->scheduled_at );

		$this->container()->get( TaskRepository::class )->update( $task, array( 'title' => 'Pricing, explained' ) );
		$this->assertSame( 'Preisgestaltung Q4', $this->call( 'GET', "/tasks/{$task}/targets" )->get_data()[0]['effective']['title'] );

		$reset = $this->call(
			'PUT',
			"/tasks/{$task}/targets",
			array(
				'targets' => array(
					array(
						'site_id'   => $id,
						'overrides' => array( 'title' => null ),
					),
				),
			)
		);
		$this->assertSame( 'Pricing, explained', $reset->get_data()[0]['effective']['title'] );
		unset( $target );
	}

	/**
	 * A slug the site already uses: `409 eorb_slug_in_use` with a suggestion.
	 *
	 * @covers TC-HUB-011c
	 */
	public function test_slug_in_use(): void {
		[ $mock, $id ]                 = $this->paired_site();
		$mock->structure['canonicals'] = array(
			array(
				'post_id'   => 12,
				'remote_id' => null,
				'url'       => 'https://blog.lumen.test/pricing/',
			),
		);
		$this->sign_in( 'administrator' );
		$task = $this->task_with_post( 'publish' );
		$this->add_target( $task, $id );

		$taken = $this->call(
			'PUT',
			"/tasks/{$task}/targets",
			array(
				'targets' => array(
					array(
						'site_id'   => $id,
						'overrides' => array( 'slug' => 'pricing' ),
					),
				),
			)
		);
		$this->assertSame( 409, $taken->get_status() );
		$this->assertSame( 'eorb_slug_in_use', $taken->get_data()['code'] );
		$this->assertSame( 'pricing-2', $taken->get_data()['data']['suggested'] );
		$this->assertSame( 'Web address in use; it will be saved as pricing-2', $taken->get_data()['message'] );
	}

	/**
	 * The task's SEO fields go to the site, with this site's overrides on top.
	 *
	 * @covers TC-HUB-012
	 * @covers TC-HUB-012b
	 */
	public function test_seo_fields_and_overrides_reach_the_site(): void {
		[ $mock, $id ] = $this->paired_site();
		$this->sign_in( 'administrator' );
		$task    = $this->task_with_post( 'publish' );
		$content = $this->container()->get( ContentRepository::class )->find_by_task( $task );
		$this->assertNotNull( $content );
		$this->container()->get( ContentRepository::class )->update(
			$content->id,
			array(
				'seo' => (string) wp_json_encode(
					array(
						'title'         => 'Q4 pricing, explained',
						'description'   => 'How the new tiers work.',
						'focus_keyword' => 'pricing',
						'og'            => array( 'title' => 'Pricing' ),
					)
				),
			)
		);
		$this->call(
			'PUT',
			"/tasks/{$task}/targets",
			array(
				'targets' => array(
					array(
						'site_id'       => $id,
						'seo_overrides' => array(
							'title'     => 'Preise Q4',
							'canonical' => 'https://emea.lumen.com/preise/',
						),
					),
				),
			)
		);
		$target = (int) $this->call( 'GET', "/tasks/{$task}/targets" )->get_data()[0]['id'];

		$this->push( $target );
		$seo = $mock->posts[ 'pt_' . $target ]['seo'];
		$this->assertSame( 'Preise Q4', $seo['title'] );
		$this->assertSame( 'How the new tiers work.', $seo['description'] );
		$this->assertSame( 'pricing', $seo['focus_keyword'] );
		$this->assertSame( 'https://emea.lumen.com/preise/', $seo['canonical'] );
		$this->assertSame( 'Pricing', $seo['og']['title'] );
	}

	/**
	 * Remove: "Unpublish it there" sends an unpublish, "Leave the post" sends nothing; `remote`
	 * is required; both are logged.
	 *
	 * @covers TC-HUB-010d
	 */
	public function test_remove_keep_or_unpublish(): void {
		[ $mock, $id ]   = $this->paired_site();
		[ $other, $oid ] = $this->paired_site( 'https://emea.lumen.test' );
		$this->sign_in( 'administrator' );
		$task  = $this->task_with_post( 'publish' );
		$first = $this->add_target( $task, $id );
		$keep  = $this->add_target( $task, $oid );
		$this->push( $first );
		$this->push( $keep );

		$this->assertSame( 400, $this->call( 'DELETE', "/tasks/{$task}/targets/{$first}" )->get_status() );
		$this->assertSame( 200, $this->call( 'DELETE', "/tasks/{$task}/targets/{$first}", array( 'remote' => 'unpublish' ) )->get_status() );
		$this->assertSame( 200, $this->call( 'DELETE', "/tasks/{$task}/targets/{$keep}", array( 'remote' => 'keep' ) )->get_status() );

		$this->assertSame( 'draft', $this->push( $first, 'unpublish' ) );
		$this->assertSame( 'draft', $mock->posts[ 'pt_' . $first ]['status'] );
		$this->assertSame( 'publish', $other->posts[ 'pt_' . $keep ]['status'] );

		$removed = array_values( array_filter( $this->activity( $task ), static fn( array $a ): bool => 'target.removed' === $a['action'] ) );
		$this->assertCount( 2, $removed );
		$this->assertSame( array( 'keep', 'unpublish' ), array_values( array_unique( array_map( static fn( array $a ): string => (string) json_decode( (string) $a['meta'], true )['remote'], array_reverse( $removed ) ) ) ) );
	}

	/**
	 * Staging and production are separate targets; Update on site queues only the one clicked.
	 *
	 * @covers TC-HUB-017c
	 */
	public function test_only_the_clicked_target_is_queued(): void {
		[ , $staging ]    = $this->paired_site( 'https://staging.lumen.test', 'staging' );
		[ , $production ] = $this->paired_site( 'https://emea.lumen.test' );
		$this->sign_in( 'administrator' );
		$task = $this->task_with_post( 'publish' );
		$one  = $this->add_target( $task, $staging );
		$two  = $this->add_target( $task, $production );

		$cards = $this->call( 'GET', "/tasks/{$task}/targets" )->get_data();
		$this->assertSame( 'staging', $cards[0]['site']['environment'] );

		$this->assertSame( 202, $this->call( 'POST', "/tasks/{$task}/targets/{$one}/sync" )->get_status() );
		$jobs = $this->container()->get( JobScheduler::class );
		if ( $jobs->is_ready() ) {
			$this->assertNotEmpty( $jobs->pending( SiteJobs::PUSH, array( 'target_id' => $one ), SiteJobs::MODULE ) );
			$this->assertSame( array(), $jobs->pending( SiteJobs::PUSH, array( 'target_id' => $two ), SiteJobs::MODULE ) );
		}
	}

	/**
	 * Own image for this site: the override needs alt text; the payload marks it overridden.
	 *
	 * @covers TC-WF-042c
	 */
	public function test_featured_image_override_needs_alt(): void {
		[ $mock, $id ] = $this->paired_site();
		$this->sign_in( 'administrator' );
		$task  = $this->task_with_post( 'publish' );
		$image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$this->add_target( $task, $id );

		$no_alt = $this->call(
			'PUT',
			"/tasks/{$task}/targets",
			array(
				'targets' => array(
					array(
						'site_id'   => $id,
						'overrides' => array( 'featured_media' => $image ),
					),
				),
			)
		);
		$this->assertSame( 400, $no_alt->get_status() );
		$this->assertArrayHasKey( 'targets[0].overrides.featured_alt', $no_alt->get_data()['data']['params'] );

		$ok   = $this->call(
			'PUT',
			"/tasks/{$task}/targets",
			array(
				'targets' => array(
					array(
						'site_id'   => $id,
						'overrides' => array(
							'featured_media' => $image,
							'featured_alt'   => 'Rapeseed in bloom',
						),
					),
				),
			)
		);
		$card = $ok->get_data()[0];
		$this->assertTrue( $card['effective']['featured_overridden'] );
		$this->assertNotEmpty( $card['effective']['featured_thumb_url'] );

		$this->push( (int) $card['id'] );
		$sent = $mock->posts[ 'pt_' . $card['id'] ]['featured_image'];
		$this->assertSame( $image, $sent['master_attachment_id'] );
		$this->assertTrue( $sent['overridden'] );
		$this->assertSame( 'Rapeseed in bloom', $sent['alt'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $sent['sha256'] );
		$this->assertSame( 'image/jpeg', get_post_mime_type( $image ) );
		$this->assertStringEndsWith( '.jpg', (string) $mock->posts[ 'pt_' . $card['id'] ]['seo']['og']['image'] );
	}

	/**
	 * Add a target and return its ID.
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
	 * A task's activity rows.
	 *
	 * @param int $task Task.
	 * @return list<array<string, mixed>>
	 */
	private function activity( int $task ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT action, meta FROM %i WHERE task_id = %d ORDER BY id', $wpdb->prefix . 'eorb_activity', $task ), ARRAY_A );
	}

	/**
	 * A site's activity rows.
	 *
	 * @param int $site Site.
	 * @return list<array<string, mixed>>
	 */
	private function site_activity( int $site ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT action, meta FROM %i WHERE object_type = 'site' AND object_id = %d ORDER BY id", $wpdb->prefix . 'eorb_activity', $site ), ARRAY_A );
	}
}
