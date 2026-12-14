<?php
/**
 * Staging never publishes to production, and copies and moves of the main site: the main
 * site's half (M2-T53, M2-T54, M2-T52's Pro part).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sites;

use EditorialOrbit\Core\Instance\InstanceService;
use EditorialOrbit\Modules\Sites\InstanceHooks;
use EditorialOrbit\Modules\Sites\Jobs\SitesJobRunner;
use EditorialOrbit\Modules\Sites\Site;
use EditorialOrbit\Modules\Sites\SiteRepository;
use EditorialOrbit\Modules\Sites\SitesSettings;
use EditorialOrbit\Modules\Sites\Targets\PublishTargetRepository;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\Headers;

/**
 * EO-HUB-019, EO-HUB-020, EO-CORE-019.
 */
final class StagingAndMovesTest extends SitesTestCase {

	/**
	 * A staging main site sends nothing to a production site: the target is blocked, the site
	 * gets no request, and Connection problems has `environment_blocked`.
	 *
	 * @covers TC-HUB-019
	 * @covers TC-HUB-019b
	 */
	public function test_staging_main_site_does_not_send_to_production(): void {
		[ $blog, , $task, $target ] = $this->target_on( 'production' );
		$this->environment( 'staging' );

		$this->assertSame( 'blocked', $this->push( $target ) );
		$this->assertSame( array(), $blog->requests_to( '/editorialorbit/v1/connector/publications' ) );

		$this->sign_in( 'administrator' );
		$card = $this->call( 'GET', "/tasks/{$task}/targets" )->get_data()[0];
		$this->assertSame( 'blocked_environment', $card['display_status'] );
		$sync = $this->call( 'POST', "/tasks/{$task}/targets/{$target}/sync" );
		$this->assertSame( 409, $sync->get_status() );
		$this->assertSame( 'eorb_staging_to_production', $sync->get_data()['code'] );
		$this->assertContains( 'environment_blocked', array_column( $this->call( 'GET', '/integration-errors' )->get_data(), 'code' ) );
	}

	/**
	 * A staging main site publishes to staging and development sites as usual.
	 *
	 * @covers TC-HUB-019c
	 */
	public function test_staging_to_staging_works(): void {
		[ , , , $target ] = $this->target_on( 'staging' );
		$this->environment( 'staging' );

		$this->assertSame( 'live', $this->push( $target ) );
	}

	/**
	 * The site's own report wins over the Add site choice; an older connector that reports
	 * nothing is judged by the Add site choice.
	 *
	 * @covers TC-HUB-019j
	 * @covers TC-HUB-019h
	 */
	public function test_reported_environment_wins_and_old_connectors_use_the_choice(): void {
		[ , $id, , $target ] = $this->target_on( 'production', 'staging' );
		$this->environment( 'staging' );
		$this->assertSame( 'blocked', $this->push( $target ), 'Added as Staging, reports production.' );

		$sites = $this->container()->get( SiteRepository::class );
		$sites->update(
			$id,
			array(
				'environment'          => 'production',
				'environment_reported' => null,
			)
		);
		$this->assertTrue( $sites->find( $id )?->is_connected() );
		$this->assertSame( 'blocked', $this->push( $target ), 'No report: the Add site choice.' );
	}

	/**
	 * Every request carries the main site's environment and install ID; a site that refuses a
	 * staging main site blocks the target too.
	 *
	 * @covers TC-HUB-019k
	 * @covers TC-HUB-019f
	 */
	public function test_identity_headers_and_site_refusal(): void {
		[ $blog, , , $target ] = $this->target_on( 'staging' );
		$this->environment( 'staging' );
		$this->assertSame( 'live', $this->push( $target ) );

		$sent = $blog->requests_to( '/editorialorbit/v1/connector/publications' )[0]['headers'];
		$this->assertSame( 'staging', Headers::get( $sent, 'X-EO-Environment' ) );
		$this->assertNotEmpty( Headers::get( $sent, 'X-EO-Install-Id' ) );

		$blog->refuse_staging = true;
		$this->container()->get( PublishTargetRepository::class )->update( $target, array( 'content_hash' => null ) );
		$this->assertSame( 'blocked', $this->push( $target ) );
	}

	/**
	 * After "This is the new home" every connected site is told and asked to approve; until it
	 * does, Connection problems has `repair_approval_pending`, which clears once approved.
	 *
	 * @covers TC-HUB-020h
	 * @covers TC-HUB-020k
	 * @covers TC-HUB-020l
	 */
	public function test_move_is_announced_and_approval_is_polled(): void {
		[ $blog, $id ] = $this->paired_site();
		$hooks         = $this->container()->get( InstanceHooks::class );
		$hooks->marked( 'moved', array( 'url' => 'https://lumen.test' ), array( 'url' => 'https://lumenhq.test' ) );

		$this->assertTrue( (bool) ( $this->container()->get( SiteRepository::class )->find( $id )?->capabilities['move_pending'] ?? false ) );
		$payload = array(
			'site_ids' => array( $id ),
			'old_url'  => 'https://lumen.test',
			'new_url'  => 'https://lumenhq.test',
		);
		$this->assertSame( 1, $hooks->notify( $payload ) );
		$sent = json_decode( $blog->requests_to( '/editorialorbit/v1/connector/master-moved' )[0]['body'], true );
		$this->assertSame( 'https://lumenhq.test', $sent['new_url'] );

		$blog->move_pending = true;
		$this->container()->get( SitesJobRunner::class )->health_poll();
		$this->sign_in( 'administrator' );
		$this->assertContains( 'repair_approval_pending', array_column( $this->call( 'GET', '/integration-errors' )->get_data(), 'code' ) );

		$blog->move_pending = false;
		$this->container()->get( SitesJobRunner::class )->health_poll();
		$this->assertNotContains( 'repair_approval_pending', array_column( $this->call( 'GET', '/integration-errors' )->get_data(), 'code' ) );
		$this->assertArrayNotHasKey( 'move_pending', $this->container()->get( SiteRepository::class )->find( $id )?->capabilities ?? array() );
	}

	/**
	 * "This is a copy": the copy forgets its main-site keys and pairings, without telling the
	 * sites (they still trust the original).
	 *
	 * @covers TC-CORE-019b
	 * @covers TC-CORE-019m
	 */
	public function test_a_copy_forgets_its_pairings(): void {
		[ $blog, $id ] = $this->paired_site();
		$settings      = $this->container()->get( SitesSettings::class );
		$master_id     = $settings->master_id();
		$before        = count( $blog->requests );

		$this->container()->get( InstanceHooks::class )->marked( 'copy', array(), array() );

		$this->assertArrayNotHasKey( 'master_keys', $settings->all() );
		$this->assertNotSame( $master_id, $settings->master_id() );
		$site = $this->container()->get( SiteRepository::class )->find( $id );
		$this->assertSame( Site::STATUS_REVOKED, $site?->status );
		$this->assertNull( $site?->key_id );
		$this->assertCount( $before, $blog->requests, 'Nothing was sent.' );
	}

	/**
	 * Safe mode's paused-work count includes the connected sites; Pause claims the page banner
	 * only when nothing more severe does (R62c).
	 */
	public function test_paused_counts_and_page_banner(): void {
		$this->paired_site();
		$hooks = $this->container()->get( InstanceHooks::class );
		$this->assertSame( 1, $hooks->paused_counts( array( 'connected_sites' => 0 ) )['connected_sites'] );

		$this->assertNull( $hooks->page_banner( null ) );
		$this->container()->get( SitesSettings::class )->update( array( 'paused' => array( 'on' => true ) ) );
		$this->assertSame( 'pause', $hooks->page_banner( null ) );
		$this->assertSame( 'instance', $hooks->page_banner( 'instance' ) );
	}

	/**
	 * A paired site in an environment with a live-ready target.
	 *
	 * @param string $reported    What the site reports.
	 * @param string $environment What Add site chose.
	 * @return array{0: MockSite, 1: int, 2: int, 3: int}
	 */
	private function target_on( string $reported, string $environment = 'production' ): array {
		[ $mock, $id ] = $this->paired_site( 'https://blog.lumen.test', $environment );
		$mock->health  = array( 'environment' => $reported );
		$site          = $this->container()->get( SiteRepository::class )->find( $id );
		$this->assertNotNull( $site );
		$outcome = $this->container()->get( \EditorialOrbit\Modules\Sites\SiteService::class )->check_health( $site );
		$this->assertSame( 'ok', $outcome['kind'], (string) wp_json_encode( $outcome ) );
		$this->sign_in( 'administrator' );
		$task = $this->task_with_post( 'publish' );
		$put  = $this->call( 'PUT', "/tasks/{$task}/targets", array( 'targets' => array( array( 'site_id' => $id ) ) ) );
		$this->assertSame( 200, $put->get_status(), (string) wp_json_encode( $put->get_data() ) );
		$target = (int) $this->container()->get( PublishTargetRepository::class )->find_for_site( $task, $id )?->id;

		return array( $mock, $id, $task, $target );
	}

	/**
	 * Force this site's environment.
	 *
	 * @param string $environment Environment.
	 */
	private function environment( string $environment ): void {
		// Recorded as this environment too, so the clone check doesn't see a change (safe mode).
		$service                      = $this->container()->get( InstanceService::class );
		$stored                       = $service->ensure();
		$stored['environment']        = $environment;
		$stored['environment_pinned'] = true;
		update_option( 'eorb_instance', $stored );
		add_filter( 'eorb_instance_environment', static fn(): string => $environment, 99 );
		$this->assertFalse( $service->in_safe_mode() );
	}
}
