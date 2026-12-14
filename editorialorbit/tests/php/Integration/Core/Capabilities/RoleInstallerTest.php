<?php
/**
 * Installing, topping up and removing roles and capabilities in real WordPress.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Capabilities;

use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\CapabilitiesServiceProvider;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Plugin;
use WP_UnitTestCase;

/**
 * EO-CORE-005 against `wp_user_roles`.
 */
final class RoleInstallerTest extends WP_UnitTestCase {

	/**
	 * The role matrix from docs/03-architecture/capabilities.md §2 (administrator: everything).
	 *
	 * @var array<string, list<string>>
	 */
	private const MATRIX = array(
		'editor'        => array( 'eorb_view_plan', 'eorb_view_timeline', 'eorb_create_tasks', 'eorb_edit_all_tasks', 'eorb_manage_campaigns', 'eorb_publish', 'eorb_delete_comments', 'eorb_manage_library', 'eorb_manage_collections', 'eorb_archive_assets', 'eorb_view_analytics', 'eorb_use_ai', 'eorb_view_activity', 'eorb_use_agents', 'eorb_manage_redirects' ),
		'eorb_approver' => array( 'eorb_view_plan', 'eorb_view_timeline', 'eorb_approve', 'eorb_view_analytics', 'eorb_view_activity', 'eorb_use_agents' ),
		'author'        => array( 'eorb_view_plan', 'eorb_view_timeline', 'eorb_create_tasks', 'eorb_view_analytics', 'eorb_use_ai', 'eorb_view_activity', 'eorb_use_agents' ),
		'contributor'   => array( 'eorb_view_plan', 'eorb_create_tasks', 'eorb_view_activity' ),
		'subscriber'    => array(),
	);

	/**
	 * Installer under test.
	 *
	 * @var RoleInstaller
	 */
	private RoleInstaller $installer;

	public function set_up(): void {
		parent::set_up();
		Plugin::instance()->add_provider( new CapabilitiesServiceProvider() );
		self::strip();
		$this->installer = new RoleInstaller( new Capabilities() );
		$this->installer->install();
	}

	public function tear_down(): void {
		remove_all_filters( 'eorb_capabilities' );
		parent::tear_down();
		wp_roles()->for_site();
	}

	/**
	 * Fresh activation: Approver role and the full matrix.
	 *
	 * @covers TC-CORE-005
	 */
	public function test_fresh_activation_installs_the_matrix(): void {
		$approver = get_role( 'eorb_approver' );
		$this->assertNotNull( $approver );
		$this->assertSame( 'Approver', wp_roles()->role_names['eorb_approver'] );
		foreach ( array( 'read', 'edit_posts', 'edit_others_posts', 'read_private_posts' ) as $cap ) {
			$this->assertTrue( $approver->has_cap( $cap ), $cap );
		}
		$this->assertFalse( $approver->has_cap( 'publish_posts' ) );
		$this->assertFalse( $approver->has_cap( 'upload_files' ) );

		$all = ( new Capabilities() )->keys();
		$this->assertCount( 23, $all );
		foreach ( $all as $cap ) {
			$this->assertTrue( get_role( 'administrator' )->has_cap( $cap ), "administrator: $cap" );
			foreach ( self::MATRIX as $role => $grants ) {
				$this->assertSame( in_array( $cap, $grants, true ), get_role( $role )->has_cap( $cap ), "$role: $cap" );
			}
		}
		$this->assertTrue( get_role( 'administrator' )->has_cap( 'eorb_override_gate' ) );
		$this->assertTrue( get_role( 'administrator' )->has_cap( 'eorb_detach_post' ) );
	}

	/**
	 * Authors keep `publish_posts` but lack `eorb_publish` (capability part of TC-CORE-005b).
	 *
	 * @covers TC-CORE-005b
	 */
	public function test_authors_keep_publish_posts_without_eorb_publish(): void {
		$author = self::factory()->user->create_and_get( array( 'role' => 'author' ) );

		$this->assertTrue( user_can( $author, 'publish_posts' ) );
		$this->assertFalse( user_can( $author, 'eorb_publish' ) );
	}

	/**
	 * Uninstall with delete-all-data: Approver-only users become Subscribers, others keep their role.
	 *
	 * @covers TC-CORE-005c
	 */
	public function test_uninstall_moves_approvers_to_subscriber(): void {
		$approver1 = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$ed1       = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_userdata( $ed1 )->add_role( 'eorb_approver' );

		update_option( 'eorb_settings_general', array( 'delete_data_on_uninstall' => true ) );
		\EditorialOrbit\Bootstrap\Uninstaller::run();

		$this->assertNull( get_role( 'eorb_approver' ) );
		clean_user_cache( $approver1 );
		clean_user_cache( $ed1 );
		$this->assertSame( array( 'subscriber' ), array_values( get_userdata( $approver1 )->roles ) );
		$this->assertSame( array( 'editor' ), array_values( get_userdata( $ed1 )->roles ) );
		foreach ( wp_roles()->role_objects as $role ) {
			foreach ( array_keys( $role->capabilities ) as $cap ) {
				$this->assertStringStartsNotWith( 'eorb_', (string) $cap, $role->name );
			}
		}
	}

	/**
	 * Admin changes survive an update; only new capabilities are added, with their defaults.
	 *
	 * @covers TC-CORE-005d
	 */
	public function test_top_up_keeps_admin_changes_and_adds_new_caps(): void {
		get_role( 'author' )->remove_cap( 'eorb_create_tasks' );

		add_filter(
			'eorb_capabilities',
			static function ( array $definitions ): array {
				$definitions['eorb_x'] = array(
					'label'    => 'X',
					'module'   => 'core',
					'defaults' => array( 'editor' ),
				);
				return $definitions;
			}
		);

		$added = ( new RoleInstaller( new Capabilities() ) )->top_up();
		$this->assertSame( array( 'eorb_x' ), $added );

		$this->assertFalse( get_role( 'author' )->has_cap( 'eorb_create_tasks' ) );
		$this->assertTrue( get_role( 'editor' )->has_cap( 'eorb_x' ) );
		$this->assertTrue( get_role( 'administrator' )->has_cap( 'eorb_x' ) );
		$this->assertFalse( get_role( 'author' )->has_cap( 'eorb_x' ) );

		$this->installer->install();
		$this->assertFalse( get_role( 'author' )->has_cap( 'eorb_create_tasks' ), 'Re-activation keeps it too.' );
	}

	/**
	 * The `admin_init` top-up is hooked, so an admin request after an update installs new caps.
	 *
	 * @covers TC-CORE-005d
	 */
	public function test_top_up_runs_on_admin_init(): void {
		$provider = null;
		foreach ( Plugin::instance()->providers() as $candidate ) {
			if ( $candidate instanceof CapabilitiesServiceProvider ) {
				$provider = $candidate;
			}
		}
		$this->assertNotNull( $provider );
		$this->assertNotFalse( has_action( 'admin_init', array( $provider, 'top_up' ) ) );

		get_role( 'editor' )->remove_cap( 'eorb_publish' );
		get_role( 'administrator' )->remove_cap( 'eorb_publish' );

		// Call the hooked callback directly: firing admin_init wholesale sends headers in tests.
		$provider->top_up();

		$this->assertTrue( get_role( 'editor' )->has_cap( 'eorb_publish' ), 'No role held it, so it counts as new.' );
	}

	/**
	 * Lock-out guard: an administrator role edited to drop `eorb_publish` still passes.
	 *
	 * @covers TC-CORE-005h
	 */
	public function test_lockout_guard_for_administrators(): void {
		get_role( 'administrator' )->remove_cap( 'eorb_publish' );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertTrue( user_can( $admin, 'eorb_publish' ) );

		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->assertFalse( user_can( $editor, 'eorb_override_gate' ) );
	}

	/**
	 * Remove every trace so each test starts from a fresh install.
	 */
	private static function strip(): void {
		remove_role( 'eorb_approver' );
		foreach ( wp_roles()->role_objects as $role ) {
			foreach ( array_keys( $role->capabilities ) as $cap ) {
				if ( str_starts_with( (string) $cap, 'eorb_' ) ) {
					$role->remove_cap( (string) $cap );
				}
			}
		}
	}

	/**
	 * An administrator who is also an Approver keeps `upload_files`, and the explicit false
	 * that earlier versions stored on the role is removed on the next top-up (R176).
	 */
	public function test_approver_role_does_not_strip_uploads_from_administrators(): void {
		$approver = get_role( 'eorb_approver' );
		$approver->add_cap( 'upload_files', false );

		$this->installer->top_up();

		$approver = get_role( 'eorb_approver' );
		$this->assertArrayNotHasKey( 'upload_files', $approver->capabilities );
		$this->assertFalse( $approver->has_cap( 'upload_files' ) );

		$user = self::factory()->user->create_and_get( array( 'role' => 'administrator' ) );
		$user->add_role( 'eorb_approver' );
		$this->assertTrue( user_can( $user, 'upload_files' ) );
	}
}
