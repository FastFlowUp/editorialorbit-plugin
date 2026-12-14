<?php
/**
 * Pairing on the site side (M2-T26, M2-T31; EO-HUB-001).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- the tests fire WordPress's and plugins' own hooks and set core globals.

namespace EditorialOrbit\Tests\Integration\Modules\ConnectedSite;

use EditorialOrbit\Modules\ConnectedSite\MainSiteScreen;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\KeyPair;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Http\Endpoint;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\Headers;

/**
 * Pair, connect link, revoke both ways, expired and used codes, acts-as checks, permissions,
 * re-pair.
 *
 * @covers TC-HUB-001
 * @covers TC-HUB-001b
 * @covers TC-HUB-001d
 * @covers TC-HUB-001e
 * @covers TC-HUB-001f
 * @covers TC-HUB-001h
 * @covers TC-HUB-001i
 * @covers TC-HUB-001j
 */
final class PairingTest extends IntegrationTestCase {

	public function test_pairing_runs_the_signed_exchange_and_stores_the_secret_encrypted(): void {
		$code     = $this->master->issue_code( 1 );
		$response = $this->as_user(
			$this->admin,
			'POST',
			'/pairing',
			array(
				'code'            => $code,
				'acts_as_user_id' => $this->bot,
			)
		);

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertTrue( $response->get_data()['paired'] );
		$this->assertSame( 'Lumen', $response->get_data()['master']['name'] );
		$this->assertSame( 'blog-bot', $response->get_data()['master']['acts_as_user']['name'] );

		$calls = $this->master->requests_to( Endpoint::MASTER_PAIR_COMPLETE );
		$this->assertCount( 1, $calls );
		$this->assertSame( 200, $calls[0]['status'] );
		foreach ( Headers::SIGNED as $header ) {
			$this->assertNotNull( Headers::get( $calls[0]['headers'], $header ), $header );
		}
		$body = json_decode( $calls[0]['body'], true );
		$this->assertSame( 1, $body['protocol'] );
		$this->assertSame( $this->bot, $body['acts_as']['id'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f-]{36}$/', $body['site_uuid'] );
		$this->assertSame( 'editorialorbit-pro', $body['plugin'] );
		$this->assertSame( rest_url(), $body['hub_api'] );

		$stored = get_option( 'eorb_settings_sites' );
		$this->assertSame( 'site', $stored['role'] );
		$this->assertStringStartsWith( 'eo1:', $stored['pairing']['hub_secret_key'] );
		$this->assertSame( $body['site_uuid'], $stored['pairing']['site_uuid'] );
		$this->assertSame( $this->master->keys->id(), $stored['pairing']['master_key_id'] );
		$this->assertStringNotContainsString( $body['hub_pk'], (string) wp_json_encode( $stored['pairing']['hub_secret_key'] ) );

		$this->assertSame( array(), \WP_Application_Passwords::get_user_application_passwords( $this->bot ), 'No application password is created.' );
		$this->assertSame( 'hub.paired', $this->connector->log->entries()[0]['action'] );
	}

	public function test_connect_link_shows_the_main_site_and_pairs_only_after_confirm(): void {
		$code = $this->master->issue_code( 1 );
		wp_set_current_user( $this->admin );
		$_GET['eorb_pair'] = $code;
		ob_start();
		( new MainSiteScreen() )->render();
		$html = (string) ob_get_clean();
		unset( $_GET['eorb_pair'] );

		$this->assertStringContainsString( 'Connect this site to <strong>Lumen</strong> (lumen.test)?', $html );
		$this->assertStringContainsString( 'Confirm and connect', $html );
		$this->assertStringContainsString( esc_textarea( $code ), $html );
		$this->assertStringContainsString( '<option value="' . $this->bot . '"', $html, 'Editors and administrators are offered as the acts-as user.' );
		$this->assertStringContainsString( '<option value="' . $this->admin . '"', $html );
		$this->assertFalse( $this->connector->settings->is_paired() );
		$this->assertSame( array(), $this->master->requests );
	}

	public function test_revoke_on_the_site_tells_the_main_site_and_later_requests_are_unpaired(): void {
		$this->pair();
		$key_id = $this->connector->settings->hub_keys()?->id();

		$response = $this->as_user( $this->admin, 'DELETE', '/pairing' );

		$this->assertSame(
			array(
				'revoked'         => true,
				'master_notified' => true,
			),
			$response->get_data()
		);
		$this->assertCount( 1, $this->master->requests_to( Endpoint::MASTER_REVOKE ) );
		$this->assertNull( $this->master->site_key( (string) $key_id ) );
		$this->assertNull( $this->connector->settings->pairing() );

		$push = $this->signed( 'PUT', '/connector/publications/x', array(), $this->payload() );
		$this->assertSame( 401, $push->get_status() );
		$this->assertSame( 'eorb_connector_unpaired', $push->get_data()['code'] );
	}

	public function test_revoke_from_the_main_site(): void {
		$this->pair();

		$response = $this->signed( 'POST', '/connector/revoke', array(), array( 'reason' => 'site_removed' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'revoked' => true ), $response->get_data() );
		$this->assertNotEmpty( $response->get_headers()['X-EO-Signature'] ?? '', 'The answer is signed even though the keys are gone.' );
		$this->assertNull( $this->connector->settings->pairing() );
		$this->assertSame( 'master', $this->connector->log->find( 'hub.revoked' )[0]['meta']['by'] );

		wp_set_current_user( $this->admin );
		ob_start();
		( new MainSiteScreen() )->render();
		$this->assertStringContainsString( 'Connect to a main site', (string) ob_get_clean() );

		$this->assertSame( 'eorb_connector_unpaired', $this->signed( 'GET', '/connector/structure' )->get_data()['code'] );
	}

	public function test_expired_and_used_codes_are_refused_and_nothing_is_stored(): void {
		$expired                                  = $this->master->issue_code( 1 );
		$nonce                                    = (string) array_key_last( $this->master->codes );
		$this->master->codes[ $nonce ]['expires'] = time() - 60;

		$response = $this->as_user(
			$this->admin,
			'POST',
			'/pairing',
			array(
				'code'            => $expired,
				'acts_as_user_id' => $this->bot,
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'eorb_pairing_expired', $response->get_data()['code'] );

		$used = $this->master->issue_code( 2 );
		$this->master->spend_code( (string) array_key_last( $this->master->codes ) );
		$response = $this->as_user(
			$this->admin,
			'POST',
			'/pairing',
			array(
				'code'            => $used,
				'acts_as_user_id' => $this->bot,
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'eorb_pairing_used', $response->get_data()['code'] );

		$again = $this->as_user(
			$this->admin,
			'POST',
			'/pairing',
			array(
				'code'            => $used,
				'acts_as_user_id' => $this->bot,
			)
		);
		$this->assertSame( 'eorb_pairing_used', $again->get_data()['code'] );
		$this->assertCount( 2, $this->master->requests_to( Endpoint::MASTER_PAIR_COMPLETE ), 'A code spent here is refused without asking the main site again.' );
		$this->assertNull( $this->connector->settings->pairing() );
	}

	public function test_an_author_cannot_be_the_acts_as_user(): void {
		$author   = self::factory()->user->create( array( 'role' => 'author' ) );
		$response = $this->as_user(
			$this->admin,
			'POST',
			'/pairing',
			array(
				'code'            => $this->master->issue_code( 1 ),
				'acts_as_user_id' => $author,
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'eorb_acts_as_invalid', $response->get_data()['code'] );
		$this->assertArrayHasKey( 'acts_as_user_id', $response->get_data()['data']['params'] );
		$this->assertNull( $this->connector->settings->pairing() );
		$this->assertSame( array(), $this->master->requests );
	}

	public function test_only_administrators_use_the_pairing_routes(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		foreach ( array( 'GET', 'POST', 'DELETE', 'PATCH' ) as $method ) {
			$this->assertSame(
				403,
				$this->as_user(
					$editor,
					$method,
					'/pairing',
					'POST' === $method ? array(
						'code'            => 'x',
						'acts_as_user_id' => 1,
					) : array()
				)->get_status(),
				$method
			);
			$this->assertSame(
				401,
				$this->as_user(
					0,
					$method,
					'/pairing',
					'POST' === $method ? array(
						'code'            => 'x',
						'acts_as_user_id' => 1,
					) : array()
				)->get_status(),
				$method
			);
		}
		$this->assertSame( 403, $this->as_user( $editor, 'GET', '/pairing/webhooks/failed' )->get_status() );

		// A cookie without a valid nonce: WordPress refuses before our check.
		global $wp_rest_auth_cookie;
		$wp_rest_auth_cookie        = true; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- simulates cookie authentication.
		$_SERVER['HTTP_X_WP_NONCE'] = 'not-a-nonce';
		wp_set_current_user( $this->admin );
		$error = rest_cookie_check_errors( null );
		unset( $_SERVER['HTTP_X_WP_NONCE'] );
		$wp_rest_auth_cookie = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- reset.
		$this->assertWPError( $error );
		$this->assertSame( 'rest_cookie_invalid_nonce', $error->get_error_code() );
	}

	public function test_re_pairing_replaces_the_keys_and_the_old_key_is_refused(): void {
		$this->pair();
		$old = $this->connector->settings->hub_keys();
		$this->assertInstanceOf( KeyPair::class, $old );

		$result = $this->pair();
		$new    = $this->connector->settings->hub_keys();

		$this->assertTrue( $result['repaired'] );
		$this->assertNotSame( $old->id(), $new?->id() );
		$this->assertNull( $this->master->site_key( $old->id() ), 'The main site forgets the old key.' );

		$body    = '{"event_id":"0b6c3f1e-9d2a-4c55-8a51-6f2a9d1e7b10","event":"post.updated"}';
		$signer  = new \EditorialOrbit\ConnectorCore\Signing\Signer( \EditorialOrbit\ConnectorCore\Crypto\KeyPair::from_secret_key( $old->secret_key ) );
		$headers = $signer->sign_request( 'POST', Endpoint::MASTER_WEBHOOKS, array(), $body );
		$answer  = $this->master->handle( 'POST', Endpoint::MASTER_WEBHOOKS, array(), $body, $headers );
		$this->assertSame( 401, $answer['status'] );
		$this->assertStringContainsString( 'eorb_connector_unpaired', $answer['body'] );
	}

	public function test_get_pairing_reports_the_main_site(): void {
		$this->assertFalse( $this->as_user( $this->admin, 'GET', '/pairing' )->get_data()['paired'] );
		$this->pair();

		$data = $this->as_user( $this->admin, 'GET', '/pairing' )->get_data();

		$this->assertTrue( $data['paired'] );
		$this->assertSame( 'https://lumen.test', $data['master']['url'] );
		$this->assertSame( 1, $data['protocol_version'] );
		$this->assertSame( 0, $data['failed_webhooks'] );
		$this->assertFalse( $data['outdated'] );
		$this->assertNotEmpty( $data['master']['paired_at'] );

		$patched = $this->as_user( $this->admin, 'PATCH', '/pairing', array( 'share_author_emails' => true ) );
		$this->assertTrue( $patched->get_data()['share_author_emails'] );
	}
}
