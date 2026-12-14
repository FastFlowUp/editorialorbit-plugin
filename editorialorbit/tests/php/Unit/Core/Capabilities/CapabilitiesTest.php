<?php
/**
 * Capability registry and default grants.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Capabilities;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * The registry matches the capabilities.md §2 matrix (unit level of TC-CORE-005).
 *
 * @covers TC-CORE-005
 */
final class CapabilitiesTest extends TestCase {

	/**
	 * The role matrix from docs/03-architecture/capabilities.md §2, without the administrator.
	 *
	 * @var array<string, list<string>>
	 */
	private const MATRIX = array(
		'editor'        => array(
			'eorb_view_plan',
			'eorb_view_timeline',
			'eorb_create_tasks',
			'eorb_edit_all_tasks',
			'eorb_manage_campaigns',
			'eorb_publish',
			'eorb_delete_comments',
			'eorb_manage_library',
			'eorb_manage_collections',
			'eorb_archive_assets',
			'eorb_view_analytics',
			'eorb_use_ai',
			'eorb_view_activity',
			'eorb_use_agents',
			'eorb_manage_redirects',
		),
		'eorb_approver' => array(
			'eorb_view_plan',
			'eorb_view_timeline',
			'eorb_approve',
			'eorb_view_analytics',
			'eorb_view_activity',
			'eorb_use_agents',
		),
		'author'        => array(
			'eorb_view_plan',
			'eorb_view_timeline',
			'eorb_create_tasks',
			'eorb_view_analytics',
			'eorb_use_ai',
			'eorb_view_activity',
			'eorb_use_agents',
		),
		'contributor'   => array(
			'eorb_view_plan',
			'eorb_create_tasks',
			'eorb_view_activity',
		),
	);

	protected function set_up(): void {
		parent::set_up();
		Functions\stubTranslationFunctions();
		do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- simulate core's init in a unit test.
	}

	/**
	 * Regression: capability checks run before `init` (the lock-out guard on
	 * `user_has_cap`), when translating labels would recurse through
	 * `_load_textdomain_just_in_time()` into capability checks again.
	 */
	public function test_before_init_labels_are_not_translated_or_cached(): void {
		Functions\when( 'did_action' )->justReturn( 0 );
		Functions\expect( '__' )->never();

		$capabilities = new Capabilities();

		$this->assertSame( 'eorb_view_plan', $capabilities->definitions()['eorb_view_plan']['label'] );
		$this->assertCount( 23, $capabilities->keys() );
	}

	public function test_registry_holds_the_23_stage_1_capabilities(): void {
		$keys = ( new Capabilities() )->keys();

		$this->assertCount( 23, $keys );
		foreach ( $keys as $cap ) {
			$this->assertStringStartsWith( 'eorb_', $cap );
		}
		$this->assertNotContains( 'eorb_submit_requests', $keys, 'Parked with Requests (R41).' );
		$this->assertNotContains( 'eorb_manage_requests', $keys, 'Parked with Requests (R41).' );
	}

	public function test_every_capability_has_a_label_and_module(): void {
		foreach ( ( new Capabilities() )->definitions() as $cap => $definition ) {
			$this->assertNotSame( '', $definition['label'], $cap );
			$this->assertNotSame( $cap, $definition['label'], $cap );
			$this->assertNotSame( '', $definition['module'], $cap );
		}
	}

	/**
	 * One source of plain capability labels (R561): every built-in capability is labelled,
	 * in the words Settings › Users & roles shows, without words we never show.
	 *
	 * @covers TC-SET-003b
	 */
	public function test_labels_are_the_plain_on_screen_words(): void {
		$labels = Capabilities::labels();
		$this->assertSame( ( new Capabilities() )->keys(), array_keys( $labels ) );
		foreach ( $labels as $cap => $label ) {
			$this->assertDoesNotMatchRegularExpression( '/eorb_|gate|detach|workflow|module/i', $label, $cap );
		}
		$this->assertSame( 'See the plan and tasks', $labels['eorb_view_plan'] );
		$this->assertSame( 'Approve tasks or ask for changes', $labels['eorb_approve'] );
		$this->assertStringStartsWith( 'Publish without approval', $labels['eorb_override_gate'] );
		$this->assertSame( $labels['eorb_manage_workflows'], ( new Capabilities() )->definitions()['eorb_manage_workflows']['label'] );
	}

	public function test_default_grants_match_the_matrix(): void {
		$grants = ( new Capabilities() )->default_grants();

		foreach ( self::MATRIX as $role => $caps ) {
			$expected = $caps;
			$actual   = $grants[ $role ] ?? array();
			sort( $expected );
			sort( $actual );
			$this->assertSame( $expected, $actual, $role );
		}
	}

	public function test_administrator_gets_every_capability(): void {
		$capabilities = new Capabilities();

		$this->assertSame( $capabilities->keys(), $capabilities->default_grants()['administrator'] );
	}

	public function test_override_gate_detach_and_admin_screens_are_administrator_only(): void {
		$capabilities = new Capabilities();

		foreach ( array( 'eorb_override_gate', 'eorb_detach_post', 'eorb_manage_sso', 'eorb_manage_sign_in', 'eorb_manage_settings', 'eorb_manage_integrations', 'eorb_manage_workflows' ) as $cap ) {
			$this->assertSame( array( 'administrator' ), $capabilities->roles_for( $cap ), $cap );
		}
	}

	public function test_approver_base_caps_have_no_publish_posts(): void {
		$base = Capabilities::approver_base_caps();

		$this->assertTrue( $base['read'] );
		$this->assertTrue( $base['edit_posts'] );
		$this->assertTrue( $base['edit_others_posts'] );
		$this->assertTrue( $base['read_private_posts'] );
		$this->assertArrayNotHasKey( 'upload_files', $base ); // An explicit false would strip it from administrators (R176).
		$this->assertArrayNotHasKey( 'publish_posts', $base );
	}

	public function test_authors_lack_eorb_publish(): void {
		$this->assertNotContains( 'eorb_publish', ( new Capabilities() )->default_grants()['author'] );
	}

	public function test_filter_can_add_a_capability_with_defaults(): void {
		Filters\expectApplied( 'eorb_capabilities' )->once()->andReturnUsing(
			static function ( array $definitions ): array {
				$definitions['eorb_x']      = array(
					'label'    => 'X',
					'module'   => 'core',
					'defaults' => array( 'author' ),
				);
				$definitions['not_ours']    = array( 'label' => 'Nope' );
				$definitions['eorb_broken'] = 'not an array';
				return $definitions;
			}
		);

		$capabilities = new Capabilities();

		$this->assertTrue( $capabilities->has( 'eorb_x' ) );
		$this->assertFalse( $capabilities->has( 'not_ours' ) );
		$this->assertFalse( $capabilities->has( 'eorb_broken' ) );
		$this->assertContains( 'eorb_x', $capabilities->default_grants()['author'] );
		$this->assertContains( 'eorb_x', $capabilities->default_grants()['administrator'] );
	}

	public function test_grants_filter_cannot_take_capabilities_from_administrators(): void {
		Filters\expectApplied( 'eorb_default_role_grants' )->once()->andReturn(
			array(
				'administrator' => array(),
				'author'        => array( 'eorb_view_plan', 'eorb_unknown' ),
			)
		);

		$grants = ( new Capabilities() )->default_grants();

		$this->assertCount( 23, $grants['administrator'] );
		$this->assertSame( array( 'eorb_view_plan' ), $grants['author'] );
	}

	/**
	 * TC-CORE-005h at unit level: `manage_options` holders get every `eorb_*` capability.
	 *
	 * @covers TC-CORE-005h
	 */
	public function test_lockout_guard_grants_everything_to_manage_options_holders(): void {
		$capabilities = new Capabilities();

		$admin = $capabilities->grant_all_to_site_admins(
			array(
				'manage_options' => true,
				'eorb_publish'   => false,
			)
		);
		foreach ( $capabilities->keys() as $cap ) {
			$this->assertTrue( $admin[ $cap ], $cap );
		}

		$editor = $capabilities->grant_all_to_site_admins( array( 'edit_others_posts' => true ) );
		$this->assertSame( array( 'edit_others_posts' => true ), $editor );
	}
}
