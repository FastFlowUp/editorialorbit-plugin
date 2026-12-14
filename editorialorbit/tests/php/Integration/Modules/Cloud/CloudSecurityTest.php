<?php
/**
 * The plugin side of the closed review risks (R640, R641, R643): the URL challenge, the site
 * move proof and cloud key rotation.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Cloud;

use EditorialOrbit\Modules\Cloud\CloudKeys;
use EditorialOrbit\Modules\Cloud\Rest\CloudController;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\Base64Url;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\KeyPair;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\Headers;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\NonceStore;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\SignatureError;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\Signer;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\Verifier;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The URL challenge, the move proof and key rotation, against MockCloud and the shared vectors.
 *
 * @covers \EditorialOrbit\Modules\Cloud\CloudKeys
 * @covers \EditorialOrbit\Modules\Cloud\Rest\CloudController
 */
final class CloudSecurityTest extends CloudTestCase {

	/**
	 * The shared rotation vectors.
	 *
	 * @return array<string, mixed>
	 */
	private static function vectors(): array {
		$candidates = array(
			dirname( __DIR__, 5 ) . '/vendor/editorialorbit/connector-core/tests/vectors/cloud-keys.json',
			dirname( __DIR__, 6 ) . '/packages/connector-core/tests/vectors/cloud-keys.json',
		);
		foreach ( $candidates as $file ) {
			if ( is_file( $file ) ) {
				$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local test fixture.
				return is_array( $data ) ? $data : array();
			}
		}
		self::fail( 'cloud-keys.json not found' );
	}

	/**
	 * A cloud request to `/cloud/challenge`, signed with `$cloud`.
	 *
	 * @param KeyPair $cloud  Signing key.
	 * @param string  $key_id The site key the cloud asks about.
	 * @return array{0: WP_REST_Response, 1: string} Answer and the request nonce.
	 */
	private function challenge( KeyPair $cloud, string $key_id ): array {
		$headers = ( new Signer( $cloud ) )->sign_request( 'GET', CloudController::CHALLENGE_ROUTE, array( 'key_id' => $key_id ), '' );
		$request = new WP_REST_Request( 'GET', CloudController::CHALLENGE_ROUTE );
		$request->set_query_params( array( 'key_id' => $key_id ) );
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}
		$this->settings()->flush(); // As in the separate request the cloud makes.

		return array( rest_get_server()->dispatch( $request ), $headers[ Headers::NONCE ] );
	}

	/**
	 * Whether an answer is signed EO1R by `$public_key` for this request nonce.
	 *
	 * @param WP_REST_Response $response   Answer.
	 * @param string           $nonce      Request nonce.
	 * @param string           $public_key Raw public key.
	 */
	private static function signed_by( WP_REST_Response $response, string $nonce, string $public_key ): bool {
		$check = ( new Verifier( static fn(): ?string => null, NonceStore::memory() ) )
			->verify_response( 200, CloudController::CHALLENGE_ROUTE, $nonce, CloudController::body( $response ), array_change_key_case( $response->get_headers() ), $public_key );

		return ! $check instanceof SignatureError;
	}

	/**
	 * TC-CLD-022l: the pin rules, the next key's signature and the move proof match the Worker.
	 *
	 * @covers TC-CLD-022l
	 */
	public function test_cloud_keys_follow_the_shared_vectors(): void {
		$v    = self::vectors();
		$pin  = static fn( ?string $name ): ?array => null === $name ? null : array(
			'key_id'     => $v['keys'][ $name ]['key_id'],
			'public_key' => $v['keys'][ $name ]['public_key'],
		);
		$keys = array();
		foreach ( $v['keys'] as $name => $key ) {
			$keys[ $name ] = KeyPair::from_seed( (string) hex2bin( $key['seed_hex'] ) );
			$this->assertSame( $key['key_id'], $keys[ $name ]->id() );
			$this->assertSame( $key['public_key'], Base64Url::encode( $keys[ $name ]->public_key ) );
		}

		foreach ( $v['pins'] as $case ) {
			$out = CloudKeys::after_answer(
				array(
					'primary' => $pin( $case['before']['primary'] ),
					'next'    => $pin( $case['before']['next'] ),
				),
				$v['keys'][ $case['answer_key'] ]['key_id'],
				$case['cloud_keys']
			);
			$this->assertSame( $case['accepted'], $out['accepted'], $case['name'] );
			$this->assertSame(
				array(
					'primary' => $pin( $case['after']['primary'] ),
					'next'    => $pin( $case['after']['next'] ),
				),
				$out['pins'],
				$case['name']
			);
		}

		$r     = $v['response'];
		$check = ( new Verifier( static fn(): ?string => null, NonceStore::memory(), static fn(): int => (int) $r['timestamp'] ) )
			->verify_response( (int) $r['status'], $r['path'], $r['request_nonce'], $r['body'], array_change_key_case( $r['headers'] ), $keys['k2']->public_key );
		$this->assertNotInstanceOf( SignatureError::class, $check );

		$this->assertSame( $v['move']['message'], CloudKeys::move_message( $v['move']['site_uuid'], $keys['k2']->id() ) );
		$this->assertSame( $v['move']['signature'], CloudKeys::move_proof( $keys['k1'], $v['move']['site_uuid'], $keys['k2'] )['signature'] );
	}

	/**
	 * TC-CLD-022i: during the connect the new key answers the cloud's challenge, signed; another
	 * key, an unsigned request or another cloud key gets nothing; afterwards the connected key answers.
	 *
	 * @covers TC-CLD-022i
	 */
	public function test_connect_answers_the_url_challenge_with_the_new_key(): void {
		$seen = array();
		$this->cloud->routes['POST /v1/sites/connect'] = function ( array $body ) use ( &$seen ): array {
			$public = (string) Base64Url::decode( (string) $body['public_key'] );
			$key_id = KeyPair::key_id( $public );

			[ $answer, $nonce ] = $this->challenge( $this->cloud->keys, $key_id );
			$seen['status']     = $answer->get_status();
			$seen['signed']     = self::signed_by( $answer, $nonce, $public );
			$seen['data']       = $answer->get_data();

			[ $other ]      = $this->challenge( $this->cloud->keys, str_repeat( 'a', 16 ) );
			$seen['other']  = $other->get_status();
			[ $forged ]     = $this->challenge( KeyPair::generate(), $key_id );
			$seen['forged'] = $forged->get_status();
			$unsigned       = new WP_REST_Request( 'GET', CloudController::CHALLENGE_ROUTE );
			$unsigned->set_query_params( array( 'key_id' => $key_id ) );
			$seen['unsigned'] = rest_get_server()->dispatch( $unsigned )->get_status();

			$this->cloud->site_key = $public;
			return array(
				201,
				array(
					'site'           => array(
						'id'           => 'site-1',
						'url'          => $body['site_url'],
						'environment'  => 'production',
						'url_verified' => true,
					),
					'organization'   => array(
						'id'   => 'org_1',
						'name' => 'Lumen Media',
					),
					'plan'           => $this->cloud->plan,
					'sites_used'     => 1,
					'site_allowance' => 5,
					'cloud_key'      => array(
						'key_id'     => $this->cloud->keys->id(),
						'public_key' => Base64Url::encode( $this->cloud->keys->public_key ),
					),
				),
			);
		};

		[ $before ] = $this->challenge( $this->cloud->keys, str_repeat( 'b', 16 ) );
		$this->assertSame( 401, $before->get_status(), 'Not connecting: nothing to prove.' );

		$this->connect();
		$this->assertSame( 200, $seen['status'] );
		$this->assertTrue( $seen['signed'] );
		$this->assertSame( $this->settings()->site_uuid(), $seen['data']['site_uuid'] );
		$this->assertSame( 401, $seen['other'] );
		$this->assertSame( 401, $seen['forged'] );
		$this->assertSame( 401, $seen['unsigned'] );
		$this->assertNull( $this->settings()->get( 'pending' ), 'The pending key is gone after the connect.' );

		$keys              = $this->settings()->keys();
		[ $after, $nonce ] = $this->challenge( $this->cloud->keys, $keys->id() );
		$this->assertSame( 200, $after->get_status() );
		$this->assertTrue( self::signed_by( $after, $nonce, $keys->public_key ) );
	}

	/**
	 * TC-CLD-022j: connecting again while connected sends the old key's signature over the move.
	 *
	 * @covers TC-CLD-022j
	 */
	public function test_reconnecting_signs_the_hand_over_with_the_old_key(): void {
		$this->connect();
		$this->assertArrayNotHasKey( 'previous', $this->cloud->requests_to( '/v1/sites/connect' )[0]['body'] );
		$old = $this->settings()->keys();

		$this->connect();
		$body = $this->cloud->requests_to( '/v1/sites/connect' )[1]['body'];
		$new  = KeyPair::key_id( (string) Base64Url::decode( (string) $body['public_key'] ) );
		$this->assertSame( $old->id(), $body['previous']['key_id'] );
		$this->assertTrue( sodium_crypto_sign_verify_detached( (string) Base64Url::decode( $body['previous']['signature'] ), CloudKeys::move_message( $body['site_uuid'], $new ), $old->public_key ) );
	}

	/**
	 * TC-CLD-022l: the site pins the next key from a signed answer, follows the switch without
	 * reconnecting, and accepts the cloud's health check from either pinned key.
	 *
	 * @covers TC-CLD-022l
	 */
	public function test_rotation_moves_the_pins_without_reconnecting(): void {
		$this->connect();
		$old  = $this->cloud->keys;
		$next = KeyPair::from_seed( str_repeat( "\x08", 32 ) );
		$ck   = static fn( KeyPair $k ): array => array(
			'key_id'     => $k->id(),
			'public_key' => Base64Url::encode( $k->public_key ),
		);

		// Phase 1: the cloud publishes the next key in a signed answer.
		$this->cloud->extra = array(
			'cloud_keys' => array(
				'current' => $ck( $old ),
				'next'    => $ck( $next ),
			),
		);
		$this->assertTrue( $this->container()->get( \EditorialOrbit\Modules\Cloud\CloudService::class )->refresh( true )->ok() );
		$this->settings()->flush();
		$this->assertSame( array( $old->id(), $next->id() ), array_keys( $this->settings()->cloud_keys() ) );
		$sent = $this->cloud->requests_to( '/v1/site' );
		$this->assertSame( $old->id(), end( $sent )['headers'][ CloudKeys::HEADER ] ?? null );

		// The cloud's health check may already come signed with the next key.
		$this->settings()->update( array( 'switches' => array( 'monitoring' => true ) + $this->settings()->switches() ) );
		$this->assertSame( 200, $this->health( $next )->get_status() );

		// Phase 2: the cloud switches; its answers are signed with the next key and name it current.
		$this->cloud->keys  = $next;
		$this->cloud->extra = array(
			'cloud_keys' => array(
				'current' => $ck( $next ),
				'next'    => null,
			),
		);
		$this->assertTrue( $this->container()->get( \EditorialOrbit\Modules\Cloud\CloudService::class )->refresh( true )->ok() );
		$this->settings()->flush();
		$this->assertTrue( $this->settings()->is_connected() );
		$this->assertSame( array( $next->id() ), array_keys( $this->settings()->cloud_keys() ) );
		$this->assertSame( $next->id(), $this->settings()->cloud_key_id() );

		// Phase 3: the old key is retired here too: its signature is no longer accepted.
		$this->assertSame( 401, $this->health( $old )->get_status() );
		$this->assertSame( 200, $this->health( $next )->get_status() );

		// An unsigned answer can't move a pin: a forged cloud_keys from an unknown key is dropped.
		$this->cloud->keys  = KeyPair::generate();
		$this->cloud->extra = array(
			'cloud_keys' => array(
				'current' => $ck( $this->cloud->keys ),
				'next'    => null,
			),
		);
		$this->assertFalse( $this->container()->get( \EditorialOrbit\Modules\Cloud\CloudService::class )->refresh( true )->ok() );
		$this->settings()->flush();
		$this->assertSame( array( $next->id() ), array_keys( $this->settings()->cloud_keys() ) );
	}

	/**
	 * The cloud's monitoring call, signed with `$cloud`.
	 *
	 * @param KeyPair $cloud Signing key.
	 */
	private function health( KeyPair $cloud ): WP_REST_Response {
		$headers = ( new Signer( $cloud ) )->sign_request( 'GET', CloudController::HEALTH_ROUTE, array(), '' );
		$request = new WP_REST_Request( 'GET', CloudController::HEALTH_ROUTE );
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}
		$this->settings()->flush();

		return rest_get_server()->dispatch( $request );
	}
}
