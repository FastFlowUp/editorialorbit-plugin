<?php
/**
 * One main site per connected site; switching needs the site admin's approval (EO-HUB-020,
 * M2-T54): the site side.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\ConnectedSite;

use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Http\Endpoint;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Pairing\MainSiteSwitch;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Receive\PublicationReceiver;
use EditorialOrbit\ConnectorCore\Tests\Mocks\Master\MockMaster;

/**
 * A code from another main site waits for a decision; the current main site's move waits for
 * approval; nothing is ever paired with two main sites.
 */
final class MainSiteSwitchTest extends IntegrationTestCase {

	/**
	 * The second main site, Lumen Labs.
	 *
	 * @var MockMaster
	 */
	private MockMaster $labs;

	public function set_up(): void {
		parent::set_up();
		$this->labs = new MockMaster( 'labs', 'https://labs.lumen.test' );
		$this->add( 'pre_http_request', $this->labs->install(), 10 );
	}

	/**
	 * Paste a Labs code on a site paired with Lumen.
	 *
	 * @return array<string, mixed> The pair answer.
	 */
	private function paste_labs_code(): array {
		wp_set_current_user( $this->admin );
		$result = $this->connector->pairing->pair( $this->labs->issue_code( 1 ), $this->bot );
		wp_set_current_user( 0 );
		$this->assertIsArray( $result );

		return $result;
	}

	/**
	 * A post the current main site sent.
	 */
	private function lumen_post(): int {
		$response = $this->signed( 'PUT', '/connector/publications/pt_01', array(), $this->payload() );
		$this->assertContains( $response->get_status(), array( 200, 201 ) );

		return (int) $response->get_data()['post_id'];
	}

	/**
	 * Pairing doesn't run; the switch waits with the code's hash (never the raw code), the new
	 * main site's details and a badge; exactly one pairing exists.
	 *
	 * @covers TC-HUB-020
	 * @covers TC-HUB-020n
	 */
	public function test_a_code_from_another_main_site_waits_for_the_admin(): void {
		$this->pair();
		$this->lumen_post();
		$code   = $this->labs->issue_code( 1 );
		$result = $this->paste_labs_code();

		$this->assertFalse( $result['paired'] );
		$this->assertTrue( $result['switch_pending'] );
		$this->assertSame( 'https://lumen.test', $this->connector->settings->pairing()['master_url'] );
		$this->assertSame( array(), $this->labs->requests_to( Endpoint::MASTER_PAIR_COMPLETE ) );

		$pending = $this->connector->settings->get( MainSiteSwitch::SETTING );
		foreach ( array( 'code_hash', 'master_id', 'master_url', 'master_name', 'master_environment', 'received_at' ) as $key ) {
			$this->assertArrayHasKey( $key, $pending );
		}
		$this->assertStringNotContainsString( $code, (string) wp_json_encode( get_option( 'eorb_settings_sites' ) ) );

		$view = $this->as_user( $this->admin, 'GET', '/pairing/switch' )->get_data()['pending'];
		$this->assertSame( 'switch', $view['type'] );
		$this->assertSame( 1, $view['current']['posts'] );
		$this->assertSame( 'https://labs.lumen.test', $view['new']['url'] );
		$this->assertTrue( $this->as_user( $this->admin, 'GET', '/pairing' )->get_data()['switch_pending'] );

		// Lumen still pushes.
		$this->assertContains( $this->signed( 'PUT', '/connector/publications/pt_02', array(), $this->payload( array( 'remote_id' => 'pt_02' ) ) )->get_status(), array( 200, 201 ) );
	}

	/**
	 * Switch: Labs pairs, Lumen is told (best effort), Lumen's posts keep their content but lose
	 * their link, both are logged, and Lumen's next push is refused.
	 *
	 * @covers TC-HUB-020c
	 */
	public function test_switch_pairs_the_new_main_site_and_unlinks_the_old(): void {
		$this->pair();
		$post = $this->lumen_post();
		$this->paste_labs_code();

		$response = $this->as_user( $this->admin, 'POST', '/pairing/switch', array( 'decision' => 'switch' ) );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertTrue( $response->get_data()['old_master_notified'] );
		$this->assertSame( 'https://labs.lumen.test', $this->connector->settings->pairing()['master_url'] );
		$this->assertCount( 1, $this->master->requests_to( Endpoint::MASTER_REVOKE ) );
		$origin = json_decode( (string) get_post_meta( $post, PublicationReceiver::META_ORIGIN, true ), true );
		$this->assertArrayHasKey( 'previous', $origin );
		$this->assertSame( '', get_post_meta( $post, PublicationReceiver::META_REMOTE_ID, true ) );
		$this->assertNotEmpty( get_post( $post )->post_content );
		$this->assertNotEmpty( $this->connector->log->find( 'hub.master_switched' ) );
		$this->assertNull( $this->connector->pairing->switches()->pending() );

		$this->assertSame( 401, $this->signed( 'PUT', '/connector/publications/pt_03', array(), $this->payload( array( 'remote_id' => 'pt_03' ) ) )->get_status() );
	}

	/**
	 * The old main site can't be told: the switch still completes.
	 *
	 * @covers TC-HUB-020e
	 */
	public function test_switch_completes_when_the_old_main_site_is_unreachable(): void {
		$this->pair();
		$this->paste_labs_code();
		$this->master->unreachable = true;

		$response = $this->as_user( $this->admin, 'POST', '/pairing/switch', array( 'decision' => 'switch' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $response->get_data()['old_master_notified'] );
		$this->assertSame( 'https://labs.lumen.test', $this->connector->settings->pairing()['master_url'] );
	}

	/**
	 * The new main site can't be reached: nothing changes.
	 *
	 * @covers TC-HUB-020f
	 */
	public function test_nothing_changes_when_the_new_main_site_is_unreachable(): void {
		$this->pair();
		$this->paste_labs_code();
		$this->labs->unreachable = true;

		$response = $this->as_user( $this->admin, 'POST', '/pairing/switch', array( 'decision' => 'switch' ) );

		$this->assertSame( 502, $response->get_status() );
		$this->assertSame( "Couldn't reach labs.lumen.test. Nothing changed. You're still connected to lumen.test.", $response->get_data()['message'] );
		$this->assertSame( 'https://lumen.test', $this->connector->settings->pairing()['master_url'] );
		$this->assertNotNull( $this->connector->pairing->switches()->pending() );
	}

	/**
	 * Keep: nothing changes, the code is spent, the badge goes.
	 *
	 * @covers TC-HUB-020g
	 */
	public function test_keep_spends_the_code(): void {
		$this->pair();
		$code = $this->labs->issue_code( 1 );
		wp_set_current_user( $this->admin );
		$this->connector->pairing->pair( $code, $this->bot );

		$response = $this->as_user( $this->admin, 'POST', '/pairing/switch', array( 'decision' => 'keep' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'https://lumen.test', $this->connector->settings->pairing()['master_url'] );
		$this->assertNotEmpty( $this->connector->log->find( 'hub.switch_refused' ) );
		$this->assertFalse( $this->as_user( $this->admin, 'GET', '/pairing' )->get_data()['switch_pending'] );

		wp_set_current_user( $this->admin );
		$again = $this->connector->pairing->pair( $code, $this->bot );
		$this->assertWPError( $again );
		$this->assertSame( 'eorb_pairing_used', $again->get_error_code() );
	}

	/**
	 * The main site moved: a signed `master-moved` waits for approval; pushes get `409` until
	 * then; Not now keeps it pending; approving takes the new address and the status says so.
	 *
	 * @covers TC-HUB-020h
	 * @covers TC-HUB-020k
	 * @covers TC-HUB-020l
	 */
	public function test_a_moved_main_site_waits_for_approval(): void {
		$this->pair();
		$identity = $this->master->master_identity();
		$move     = array(
			'master_id'   => $identity['master_id'],
			'old_url'     => 'https://lumen.test',
			'new_url'     => 'https://lumenhq.test',
			'install_id'  => 'b5f0c0de-0000-4000-8000-000000000001',
			'environment' => 'production',
		);

		$response = $this->signed( 'POST', '/connector/master-moved', array(), $move );
		$this->assertSame( 202, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( 'pending' => true ), $response->get_data() );
		$this->assertSame( 'moved', $this->connector->pairing->switches()->pending()['type'] );

		$push = $this->signed( 'PUT', '/connector/publications/pt_01', array(), $this->payload() );
		$this->assertSame( 409, $push->get_status() );
		$this->assertSame( 'eorb_master_move_pending', $push->get_data()['code'] );
		$this->assertSame( array( 'pending' => true ), $this->signed( 'GET', '/connector/master-moved/status' )->get_data() );

		$this->as_user( $this->admin, 'POST', '/pairing/switch', array( 'decision' => 'not_now' ) );
		$this->assertTrue( $this->connector->pairing->switches()->move_pending() );

		$approve = $this->as_user( $this->admin, 'POST', '/pairing/switch', array( 'decision' => 'approve_move' ) );
		$this->assertSame( 200, $approve->get_status() );
		$this->assertSame( 'https://lumenhq.test', $this->connector->settings->pairing()['master_url'] );
		$this->assertNotEmpty( $this->connector->log->find( 'hub.master_moved' ) );
		$status = $this->signed( 'GET', '/connector/master-moved/status' )->get_data();
		$this->assertFalse( $status['pending'] );
		$this->assertArrayHasKey( 'approved_at', $status );
		$this->assertContains( $this->signed( 'PUT', '/connector/publications/pt_01', array(), $this->payload() )->get_status(), array( 200, 201 ) );
	}

	/**
	 * A move signed by another main site's key, unsigned, or tampered is refused; nothing is
	 * stored.
	 *
	 * @covers TC-HUB-020i
	 */
	public function test_forged_moves_are_refused(): void {
		$this->pair();
		$route = '/editorialorbit/v1/connector/master-moved';
		$body  = array(
			'master_id' => $this->master->master_identity()['master_id'],
			'old_url'   => 'https://lumen.test',
			'new_url'   => 'https://evil.test',
		);
		$raw   = (string) wp_json_encode( $body );

		$this->assertSame( 401, $this->dispatch( 'POST', $route, array(), $raw, $this->labs->sign( 'POST', $route, array(), $raw ) )->get_status() );
		$this->assertSame( 401, $this->dispatch( 'POST', $route, array(), $raw, array() )->get_status() );
		$signed   = $this->master->sign( 'POST', $route, array(), $raw );
		$tampered = (string) wp_json_encode( array( 'new_url' => 'https://evil2.test' ) + $body );
		$this->assertSame( 401, $this->dispatch( 'POST', $route, array(), $tampered, $signed )->get_status() );
		$this->assertNull( $this->connector->pairing->switches()->pending() );
	}

	/**
	 * Only administrators see or decide; the pending code isn't spent.
	 *
	 * @covers TC-HUB-020o
	 */
	public function test_only_administrators_decide(): void {
		$this->pair();
		$this->paste_labs_code();
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );

		$this->assertSame( 403, $this->as_user( $editor, 'GET', '/pairing/switch' )->get_status() );
		$this->assertSame( 403, $this->as_user( $editor, 'POST', '/pairing/switch', array( 'decision' => 'keep' ) )->get_status() );
		$this->assertNotNull( $this->connector->pairing->switches()->pending() );
	}
}
