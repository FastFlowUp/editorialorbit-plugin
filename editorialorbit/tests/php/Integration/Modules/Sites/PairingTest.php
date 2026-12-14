<?php
/**
 * Add, pair, re-pair and remove sites, with the plan's limit (M2-T33, M2-T34).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sites;

use EditorialOrbit\Modules\Sites\Schema;
use EditorialOrbit\Modules\Sites\Site;
use EditorialOrbit\Modules\Sites\SiteRepository;
use EditorialOrbit\Modules\Sites\Targets\PublishTargetRepository;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\KeyPair;

/**
 * EO-HUB-006, EO-HUB-008, EO-HUB-001 (main site's half), R47c.
 */
final class PairingTest extends SitesTestCase {

	/**
	 * The module's tables exist at their version and this site is the first row.
	 *
	 * @covers TC-HUB-006
	 */
	public function test_tables_and_the_main_site_row_exist(): void {
		$this->assertSame( array(), ( new Schema() )->missing() );
		$this->assertSame( Schema::VERSION, (int) get_option( Schema::VERSION_OPTION ) );

		$this->sign_in( 'administrator' );
		$list = $this->call( 'GET', '/sites' );
		$this->assertSame( 200, $list->get_status() );
		$first = $list->get_data()[0];
		$this->assertTrue( $first['is_local'] );
		$this->assertSame( 'working', $first['health_state'] );
		$this->assertSame( '0/unlimited', $list->get_headers()['X-EO-Site-Limit'] );
	}

	/**
	 * Add site answers a single-use code valid 10 minutes and a connect link; the row waits.
	 *
	 * @covers TC-HUB-008
	 */
	public function test_add_site_gives_a_code_and_a_connect_link(): void {
		$this->sign_in( 'administrator' );
		$added = $this->call(
			'POST',
			'/sites',
			array(
				'url'         => 'https://blog.lumen.test/',
				'name'        => 'Lumen Blog',
				'environment' => 'production',
			)
		);

		$this->assertSame( 201, $added->get_status() );
		$data = $added->get_data();
		$this->assertSame( 'https://blog.lumen.test', $data['site']['url'] );
		$this->assertSame( 'waiting', $data['site']['health_state'] );
		$this->assertStringContainsString( 'page=editorialorbit-connector&eorb_pair=', $data['pairing']['connect_url'] );
		$expires = strtotime( $data['pairing']['expires_at'] );
		$this->assertEqualsWithDelta( time() + 600, $expires, 5 );
	}

	/**
	 * The site completes pairing through the signed route; the row is paired with its key,
	 * UUID, REST root, versions and SEO plugin. A spent code is refused.
	 *
	 * @covers TC-HUB-008b
	 * @covers TC-HUB-001
	 */
	public function test_pairing_completes_and_a_code_works_once(): void {
		$this->sign_in( 'administrator' );
		$added = $this->call( 'POST', '/sites', array( 'url' => 'https://blog.lumen.test' ) );
		$code  = $added->get_data()['pairing']['code'];

		$mock = new MockSite();
		$mock->install();
		$this->mocks[] = $mock;
		$paired        = $mock->pair( $code );

		$this->assertSame( 200, $paired->get_status() );
		$this->assertArrayHasKey( 'X-EO-Signature', $paired->get_headers(), 'The main site signs its answer.' );
		$site = $this->container()->get( SiteRepository::class )->find( (int) $added->get_data()['site']['id'] );
		$this->assertNotNull( $site );
		$this->assertSame( Site::STATUS_PAIRED, $site->status );
		$this->assertSame( KeyPair::key_id( $mock->keys->public_key ), $site->key_id );
		$this->assertSame( $mock->uuid, $site->site_uuid );
		$this->assertSame( 'yoast', $site->seo_plugin );
		$this->assertSame( 'blog-bot', $site->capabilities['acts_as']['name'] );

		$again = $mock->pair( $code );
		$this->assertSame( 400, $again->get_status() );
		$this->assertSame( 'eorb_pairing_used', $again->get_data()['code'] );
	}

	/**
	 * Re-pair issues a new code; the new key replaces the old one (TC-HUB-001j, master side).
	 *
	 * @covers TC-HUB-001j
	 */
	public function test_repair_replaces_the_key(): void {
		[ $mock, $id ] = $this->paired_site();
		$this->sign_in( 'administrator' );
		$old = $this->container()->get( SiteRepository::class )->find( $id );

		$code = $this->call( 'POST', "/sites/{$id}/pairing-code" );
		$this->assertSame( 200, $code->get_status() );

		$second = new MockSite( 'https://blog.lumen.test', 'blog-second-key' );
		$second->install();
		$this->mocks[] = $second;
		$this->assertSame( 200, $second->pair( $code->get_data()['code'] )->get_status() );

		$new = $this->container()->get( SiteRepository::class )->find( $id );
		$this->assertNotSame( $old?->key_id, $new?->key_id );
		$this->assertNull( $this->container()->get( SiteRepository::class )->find_by_key_id( (string) $old?->key_id ) );
		unset( $mock );
	}

	/**
	 * Writes need `eorb_manage_integrations`; others get the picker shape.
	 *
	 * @covers TC-HUB-008e
	 */
	public function test_editors_and_authors_get_the_picker_only(): void {
		[ , $id ] = $this->paired_site();

		foreach ( array( 'editor', 'author' ) as $role ) {
			$this->sign_in( $role );
			$this->assertSame( 403, $this->call( 'POST', '/sites', array( 'url' => 'https://x.lumen.test' ) )->get_status() );
			$this->assertSame( 403, $this->call( 'PATCH', "/sites/{$id}", array( 'name' => 'X' ) )->get_status() );
			$this->assertSame( 403, $this->call( 'DELETE', "/sites/{$id}" )->get_status() );
		}

		$this->sign_in( 'editor' );
		$list = $this->call( 'GET', '/sites' );
		$this->assertSame( 200, $list->get_status() );
		$this->assertSame( array( 'id', 'name', 'icon_url', 'environment' ), array_keys( $list->get_data()[0] ) );
	}

	/**
	 * The same address twice: `409`.
	 *
	 * @covers TC-HUB-008f
	 */
	public function test_the_same_address_twice_is_refused(): void {
		$this->paired_site();
		$this->sign_in( 'administrator' );

		$again = $this->call( 'POST', '/sites', array( 'url' => 'http://www.blog.lumen.test/' ) );
		$this->assertSame( 409, $again->get_status() );
	}

	/**
	 * No limit on connected sites: quotas apply only to cloud services (ADR-024, R381).
	 */
	public function test_any_number_of_sites_can_be_added(): void {
		$this->sign_in( 'administrator' );
		$sites = $this->container()->get( SiteRepository::class );
		for ( $i = 1; $i <= 10; $i++ ) {
			$sites->create(
				array(
					'url'    => "https://s{$i}.lumen.com",
					'status' => Site::STATUS_PAIRED,
				)
			);
		}

		$added = $this->call( 'POST', '/sites', array( 'url' => 'https://eleven.lumen.com' ) );
		$this->assertSame( 201, $added->get_status(), (string) wp_json_encode( $added->get_data() ) );
		$this->assertSame( '11/unlimited', $this->call( 'GET', '/sites' )->get_headers()['X-EO-Site-Limit'] );
	}

	/**
	 * Remove: the site is told, targets are removed, the main site's row can't be removed.
	 *
	 * @covers TC-HUB-008d
	 * @covers TC-HUB-001e
	 */
	public function test_remove_tells_the_site_and_removes_targets(): void {
		[ $mock, $id ] = $this->paired_site();
		$this->sign_in( 'administrator' );
		$task = $this->task_with_post( 'publish' );
		$this->call( 'PUT', "/tasks/{$task}/targets", array( 'targets' => array( array( 'site_id' => $id ) ) ) );

		$removed = $this->call( 'DELETE', "/sites/{$id}" );
		$this->assertSame( 200, $removed->get_status() );
		$this->assertTrue( $removed->get_data()['revoked'] );
		$this->assertSame( 1, $removed->get_data()['targets_removed'] );
		$this->assertCount( 1, $mock->requests_to( '/editorialorbit/v1/connector/revoke' ) );
		$this->assertSame( array(), $this->container()->get( PublishTargetRepository::class )->for_task( $task ) );
		$this->assertSame( Site::STATUS_REMOVED, $this->container()->get( SiteRepository::class )->find( $id )?->status );

		$local = $this->container()->get( SiteRepository::class )->local();
		$this->assertSame( 409, $this->call( 'DELETE', '/sites/' . (int) $local?->id )->get_status() );
	}

	/**
	 * A removed site added again starts fresh: no "Last updated" from its first connection.
	 *
	 * @covers TC-HUB-008d
	 */
	public function test_a_site_added_again_forgets_when_it_last_answered(): void {
		[ , $id ] = $this->paired_site();
		$sites    = $this->container()->get( SiteRepository::class );
		$sites->update(
			$id,
			array(
				'last_seen_at' => '2026-11-01 09:00:00',
				'last_sync_at' => '2026-11-01 09:00:00',
			)
		);
		$this->sign_in( 'administrator' );
		$this->assertSame( 200, $this->call( 'DELETE', "/sites/{$id}" )->get_status() );

		$again = $this->call( 'POST', '/sites', array( 'url' => 'https://blog.lumen.test' ) );
		$this->assertSame( 201, $again->get_status(), (string) wp_json_encode( $again->get_data() ) );
		$this->assertSame( $id, (int) $again->get_data()['site']['id'] );
		$this->assertNull( $again->get_data()['site']['last_seen_at'] );
		$this->assertNull( $again->get_data()['site']['last_sync_at'] );

		$site = $sites->find( $id );
		$this->assertNull( $site?->last_seen_at );
		$this->assertNull( $site?->last_sync_at );
	}

	/**
	 * A site revokes from its side: the main site forgets the key and logs a problem.
	 *
	 * @covers TC-HUB-001d
	 */
	public function test_a_site_revoking_forgets_its_key(): void {
		[ $mock, $id ] = $this->paired_site();

		$answer = $mock->revoke();
		$this->assertSame( 200, $answer->get_status() );
		$site = $this->container()->get( SiteRepository::class )->find( $id );
		$this->assertSame( Site::STATUS_REVOKED, $site?->status );
		$this->assertNull( $site?->key_id );

		$this->sign_in( 'administrator' );
		$codes = array_column( $this->call( 'GET', '/integration-errors' )->get_data(), 'code' );
		$this->assertContains( 'site_unpaired', $codes );
	}
}
