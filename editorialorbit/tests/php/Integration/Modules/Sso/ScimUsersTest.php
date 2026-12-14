<?php
/**
 * SCIM Users (M6-T17, M6-T18).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sso;

use EditorialOrbit\Modules\Sso\Identity\IdentityLinkRepository;
use EditorialOrbit\Modules\Sso\Login\SignInFinisher;

/**
 * EO-SSO-011, EO-SSO-008 (SCIM half).
 */
final class ScimUsersTest extends ScimTestCase {

	/**
	 * Okta creates a person: 201 with our ID, a WordPress user and a link.
	 *
	 * @covers TC-SSO-011
	 */
	public function test_create_user_from_okta(): void {
		$response = $this->scim( 'POST', '/Users', $this->fixture( 'okta-create-user' ) );

		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertMatchesRegularExpression( '/^[0-9a-f-]{36}$/', $data['id'] );
		$this->assertSame( '00u1abcdNEWHIRE', $data['externalId'] );
		$this->assertSame( 'newhire@lumen.com', $data['userName'] );
		$this->assertStringEndsWith( '/scim/v2/Users/' . $data['id'], $data['meta']['location'] );
		$this->assertSame( $data['meta']['location'], $response->get_headers()['Location'] ?? '' );
		$this->assertStringStartsWith( 'application/scim+json', $response->get_headers()['Content-Type'] ?? '' );
		$this->assertTrue( $data['active'] );

		$user = get_user_by( 'email', 'newhire@lumen.com' );
		$this->assertNotFalse( $user );
		$this->assertSame( 'newhire', $user->user_login );
		$this->assertSame( array( 'contributor' ), array_values( $user->roles ) );
		$link = ( new IdentityLinkRepository() )->find_by_scim_id( $this->connection_id, 'user', $data['id'] );
		$this->assertSame( $user->ID, $link['local_id'] ?? 0 );
		$this->assertSame( 1, $this->activity_count( 'scim.user_created' ) );
	}

	/**
	 * Filters, a bad filter and paging.
	 *
	 * @covers TC-SSO-011b
	 */
	public function test_filter_and_paging(): void {
		$this->scim_user( 'maya@lumen.com', 'Maya', 'Chen' );
		$this->scim_user( 'priya@lumen.com', 'Priya', 'Nair' );
		$this->scim_user( 'daniel@lumen.com', 'Daniel', 'Okafor' );

		$one = $this->scim( 'GET', '/Users', null, null, array( 'filter' => 'userName eq "Maya@lumen.com"' ) );
		$this->assertSame( 200, $one->get_status() );
		$this->assertSame( 1, $one->get_data()['totalResults'] );
		$this->assertSame( 'maya@lumen.com', $one->get_data()['Resources'][0]['userName'] );
		$this->assertSame( array( 'urn:ietf:params:scim:api:messages:2.0:ListResponse' ), $one->get_data()['schemas'] );

		$bad = $this->scim( 'GET', '/Users', null, null, array( 'filter' => 'title eq "x"' ) );
		$this->assertSame( 400, $bad->get_status() );
		$this->assertSame( 'invalidFilter', $bad->get_data()['scimType'] );
		$this->assertSame( array( 'urn:ietf:params:scim:api:messages:2.0:Error' ), $bad->get_data()['schemas'] );

		$page = $this->scim(
			'GET',
			'/Users',
			null,
			null,
			array(
				'startIndex' => '1',
				'count'      => '2',
			)
		);
		$this->assertSame( 3, $page->get_data()['totalResults'] );
		$this->assertSame( 2, $page->get_data()['itemsPerPage'] );
		$this->assertSame( 1, $page->get_data()['startIndex'] );

		$both = $this->scim( 'GET', '/Users', null, null, array( 'filter' => 'emails.value eq "priya@lumen.com" and active eq true' ) );
		$this->assertSame( 1, $both->get_data()['totalResults'] );
	}

	/**
	 * Entra's capitalised Replace with a value-path filter updates the person and logs names only.
	 *
	 * @covers TC-SSO-011c
	 */
	public function test_entra_patch(): void {
		$id = $this->scim_user( 'daniel@lumen.com', 'Daniel', 'Okafor' );

		$response = $this->scim( 'PATCH', '/Users/' . $id, $this->fixture( 'entra-patch-user' ) );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$user = get_user_by( 'email', 'daniel.os@lumen.com' );
		$this->assertNotFalse( $user );
		$this->assertSame( 'Okafor-Smith', $user->last_name );
		$meta = $this->last_meta( 'scim.user_updated' );
		$this->assertContains( 'last_name', $meta['changed'] );
		$this->assertContains( 'email', $meta['changed'] );
		$this->assertStringNotContainsString( 'daniel.os@lumen.com', (string) wp_json_encode( $meta ) );
		$link = ( new IdentityLinkRepository() )->find_by_scim_id( $this->connection_id, 'user', $id );
		$this->assertSame( 'Editorial', $link['attributes']['scim']['urn:ietf:params:scim:schemas:extension:enterprise:2.0:User']['department'] ?? '' );
	}

	/**
	 * Okta PUT active:false turns access off; active:true brings the role back.
	 *
	 * @covers TC-SSO-011d
	 */
	public function test_put_active_false_then_true(): void {
		$id      = $this->scim_user( 'daniel@lumen.com', 'Daniel', 'Okafor' );
		$user_id = get_user_by( 'email', 'daniel@lumen.com' )->ID;

		$off = $this->scim( 'PUT', '/Users/' . $id, $this->fixture( 'okta-put-inactive' ) );
		$this->assertSame( 200, $off->get_status() );
		$this->assertFalse( $off->get_data()['active'] );
		$this->assertTrue( SignInFinisher::is_turned_off( $user_id ) );
		$this->assertSame( array(), array_values( get_userdata( $user_id )->roles ) );

		$body           = $this->fixture( 'okta-put-inactive' );
		$body['active'] = true;
		$on             = $this->scim( 'PUT', '/Users/' . $id, $body );
		$this->assertTrue( $on->get_data()['active'] );
		$this->assertFalse( SignInFinisher::is_turned_off( $user_id ) );
		clean_user_cache( $user_id );
		$this->assertSame( array( 'contributor' ), array_values( get_userdata( $user_id )->roles ) );
	}

	/**
	 * DELETE turns access off and removes the link; the user stays.
	 *
	 * @covers TC-SSO-011e
	 */
	public function test_delete_keeps_user(): void {
		$id      = $this->scim_user( 'daniel@lumen.com', 'Daniel', 'Okafor' );
		$user_id = get_user_by( 'email', 'daniel@lumen.com' )->ID;
		$post_id = self::factory()->post->create( array( 'post_author' => $user_id ) );

		$response = $this->scim( 'DELETE', '/Users/' . $id );

		$this->assertSame( 204, $response->get_status() );
		$this->assertNotFalse( get_userdata( $user_id ) );
		$this->assertSame( $user_id, (int) get_post( $post_id )->post_author );
		$this->assertTrue( SignInFinisher::is_turned_off( $user_id ) );
		$this->assertNull( ( new IdentityLinkRepository() )->find_by_scim_id( $this->connection_id, 'user', $id ) );
		$this->assertSame( 404, $this->scim( 'GET', '/Users/' . $id )->get_status() );
		$this->assertSame( 0, $this->scim( 'GET', '/Users' )->get_data()['totalResults'] );
	}

	/**
	 * An unlinked administrator with the same email is never linked.
	 *
	 * @covers TC-SSO-011f
	 */
	public function test_existing_admin_conflict(): void {
		self::factory()->user->create(
			array(
				'user_email' => 'sam@lumen.com',
				'role'       => 'administrator',
			)
		);

		$response = $this->scim(
			'POST',
			'/Users',
			array(
				'userName' => 'sam@lumen.com',
				'emails'   => array( array( 'value' => 'sam@lumen.com' ) ),
			)
		);

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'uniqueness', $response->get_data()['scimType'] );
		$this->assertSame( 0, $this->scim( 'GET', '/Users' )->get_data()['totalResults'] );
	}

	/**
	 * Password refused, 1 MB limit, unknown attributes kept and ignored.
	 *
	 * @covers TC-SSO-011g
	 */
	public function test_password_size_and_unknown(): void {
		$password = $this->scim(
			'POST',
			'/Users',
			array(
				'userName' => 'p@lumen.com',
				'password' => 'hunter22',
			)
		);
		$this->assertSame( 400, $password->get_status() );
		$this->assertSame( 'mutability', $password->get_data()['scimType'] );

		$big = $this->scim( 'POST', '/Users', '{"userName":"big@lumen.com","x":"' . str_repeat( 'a', 1048600 ) . '"}' );
		$this->assertSame( 413, $big->get_status() );

		$unknown = $this->scim(
			'POST',
			'/Users',
			array(
				'userName' => 'foo@lumen.com',
				'foo'      => 'bar',
			)
		);
		$this->assertSame( 201, $unknown->get_status() );
		$link = ( new IdentityLinkRepository() )->find_by_scim_id( $this->connection_id, 'user', $unknown->get_data()['id'] );
		$this->assertSame( 'bar', $link['attributes']['scim']['foo'] ?? null );
		$this->assertArrayNotHasKey( 'foo', $unknown->get_data() );
	}

	/**
	 * The emergency admin can't be turned off or removed.
	 *
	 * @covers TC-SSO-008f
	 */
	public function test_emergency_admin_refused(): void {
		$admin = self::factory()->user->create(
			array(
				'role'       => 'administrator',
				'user_email' => 'admin@lumen.com',
			)
		);
		update_option( 'eorb_settings_auth', array( 'emergency_admin_id' => $admin ) );
		( new IdentityLinkRepository() )->insert(
			array(
				'connection_id' => $this->connection_id,
				'object_type'   => 'user',
				'external_id'   => 'admin@lumen.com',
				'scim_id'       => '11111111-1111-4111-8111-111111111111',
				'user_name'     => 'admin@lumen.com',
				'local_id'      => $admin,
			)
		);

		$patch  = $this->scim(
			'PATCH',
			'/Users/11111111-1111-4111-8111-111111111111',
			array(
				'schemas'    => array( 'urn:ietf:params:scim:api:messages:2.0:PatchOp' ),
				'Operations' => array(
					array(
						'op'    => 'replace',
						'value' => array( 'active' => false ),
					),
				),
			)
		);
		$delete = $this->scim( 'DELETE', '/Users/11111111-1111-4111-8111-111111111111' );

		$this->assertSame( 403, $patch->get_status() );
		$this->assertSame( 403, $delete->get_status() );
		$this->assertFalse( SignInFinisher::is_turned_off( $admin ) );
		$this->assertSame( array( 'administrator' ), array_values( get_userdata( $admin )->roles ) );
		$this->assertGreaterThanOrEqual( 2, $this->activity_count( 'scim.request_refused' ) );
	}

	/**
	 * Discovery documents.
	 *
	 * @covers TC-SSO-011
	 */
	public function test_discovery(): void {
		$config = $this->scim( 'GET', '/ServiceProviderConfig' );
		$this->assertSame( 200, $config->get_status(), (string) wp_json_encode( $config->get_data() ) );
		$this->assertTrue( $config->get_data()['patch']['supported'] );
		$this->assertFalse( $config->get_data()['bulk']['supported'] );
		$this->assertSame( 200, $config->get_data()['filter']['maxResults'] );
		$this->assertSame( 2, $this->scim( 'GET', '/ResourceTypes' )->get_data()['totalResults'] );
		$this->assertSame( 3, $this->scim( 'GET', '/Schemas' )->get_data()['totalResults'] );
	}

	/**
	 * Rows of an action.
	 *
	 * @param string $action Action.
	 */
	private function activity_count( string $action ): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}eorb_activity WHERE action = %s", $action ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test check.
	}

	/**
	 * Meta of the last row of an action.
	 *
	 * @param string $action Action.
	 * @return array<string, mixed>
	 */
	private function last_meta( string $action ): array {
		global $wpdb;
		$meta = $wpdb->get_var( $wpdb->prepare( "SELECT meta FROM {$wpdb->prefix}eorb_activity WHERE action = %s ORDER BY id DESC LIMIT 1", $action ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test check.
		$data = is_string( $meta ) ? json_decode( $meta, true ) : null;

		return is_array( $data ) ? $data : array();
	}
}
