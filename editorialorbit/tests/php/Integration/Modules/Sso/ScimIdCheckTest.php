<?php
/**
 * Check set-up: provisioning IDs against sign-in IDs (R751; EO-SSO-011, sso.md open question 4).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sso;

use EditorialOrbit\Modules\Sso\Connections\ConnectionRepository;
use EditorialOrbit\Modules\Sso\Identity\IdentityLinkRepository;
use EditorialOrbit\Modules\Sso\Scim\ScimIdCheck;
use EditorialOrbit\Modules\Sso\Support\SsoLog;

/**
 * `GET /sso/connections/{id}/check` warns when people added by automatic account updates carry
 * an `externalId` unlike the sign-in ID (Entra's `mailNickname`), or when their first sign-in
 * was refused, and links to the Entra guide.
 *
 * @covers TC-SSO-011i
 */
final class ScimIdCheckTest extends ScimTestCase {

	/**
	 * Provision a person with an externalId.
	 *
	 * @param string $email       Email (userName).
	 * @param string $external_id externalId.
	 */
	private function provision( string $email, string $external_id ): void {
		$response = $this->scim(
			'POST',
			'/Users',
			array(
				'schemas'    => array( 'urn:ietf:params:scim:schemas:core:2.0:User' ),
				'userName'   => $email,
				'externalId' => $external_id,
				'name'       => array(
					'givenName'  => 'Test',
					'familyName' => 'Person',
				),
				'emails'     => array(
					array(
						'value'   => $email,
						'primary' => true,
					),
				),
				'active'     => true,
			)
		);
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
	}

	/**
	 * The checks by key, as the admin sees them.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function checks(): array {
		$this->sign_in( 'administrator' );
		$response = $this->call( 'GET', "/sso/connections/{$this->connection_id}/check" );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return array_column( $response->get_data()['checks'], null, 'key' );
	}

	public function test_entra_mail_nicknames_are_flagged_with_the_guide(): void {
		( new ConnectionRepository() )->update( $this->connection_id, array( 'preset' => 'entra' ) );
		$this->provision( 'jyoung@lumen.com', 'jyoung' );
		$this->provision( 'maya@lumen.com', 'maya.chen' );

		$check = $this->checks()['id_format'];

		$this->assertFalse( $check['ok'] );
		$this->assertFalse( $check['skipped'] );
		$this->assertStringContainsString( 'mail nickname', $check['message'] );
		$this->assertSame( 2, $check['count'] );
		$this->assertSame( array( 'jyoung@lumen.com', 'maya@lumen.com' ), $check['people'] );
		$this->assertSame( ScimIdCheck::GUIDE_URL, $check['guide_url'] );
		$this->assertStringStartsWith( 'https://editorialorbit.com/docs/sso/entra#', $check['guide_url'] );
	}

	public function test_object_ids_pass(): void {
		( new ConnectionRepository() )->update( $this->connection_id, array( 'preset' => 'entra' ) );
		$this->provision( 'jyoung@lumen.com', '3f2b8c1e-5a4d-4e7f-9b6a-1c2d3e4f5a6b' );

		$checks = $this->checks();

		$this->assertTrue( $checks['id_format']['ok'] );
		$this->assertFalse( $checks['id_format']['skipped'] );
		$this->assertSame( '', $checks['id_format']['guide_url'] );
		$this->assertTrue( $checks['first_sign_in_failed']['ok'] );
	}

	public function test_the_sign_in_format_is_learnt_from_people_who_signed_in(): void {
		// A generic provider whose sign-ins send GUIDs.
		$links = new IdentityLinkRepository();
		$links->insert(
			array(
				'connection_id' => $this->connection_id,
				'object_type'   => 'user',
				'external_id'   => '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d',
				'local_id'      => self::factory()->user->create(),
				'email'         => 'sam@lumen.com',
				'source'        => 'sso',
				'last_login_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$this->provision( 'jyoung@lumen.com', 'jyoung' );

		$check = $this->checks()['id_format'];

		$this->assertFalse( $check['ok'] );
		$this->assertStringNotContainsString( 'Microsoft Entra', $check['message'] );
		$this->assertSame( array( 'jyoung@lumen.com' ), $check['people'] );
	}

	public function test_a_refused_first_sign_in_is_flagged(): void {
		$this->provision( 'jyoung@lumen.com', 'jyoung' );
		$this->container()->get( SsoLog::class )->log(
			'sso.login_failed',
			$this->connection_id,
			array(
				'connection' => 'lumen',
				'reason'     => 'email_in_use',
				'person'     => 'JYoung@lumen.com',
			)
		);

		$checks = $this->checks();

		$this->assertTrue( $checks['id_format']['skipped'], 'A generic provider with no sign-ins yet has no format to compare.' );
		$this->assertFalse( $checks['first_sign_in_failed']['ok'] );
		$this->assertSame( array( 'jyoung@lumen.com' ), $checks['first_sign_in_failed']['people'] );
		$this->assertSame( ScimIdCheck::GUIDE_URL, $checks['first_sign_in_failed']['guide_url'] );
	}

	public function test_nothing_to_check_and_only_for_sso_managers(): void {
		$checks = $this->checks();
		$this->assertTrue( $checks['id_format']['skipped'] );
		$this->assertTrue( $checks['first_sign_in_failed']['skipped'] );

		$this->sign_in( 'editor' );
		$this->assertSame( 403, $this->call( 'GET', "/sso/connections/{$this->connection_id}/check" )->get_status() );
		$this->sign_in( 'administrator' );
		$this->assertSame( 404, $this->call( 'GET', '/sso/connections/999999/check' )->get_status() );
	}
}
