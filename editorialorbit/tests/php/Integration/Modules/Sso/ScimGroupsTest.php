<?php
/**
 * SCIM Groups and group-driven roles and teams (M6-T19).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sso;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Modules\Sso\Connections\ConnectionRepository;
use EditorialOrbit\Modules\Sso\Identity\IdentityLinkRepository;
use EditorialOrbit\Modules\Sso\Jobs\GroupRecalcJob;

/**
 * EO-SSO-012.
 */
final class ScimGroupsTest extends ScimTestCase {

	/**
	 * Approvers team.
	 *
	 * @var int
	 */
	private int $approvers = 0;

	/**
	 * Set up: rules as in the shared preconditions.
	 */
	public function set_up(): void {
		parent::set_up();
		$teams           = new TeamRepository();
		$this->approvers = $teams->insert( 'Approvers', 'approvers-' . wp_rand(), '', 1 );
		$content         = $teams->insert( 'Content team', 'content-' . wp_rand(), '', 1 );
		( new ConnectionRepository() )->update(
			$this->connection_id,
			array(
				'default_role' => 'author',
				'group_rules'  => array(
					array(
						'group'    => 'lumen-content-approvers',
						'role'     => 'eorb_approver',
						'team_ids' => array( $this->approvers ),
					),
					array(
						'group'    => 'lumen-content-team',
						'role'     => 'editor',
						'team_ids' => array( $content ),
					),
				),
			)
		);
	}

	/**
	 * A WordPress user ID by email.
	 *
	 * @param string $email Email.
	 */
	private function uid( string $email ): int {
		return (int) get_user_by( 'email', $email )->ID;
	}

	/**
	 * Role slugs of a user.
	 *
	 * @param int $user_id User.
	 * @return list<string>
	 */
	private function roles( int $user_id ): array {
		clean_user_cache( $user_id );

		return array_values( get_userdata( $user_id )->roles );
	}

	/**
	 * A new group with a member: rows stored and the member's role recalculated.
	 *
	 * @covers TC-SSO-012
	 */
	public function test_create_group_recalculates(): void {
		$maya = $this->scim_user( 'maya@lumen.com', 'Maya', 'Chen' );

		$response = $this->scim(
			'POST',
			'/Groups',
			array(
				'schemas'     => array( 'urn:ietf:params:scim:schemas:core:2.0:Group' ),
				'displayName' => 'lumen-content-approvers',
				'members'     => array( array( 'value' => $maya ) ),
			)
		);

		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( $maya, $response->get_data()['members'][0]['value'] );
		$this->assertSame( array( 'eorb_approver' ), $this->roles( $this->uid( 'maya@lumen.com' ) ) );
		$this->assertContains( $this->approvers, ( new TeamRepository() )->team_ids_for_user( $this->uid( 'maya@lumen.com' ) ) );

		$this->sign_in( 'administrator' );
		$groups = $this->call( 'GET', '/sso/scim-groups', array( 'connection_id' => $this->connection_id ) )->get_data();
		$this->assertSame( 'lumen-content-approvers', $groups[0]['display_name'] );
		$this->assertSame( 1, $groups[0]['members'] );
		$this->assertSame( 1, $groups[0]['used_by_rules'] );
	}

	/**
	 * PATCH add and remove members: both people recalculated at once.
	 *
	 * @covers TC-SSO-012b
	 */
	public function test_patch_members(): void {
		$maya   = $this->scim_user( 'maya@lumen.com', 'Maya', 'Chen' );
		$daniel = $this->scim_user( 'daniel@lumen.com', 'Daniel', 'Okafor' );
		$group  = $this->scim(
			'POST',
			'/Groups',
			array(
				'displayName' => 'lumen-content-approvers',
				'members'     => array( array( 'value' => $maya ) ),
			)
		)->get_data()['id'];

		$body     = str_replace( array( '{daniel}', '{maya}' ), array( $daniel, $maya ), (string) wp_json_encode( $this->fixture( 'okta-patch-group' ) ) );
		$response = $this->scim( 'PATCH', '/Groups/' . $group, $body );

		$this->assertSame( 204, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( 'eorb_approver' ), $this->roles( $this->uid( 'daniel@lumen.com' ) ) );
		$this->assertSame( array( 'author' ), $this->roles( $this->uid( 'maya@lumen.com' ) ) );
		$members = $this->scim( 'GET', '/Groups/' . $group )->get_data()['members'];
		$this->assertSame( array( $daniel ), array_column( $members, 'value' ) );
		global $wpdb;
		$actions = $wpdb->get_col( "SELECT action FROM {$wpdb->prefix}eorb_activity" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test check.
		$this->assertContains( 'scim.group_member_added', $actions );
		$this->assertContains( 'scim.group_member_removed', $actions );
		$this->assertContains( 'sso.role_changed', $actions );
	}

	/**
	 * A PUT with 500 members is recalculated in 3 batches of at most 200; re-running is safe.
	 *
	 * @covers TC-SSO-012c
	 */
	public function test_large_group_in_batches(): void {
		$jobs = $this->container()->get( JobScheduler::class );
		if ( ! $jobs->is_ready() ) {
			$this->markTestSkipped( 'Action Scheduler is not running in this environment.' );
		}
		$links    = new IdentityLinkRepository();
		$link_id  = ( new ConnectionRepository() )->find( $this->connection_id )->link_id();
		$members  = array();
		$user_ids = array();
		for ( $i = 0; $i < 500; $i++ ) {
			$user_id = wp_insert_user(
				array(
					'user_login' => 'bulk' . $i,
					'user_pass'  => 'x',
					'user_email' => "bulk{$i}@lumen.com",
					'role'       => 'author',
				)
			);
			$scim_id = wp_generate_uuid4();
			$links->insert(
				array(
					'connection_id' => $link_id,
					'object_type'   => 'user',
					'external_id'   => "bulk{$i}",
					'scim_id'       => $scim_id,
					'user_name'     => "bulk{$i}@lumen.com",
					'local_id'      => $user_id,
					'source'        => 'scim',
				)
			);
			$members[]  = array( 'value' => $scim_id );
			$user_ids[] = $user_id;
		}
		$group = $this->scim( 'POST', '/Groups', array( 'displayName' => 'lumen-content-approvers' ) )->get_data()['id'];
		$jobs->unschedule_matching( GroupRecalcJob::HOOK, array(), 'sso' );

		$response = $this->scim(
			'PUT',
			'/Groups/' . $group,
			array(
				'displayName' => 'lumen-content-approvers',
				'members'     => $members,
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$pending = $jobs->pending( GroupRecalcJob::HOOK, array(), 'sso' );
		$this->assertCount( 3, $pending );
		foreach ( $pending as $action ) {
			$this->assertLessThanOrEqual( 200, count( $action['payload']['user_ids'] ) );
		}
		$job = $this->container()->get( GroupRecalcJob::class );
		foreach ( $pending as $action ) {
			$job->handle( $action['payload'] );
			$job->handle( $action['payload'] );
		}
		$this->assertSame( array( 'eorb_approver' ), $this->roles( $user_ids[0] ) );
		$this->assertSame( array( 'eorb_approver' ), $this->roles( $user_ids[499] ) );
		$this->assertSame( array( 'eorb_approver' ), $this->roles( $user_ids[250] ) );
		$jobs->unschedule_matching( GroupRecalcJob::HOOK, array(), 'sso' );
	}

	/**
	 * Deleting a group used by a rule recalculates its members.
	 *
	 * @covers TC-SSO-012d
	 */
	public function test_delete_group(): void {
		$maya  = $this->scim_user( 'maya@lumen.com', 'Maya', 'Chen' );
		$group = $this->scim(
			'POST',
			'/Groups',
			array(
				'displayName' => 'lumen-content-approvers',
				'members'     => array( array( 'value' => $maya ) ),
			)
		)->get_data()['id'];
		$this->assertSame( array( 'eorb_approver' ), $this->roles( $this->uid( 'maya@lumen.com' ) ) );

		$response = $this->scim( 'DELETE', '/Groups/' . $group );

		$this->assertSame( 204, $response->get_status() );
		$this->assertSame( array( 'author' ), $this->roles( $this->uid( 'maya@lumen.com' ) ) );
		$this->assertNotContains( $this->approvers, ( new TeamRepository() )->team_ids_for_user( $this->uid( 'maya@lumen.com' ) ) );
		$this->assertSame( 404, $this->scim( 'GET', '/Groups/' . $group )->get_status() );
		$this->sign_in( 'administrator' );
		$this->assertSame( array(), $this->call( 'GET', '/sso/scim-groups', array( 'connection_id' => $this->connection_id ) )->get_data() );
	}

	/**
	 * Filter by displayName without members.
	 *
	 * @covers TC-SSO-012e
	 */
	public function test_filter_without_members(): void {
		$maya = $this->scim_user( 'maya@lumen.com', 'Maya', 'Chen' );
		$this->scim(
			'POST',
			'/Groups',
			array(
				'displayName' => 'Approvers',
				'members'     => array( array( 'value' => $maya ) ),
			)
		);
		$this->scim( 'POST', '/Groups', array( 'displayName' => 'Legal' ) );

		$response = $this->scim(
			'GET',
			'/Groups',
			null,
			null,
			array(
				'filter'             => 'displayName eq "Approvers"',
				'excludedAttributes' => 'members',
			)
		);

		$this->assertSame( 1, $response->get_data()['totalResults'] );
		$group = $response->get_data()['Resources'][0];
		$this->assertSame( 'Approvers', $group['displayName'] );
		$this->assertArrayNotHasKey( 'members', $group );
		$this->assertSame( 409, $this->scim( 'POST', '/Groups', array( 'displayName' => 'approvers' ) )->get_status() );
	}
}
