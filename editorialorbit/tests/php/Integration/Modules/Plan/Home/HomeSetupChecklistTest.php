<?php
/**
 * `GET /home` → `setup_checklist` (EO-CORE-012, SCR-CORE-05).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan\Home;

use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Core\Onboarding\OnboardingService;
use EditorialOrbit\Core\Settings\SettingsServiceProvider;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Core\Activity\ActivityControllerTest;

/**
 * The Home setup checklist comes from the server, with its dismissal (M1-T55).
 */
final class HomeSetupChecklistTest extends HomeTestCase {

	public function set_up(): void {
		parent::set_up();
		ActivityControllerTest::boot_providers( array( SettingsServiceProvider::class ) );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();
		delete_option( OnboardingService::OPTION );
	}

	public function tear_down(): void {
		delete_option( OnboardingService::OPTION );
		parent::tear_down();
	}

	/**
	 * `GET /home?tab=my_work` data.
	 *
	 * @return array<string, mixed>
	 */
	private function home(): array {
		$response = $this->call( 'GET', '/home', array( 'tab' => 'my_work' ) );
		$this->assertSame( 200, $response->get_status() );

		return $response->get_data();
	}

	/**
	 * Admins get the checklist: the available wizard steps, "Invite your team" included; what
	 * the wizard marked done or skipped shows.
	 *
	 * @covers TC-PLAN-038c
	 * @covers TC-CORE-012c
	 */
	public function test_admin_gets_the_checklist_with_wizard_progress(): void {
		$admin   = $this->sign_in( 'administrator' );
		$service = Plugin::instance()->container()->get( OnboardingService::class );

		$data = $this->home();
		$this->assertArrayHasKey( 'setup_checklist', $data );
		$checklist = $data['setup_checklist'];
		$keys      = array_column( $checklist['items'], 'key' );

		$this->assertContains( 'modules', $keys );
		$this->assertContains( 'team', $keys );
		$loader  = Plugin::instance()->container()->get( ModuleLoader::class );
		$keys_on = $loader->is_effective( 'storage' ) || $loader->is_effective( 'ai' ) || $loader->is_effective( 'analytics' );
		$this->assertSame( $keys_on, in_array( 'service_keys', $keys, true ), 'The keys step only while a module takes keys.' );
		$this->assertFalse( $checklist['dismissed'] );
		$this->assertFalse( $checklist['completed'] );
		$this->assertSame( count( $keys ), $checklist['total'] );

		$service->mark( 'modules', 'done', $admin );
		$service->mark( 'statuses_roles', 'skipped', $admin );
		$service->complete( array(), null, $admin );

		$items = array_column( $this->home()['setup_checklist']['items'], null, 'key' );
		$this->assertTrue( $items['modules']['done'] );
		$this->assertFalse( $items['statuses_roles']['done'] );
		$this->assertTrue( $items['statuses_roles']['skipped'] );
		$this->assertFalse( $items['team']['done'], 'Other accounts alone don\'t count: nobody was invited (R258).' );

		// Someone invited (wizard or Users › Add New) ticks "Invite your team".
		update_user_meta( self::factory()->user->create( array( 'role' => 'author' ) ), OnboardingService::INVITED_META, $admin );
		$items = array_column( $this->home()['setup_checklist']['items'], null, 'key' );
		$this->assertTrue( $items['team']['done'] );
	}

	/**
	 * Dismiss (`POST /onboarding/complete` `{dismiss_checklist: true}`) is stored on the
	 * server, so it holds in any browser.
	 */
	public function test_dismissal_comes_back_from_the_server(): void {
		$this->sign_in( 'administrator' );

		$response = $this->call( 'POST', '/onboarding/complete', array( 'dismiss_checklist' => true ) );
		$this->assertSame( 200, $response->get_status() );

		$this->assertTrue( $this->home()['setup_checklist']['dismissed'] );
	}

	/**
	 * People who can't manage settings never get it.
	 *
	 * @covers TC-CORE-012f
	 */
	public function test_editor_gets_no_checklist(): void {
		$this->sign_in( 'editor' );

		$this->assertArrayNotHasKey( 'setup_checklist', $this->home() );
	}
}
