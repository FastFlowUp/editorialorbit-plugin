<?php
/**
 * Accounts on first sign-in, linking and group rules through the shared sign-in finisher
 * (M6-T08, M6-T09).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sso;

use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Modules\Sso\Connections\ConnectionRepository;
use EditorialOrbit\Modules\Sso\Identity\Attributes;
use EditorialOrbit\Modules\Sso\Identity\IdentityLinkRepository;
use EditorialOrbit\Modules\Sso\Login\LoginErrors;
use EditorialOrbit\Modules\Sso\Login\SignInFinisher;

/**
 * EO-SSO-005, EO-SSO-006, EO-SSO-010.
 */
final class IdentityTest extends SsoTestCase {

	/**
	 * Run a sign-in through the finisher.
	 *
	 * @param int                  $connection_id Connection.
	 * @param array<string, mixed> $values        Attributes.
	 * @param array<string, mixed> $relay         Relay.
	 */
	private function sign_in_as( int $connection_id, array $values, array $relay = array() ): void {
		$connection = ( new ConnectionRepository() )->find( $connection_id );
		$this->assertNotNull( $connection );
		try {
			$this->container()->get( SignInFinisher::class )->complete(
				$connection,
				new Attributes( array_merge( array( 'email_verified' => true ), $values ) ),
				$relay
			);
			$this->fail( 'The finisher must end with a response.' );
		} catch ( ResponseSent $sent ) {
			unset( $sent );
		}
	}

	/**
	 * The reason behind the login page the responder was sent to.
	 */
	private function error_reason(): ?string {
		$query = (string) wp_parse_url( $this->responder->location, PHP_URL_QUERY );
		parse_str( $query, $args );

		return isset( $args['eorb_sso_error'] ) ? LoginErrors::reason_for( (string) $args['eorb_sso_error'] ) : null;
	}

	/**
	 * A new person gets an account with the default role and a link.
	 *
	 * @covers TC-SSO-005
	 */
	public function test_first_sign_in_creates_account(): void {
		$id = $this->connection( array( 'default_role' => 'author' ) );

		$this->sign_in_as(
			$id,
			array(
				'external_id' => 'kc-newhire',
				'email'       => 'newhire@lumen.com',
				'first_name'  => 'New',
				'last_name'   => 'Hire',
			)
		);

		$user = get_user_by( 'email', 'newhire@lumen.com' );
		$this->assertNotFalse( $user );
		$this->assertSame( 'newhire', $user->user_login );
		$this->assertSame( array( 'author' ), array_values( $user->roles ) );
		$this->assertSame( $user->ID, get_current_user_id() );
		$link = ( new IdentityLinkRepository() )->find_user( $id, 'kc-newhire' );
		$this->assertSame( $user->ID, $link['local_id'] ?? 0 );
	}

	/**
	 * With nothing chosen, a new account can only read.
	 *
	 * @covers TC-SSO-005h
	 */
	public function test_new_accounts_are_subscribers_by_default(): void {
		$this->sign_in( 'administrator' );
		$made = $this->call(
			'POST',
			'/sso/connections',
			array(
				'name'     => 'Lumen',
				'protocol' => 'saml',
			)
		);
		$this->assertSame( 201, $made->get_status() );
		$this->assertSame( 'subscriber', $made->get_data()['default_role'] );
		wp_set_current_user( 0 );

		$this->sign_in_as(
			(int) $made->get_data()['id'],
			array(
				'external_id' => 'kc-newhire',
				'email'       => 'newhire@lumen.com',
			)
		);

		$this->assertSame( array( 'subscriber' ), array_values( get_user_by( 'email', 'newhire@lumen.com' )->roles ) );
	}

	/**
	 * An existing user with a verified email in an allowed domain is linked.
	 *
	 * @covers TC-SSO-005b
	 */
	public function test_existing_user_is_linked(): void {
		$id   = $this->connection();
		$maya = self::factory()->user->create(
			array(
				'user_email' => 'maya@lumen.com',
				'role'       => 'editor',
			)
		);

		$this->sign_in_as(
			$id,
			array(
				'external_id' => 'kc-maya',
				'email'       => 'maya@lumen.com',
			)
		);

		$this->assertSame( $maya, get_current_user_id() );
		$this->assertSame( 1, count( get_users( array( 'search' => 'maya@lumen.com' ) ) ) );
		$this->assertSame( $maya, ( new IdentityLinkRepository() )->find_user( $id, 'kc-maya' )['local_id'] ?? 0 );
	}

	/**
	 * Administrators are never linked by email.
	 *
	 * @covers TC-SSO-005c
	 */
	public function test_administrator_not_linked_by_email(): void {
		$id = $this->connection();
		self::factory()->user->create(
			array(
				'user_email' => 'sam@lumen.com',
				'role'       => 'administrator',
			)
		);

		$this->sign_in_as(
			$id,
			array(
				'external_id' => 'kc-sam',
				'email'       => 'sam@lumen.com',
			)
		);

		$this->assertSame( 'email_in_use', $this->error_reason() );
		$this->assertNull( ( new IdentityLinkRepository() )->find_user( $id, 'kc-sam' ) );
		$this->assertSame( 0, get_current_user_id() );
	}

	/**
	 * JIT off: no account.
	 *
	 * @covers TC-SSO-005d
	 */
	public function test_jit_off_refuses(): void {
		$id = $this->connection( array( 'jit_enabled' => 0 ) );

		$this->sign_in_as(
			$id,
			array(
				'external_id' => 'kc-newhire',
				'email'       => 'newhire@lumen.com',
			)
		);

		$this->assertSame( 'no_account', $this->error_reason() );
		$this->assertFalse( get_user_by( 'email', 'newhire@lumen.com' ) );
	}

	/**
	 * A domain outside the list gets nothing.
	 *
	 * @covers TC-SSO-005e
	 */
	public function test_other_domain_refused(): void {
		$id = $this->connection();

		$this->sign_in_as(
			$id,
			array(
				'external_id' => 'kc-outsider',
				'email'       => 'x@other.com',
			)
		);

		$this->assertSame( 'domain_not_allowed', $this->error_reason() );
		$this->assertFalse( get_user_by( 'email', 'x@other.com' ) );
	}

	/**
	 * Login clashes get a number, never the full email.
	 *
	 * @covers TC-SSO-005f
	 */
	public function test_login_gets_a_number(): void {
		$id = $this->connection();
		self::factory()->user->create( array( 'user_login' => 'maya.chen' ) );
		self::factory()->user->create( array( 'user_login' => 'maya.chen1' ) );

		$this->sign_in_as(
			$id,
			array(
				'external_id' => 'kc-mc',
				'email'       => 'maya.chen@lumen.com',
			)
		);

		$this->assertSame( 'maya.chen2', get_user_by( 'email', 'maya.chen@lumen.com' )->user_login ?? '' );
	}

	/**
	 * Profile changes are applied; a clashing email is skipped.
	 *
	 * @covers TC-SSO-005g
	 */
	public function test_profile_updates(): void {
		$id     = $this->connection();
		$daniel = self::factory()->user->create(
			array(
				'user_email' => 'daniel@lumen.com',
				'last_name'  => 'Okafor',
			)
		);
		self::factory()->user->create( array( 'user_email' => 'taken@lumen.com' ) );
		$this->sign_in_as(
			$id,
			array(
				'external_id' => 'kc-daniel',
				'email'       => 'daniel@lumen.com',
			)
		);

		$this->sign_in_as(
			$id,
			array(
				'external_id' => 'kc-daniel',
				'email'       => 'daniel.o@lumen.com',
				'last_name'   => 'Okafor-Smith',
			)
		);
		$user = get_userdata( $daniel );
		$this->assertSame( 'daniel.o@lumen.com', $user->user_email );
		$this->assertSame( 'Okafor-Smith', $user->last_name );

		$this->sign_in_as(
			$id,
			array(
				'external_id' => 'kc-daniel',
				'email'       => 'taken@lumen.com',
			)
		);
		$this->assertSame( 'daniel.o@lumen.com', get_userdata( $daniel )->user_email );
	}

	/**
	 * First matching rule gives the role; every match adds teams.
	 *
	 * @covers TC-SSO-006b
	 */
	public function test_first_rule_role_all_rule_teams(): void {
		$teams     = new TeamRepository();
		$approvers = $teams->insert( 'Approvers', 'approvers', '', 1 );
		$content   = $teams->insert( 'Content team', 'content-team', '', 1 );
		$id        = $this->connection(
			array(
				'group_rules' => array(
					array(
						'group'    => 'lumen-content-approvers',
						'role'     => 'eorb_approver',
						'team_ids' => array( $approvers ),
					),
					array(
						'group'    => 'lumen-content-team',
						'role'     => 'editor',
						'team_ids' => array( $content ),
					),
				),
			)
		);

		$this->sign_in_as(
			$id,
			array(
				'external_id' => 'kc-maya',
				'email'       => 'maya@lumen.com',
				'groups'      => array( 'lumen-content-team', 'lumen-content-approvers' ),
			)
		);

		$user = get_user_by( 'email', 'maya@lumen.com' );
		$this->assertSame( array( 'eorb_approver' ), array_values( $user->roles ) );
		$this->assertEqualsCanonicalizing( array( $approvers, $content ), $teams->team_ids_for_user( $user->ID ) );
	}

	/**
	 * Leaving a group removes its team and role; teams added by hand stay.
	 *
	 * @covers TC-SSO-006c
	 */
	public function test_removed_group_keeps_manual_team(): void {
		$teams   = new TeamRepository();
		$content = $teams->insert( 'Content team', 'content-team', '', 1 );
		$legal   = $teams->insert( 'Legal', 'legal', '', 1 );
		$id      = $this->connection(
			array(
				'default_role' => 'author',
				'group_rules'  => array(
					array(
						'group'    => 'lumen-content-team',
						'role'     => 'editor',
						'team_ids' => array( $content ),
					),
				),
			)
		);
		$this->sign_in_as(
			$id,
			array(
				'external_id' => 'kc-daniel',
				'email'       => 'daniel@lumen.com',
				'groups'      => array( 'lumen-content-team' ),
			)
		);
		$daniel = get_user_by( 'email', 'daniel@lumen.com' )->ID;
		$teams->add_members( $legal, array( $daniel ), 1 );

		$this->sign_in_as(
			$id,
			array(
				'external_id' => 'kc-daniel',
				'email'       => 'daniel@lumen.com',
				'groups'      => array(),
			)
		);

		$this->assertSame( array( 'author' ), array_values( get_userdata( $daniel )->roles ) );
		$this->assertSame( array( $legal ), $teams->team_ids_for_user( $daniel ) );
	}

	/**
	 * The emergency admin keeps Administrator whatever the groups say.
	 *
	 * @covers TC-SSO-006e
	 */
	public function test_emergency_admin_role_unchanged(): void {
		$admin = self::factory()->user->create(
			array(
				'role'       => 'administrator',
				'user_email' => 'admin@lumen.com',
			)
		);
		update_option( 'eorb_settings_auth', array( 'emergency_admin_id' => $admin ) );
		$id = $this->connection(
			array(
				'group_rules' => array(
					array(
						'group'    => 'lumen-content-team',
						'role'     => 'editor',
						'team_ids' => array(),
					),
				),
			)
		);
		( new IdentityLinkRepository() )->insert(
			array(
				'connection_id' => $id,
				'object_type'   => 'user',
				'external_id'   => 'kc-admin',
				'local_id'      => $admin,
			)
		);

		$this->sign_in_as(
			$id,
			array(
				'external_id' => 'kc-admin',
				'email'       => 'admin@lumen.com',
				'groups'      => array( 'lumen-content-team' ),
			)
		);

		$this->assertSame( array( 'administrator' ), array_values( get_userdata( $admin )->roles ) );
	}

	/**
	 * A stored rule for Administrator gives nothing: the next matching rule or the default role
	 * applies, and someone an administrator promoted keeps that role on their next sign-in.
	 *
	 * @covers TC-SSO-006g
	 */
	public function test_provider_never_gives_or_takes_administrator(): void {
		$id    = $this->connection(
			array(
				'default_role' => 'author',
				'group_rules'  => array(
					array(
						'group'    => 'it-admins',
						'role'     => 'administrator',
						'team_ids' => array(),
					),
				),
			)
		);
		$aisha = array(
			'external_id' => 'kc-aisha',
			'email'       => 'aisha@lumen.com',
			'groups'      => array( 'it-admins' ),
		);

		$this->sign_in_as( $id, $aisha );
		$user = get_user_by( 'email', 'aisha@lumen.com' );
		$this->assertSame( array( 'author' ), array_values( $user->roles ) );

		$user->set_role( 'administrator' );
		$this->sign_in_as(
			$id,
			array_merge(
				$aisha,
				array(
					'groups' => array(),
					'email'  => 'other@lumen.com',
				)
			)
		);
		$this->assertSame( $user->ID, get_current_user_id() );
		$this->assertSame( array( 'administrator' ), array_values( get_userdata( $user->ID )->roles ) );
		$this->assertSame( 'aisha@lumen.com', get_userdata( $user->ID )->user_email, 'The provider can\'t change an administrator\'s email.' );
	}

	/**
	 * A rule naming a deleted team still gives its role.
	 *
	 * @covers TC-SSO-006f
	 */
	public function test_deleted_team_skipped(): void {
		$teams = new TeamRepository();
		$gone  = $teams->insert( 'Gone', 'gone', '', 1 );
		$teams->soft_delete( $gone );
		$id = $this->connection(
			array(
				'group_rules' => array(
					array(
						'group'    => 'g',
						'role'     => 'editor',
						'team_ids' => array( $gone ),
					),
				),
			)
		);

		$this->sign_in_as(
			$id,
			array(
				'external_id' => 'kc-p',
				'email'       => 'p@lumen.com',
				'groups'      => array( 'g' ),
			)
		);

		$user = get_user_by( 'email', 'p@lumen.com' );
		$this->assertSame( array( 'editor' ), array_values( $user->roles ) );
		$this->assertSame( array(), $teams->team_ids_for_user( $user->ID ) );
	}

	/**
	 * `redirect_to` off the site lands on the landing page.
	 *
	 * @covers TC-SSO-010d
	 */
	public function test_external_redirect_ignored(): void {
		$id = $this->connection();

		$this->sign_in_as(
			$id,
			array(
				'external_id' => 'kc-n',
				'email'       => 'n@lumen.com',
			),
			array( 'r' => 'https://evil.example/' )
		);

		$this->assertStringNotContainsString( 'evil.example', $this->responder->location );
		$this->assertStringStartsWith( home_url(), $this->responder->location );
	}

	/**
	 * A turned-off person is refused.
	 *
	 * @covers TC-SSO-013c
	 */
	public function test_turned_off_refused(): void {
		$id = $this->connection();
		$this->sign_in_as(
			$id,
			array(
				'external_id' => 'kc-d',
				'email'       => 'd@lumen.com',
			)
		);
		$user_id = get_current_user_id();
		wp_set_current_user( 0 );
		update_user_meta( $user_id, 'eorb_sso_deactivated', array( 'at' => '2026-12-01 00:00:00' ) );

		$this->sign_in_as(
			$id,
			array(
				'external_id' => 'kc-d',
				'email'       => 'd@lumen.com',
			)
		);

		$this->assertSame( 'account_turned_off', $this->error_reason() );
		$this->assertSame( 0, get_current_user_id() );
	}
}
