<?php
/**
 * The main site's half of pairing (M2-T26), through the mock main site.
 *
 * @package EditorialOrbit\ConnectorCore\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Tests\Unit;

use EditorialOrbit\ConnectorCore\Crypto\Base64Url;
use EditorialOrbit\ConnectorCore\Crypto\KeyPair;
use EditorialOrbit\ConnectorCore\Http\Endpoint;
use EditorialOrbit\ConnectorCore\Pairing\PairingCode;
use EditorialOrbit\ConnectorCore\Signing\Headers;
use EditorialOrbit\ConnectorCore\Signing\NonceStore;
use EditorialOrbit\ConnectorCore\Signing\Signer;
use EditorialOrbit\ConnectorCore\Signing\Verifier;
use EditorialOrbit\ConnectorCore\Tests\Mocks\Master\MockMaster;

/**
 * Pair/complete: signed by the key in the body, single use, 10 minutes; a signed answer;
 * revoke signed by a paired key; webhooks verified with the stored key.
 *
 * @covers TC-HUB-001f
 * @covers TC-HUB-001g
 */
final class MasterEndpointsTest extends TestCase {

	private const NOW = 1_780_000_000;

	private MockMaster $master;

	private KeyPair $site;

	protected function set_up(): void {
		parent::set_up();
		$this->master        = new MockMaster();
		$this->master->clock = static fn(): int => self::NOW;
		$this->site          = KeyPair::from_seed( str_repeat( "\x02", 32 ) );
	}

	/**
	 * A pair/complete request.
	 *
	 * @param string       $nonce Code nonce.
	 * @param KeyPair|null $signer Key that signs (the body's key by default).
	 * @return array{status: int, headers: array<string, string>, body: string}
	 */
	private function complete( string $nonce, ?KeyPair $signer = null ): array {
		$body    = (string) json_encode(
			array(
				'nonce'                  => $nonce,
				'hub_url'                => 'https://blog.lumen.test/',
				'hub_api'                => 'https://blog.lumen.test/wp-json/',
				'hub_pk'                 => Base64Url::encode( $this->site->public_key ),
				'hub_name'               => 'Lumen Blog',
				'site_uuid'              => '0b6c3f1e-9d2a-4c55-8a51-6f2a9d1e7b10',
				'acts_as'                => array(
					'id'   => 3,
					'name' => 'blog-bot',
				),
				'connector_version'      => '1.0.0',
				'connector_core_version' => '1.0.0',
				'plugin'                 => 'editorialorbit-connector',
				'seo_plugin'             => 'yoast',
				'locale'                 => 'en_GB',
				'protocol'               => 1,
			)
		);
		$headers = ( new Signer( $signer ?? $this->site, static fn(): int => self::NOW ) )->sign_request( 'POST', Endpoint::MASTER_PAIR_COMPLETE, array(), $body );

		return $this->master->handle( 'POST', Endpoint::MASTER_PAIR_COMPLETE, array(), $body, $headers );
	}

	/**
	 * The nonce of a fresh code.
	 */
	private function code_nonce(): string {
		$parsed = PairingCode::parse( $this->master->issue_code( 7 ) );
		$this->assertIsArray( $parsed );

		return $parsed['nonce'];
	}

	public function test_code_carries_the_masters_identity_and_expires_in_ten_minutes(): void {
		$parsed = PairingCode::parse( $this->master->issue_code( 7 ) );

		$this->assertIsArray( $parsed );
		$this->assertSame( 'Lumen', $parsed['master_name'] );
		$this->assertSame( 'https://lumen.test/wp-json/', $parsed['api'] );
		$this->assertSame( self::NOW + 600, $parsed['exp'] );
		$this->assertSame( $this->master->keys->public_key, $parsed['master_pk'] );
	}

	public function test_complete_answers_signed_and_spends_the_code(): void {
		$nonce  = $this->code_nonce();
		$answer = $this->complete( $nonce );

		$this->assertSame( 200, $answer['status'] );
		$data = json_decode( $answer['body'], true );
		$this->assertSame( $this->master->keys->id(), $data['master_key_id'] );
		$this->assertSame( 7, $data['hub_id'] );
		$this->assertSame( 1, $data['accepted_protocol'] );
		$this->assertSame( $this->site->public_key, $this->master->site_key( $this->site->id() ) );

		$request_nonce = Headers::get( $this->master->requests[0]['headers'], Headers::NONCE );
		$check         = ( new Verifier( static fn(): ?string => null, NonceStore::memory(), static fn(): int => self::NOW ) )
			->verify_response( 200, Endpoint::MASTER_PAIR_COMPLETE, (string) $request_nonce, $answer['body'], $answer['headers'], $this->master->keys->public_key );
		$this->assertInstanceOf( \EditorialOrbit\ConnectorCore\Signing\Verified::class, $check );

		$again = $this->complete( $nonce );
		$this->assertSame( 400, $again['status'] );
		$this->assertStringContainsString( 'eorb_pairing_used', $again['body'] );
	}

	public function test_expired_and_unknown_codes_are_refused(): void {
		$nonce               = $this->code_nonce();
		$this->master->clock = static fn(): int => self::NOW + 601;
		$expired             = $this->complete( $nonce );

		$this->assertSame( 401, $expired['status'] );
		$this->assertStringContainsString( 'eorb_connector_stale', $expired['body'], 'A request signed 601 s ago is stale before the code is even checked.' );

		$this->master->clock                      = static fn(): int => self::NOW;
		$this->master->codes[ $nonce ]['expires'] = self::NOW - 1;
		$this->assertStringContainsString( 'eorb_pairing_expired', $this->complete( $nonce )['body'] );
		$this->assertStringContainsString( 'eorb_pairing_invalid', $this->complete( 'bm90LWEtcmVhbC1jb2RlLW5vbmNl' )['body'] );
	}

	public function test_request_not_signed_by_the_key_in_the_body_is_refused(): void {
		$answer = $this->complete( $this->code_nonce(), KeyPair::from_seed( str_repeat( "\x03", 32 ) ) );

		$this->assertSame( 401, $answer['status'] );
		$this->assertStringContainsString( 'eorb_connector_unpaired', $answer['body'] );
		$this->assertSame( array(), $this->master->sites );
	}

	public function test_revoke_needs_a_paired_key(): void {
		$this->complete( $this->code_nonce() );
		$body    = '{"reason":"site_admin"}';
		$headers = ( new Signer( $this->site, static fn(): int => self::NOW ) )->sign_request( 'POST', Endpoint::MASTER_REVOKE, array(), $body );

		$this->assertSame( 200, $this->master->handle( 'POST', Endpoint::MASTER_REVOKE, array(), $body, $headers )['status'] );
		$this->assertNull( $this->master->site_key( $this->site->id() ) );

		$headers = ( new Signer( $this->site, static fn(): int => self::NOW ) )->sign_request( 'POST', Endpoint::MASTER_REVOKE, array(), $body );
		$this->assertSame( 401, $this->master->handle( 'POST', Endpoint::MASTER_REVOKE, array(), $body, $headers )['status'] );
	}
}
