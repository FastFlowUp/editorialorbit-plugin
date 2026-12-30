<?php
/**
 * The onboarding wizard's routes and state against real WordPress (inside wp-env).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Onboarding;

use EditorialOrbit\Bootstrap\Activator;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Core\Onboarding\OnboardingService;
use EditorialOrbit\Core\Settings\SettingsServiceProvider;
use EditorialOrbit\Modules\ConnectedSite\SiteMode;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Core\Rest\RestTestCase;

/**
 * EO-CORE-012 (M1-T55): `GET /onboarding`, `POST /onboarding/steps/{key}`,
 * `POST /onboarding/complete`, `POST /onboarding/reset` and the redirect after activation.
 */
final class OnboardingTest extends RestTestCase {

	public function set_up(): void {
		parent::set_up();

		Plugin::instance()->add_provider( new SettingsServiceProvider() );
		foreach ( Plugin::instance()->providers() as $provider ) {
			if ( $provider instanceof SettingsServiceProvider ) {
				$provider->boot(); // Hooks are reset between tests; add the route hook again.
			}
		}

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();

		delete_option( OnboardingService::OPTION );
		delete_option( SiteMode::OPTION );
		delete_transient( OnboardingService::REDIRECT_TRANSIENT );
	}

	public function tear_down(): void {
		delete_option( OnboardingService::OPTION );
		delete_option( SiteMode::OPTION );
		delete_transient( OnboardingService::REDIRECT_TRANSIENT );
		parent::tear_down();
	}

	/**
	 * Sign in with a role.
	 *
	 * @param string $role Role.
	 */
	/**
	 * Whether a module that takes keys (storage, AI, analytics) runs on this test site: the keys
	 * step follows it, and those modules arrive with their milestones.
	 */
	private static function keys_module_on(): bool {
		$loader = Plugin::instance()->container()->get( ModuleLoader::class );
		foreach ( array( 'storage', 'ai', 'analytics' ) as $module ) {
			if ( $loader->is_effective( $module ) ) {
				return true;
			}
		}

		return false;
	}

	private function as_role( string $role ): int {
		$user = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $user );

		return $user;
	}

	/**
	 * Steps of a response, by key.
	 *
	 * @param array<string, mixed> $data Response data.
	 * @return array<string, array<string, mixed>>
	 */
	private static function steps( array $data ): array {
		$steps = array();
		foreach ( $data['steps'] as $step ) {
			$steps[ $step['key'] ] = $step;
		}

		return $steps;
	}

	/**
	 * Fresh site: every step open; the keys step is unavailable while no module takes keys.
	 *
	 * @covers TC-CORE-012
	 * @covers TC-SET-008k
	 */
	public function test_fresh_state_lists_the_steps_and_hides_the_keys_step(): void {
		$this->as_role( 'administrator' );

		$response = $this->call( 'GET', '/onboarding' );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();

		$this->assertFalse( $data['completed'] );
		$this->assertFalse( $data['dismissed_checklist'] );
		$this->assertSame( OnboardingService::STEPS, array_column( $data['steps'], 'key' ) );
		$this->assertSame( 'site_mode', $data['current'], 'Setup asks first whether this is the main site.' );

		$steps = self::steps( $data );
		$this->assertTrue( $steps['site_mode']['available'] );
		$this->assertSame( self::keys_module_on(), $steps['service_keys']['available'] );
		$this->assertTrue( $steps['modules']['available'] );
		$this->assertTrue( $steps['statuses_roles']['available'] );
		foreach ( $steps as $step ) {
			$this->assertFalse( $step['done'] );
			$this->assertFalse( $step['skipped'] );
		}
	}

	/**
	 * The keys step is available once a module that takes keys (storage, AI, analytics) is on.
	 *
	 * @covers TC-CORE-012b
	 */
	public function test_keys_step_follows_the_modules_that_take_keys(): void {
		$none = new OnboardingService( static fn(): bool => false );
		$ai   = new OnboardingService( static fn( string $module ): bool => 'ai' === $module );

		$this->assertFalse( $none->is_available( 'service_keys' ) );
		$this->assertTrue( $ai->is_available( 'service_keys' ) );
	}

	/**
	 * Skip one step, finish another, close setup: skipped is recorded, nothing else saved,
	 * the wizard doesn't reopen.
	 *
	 * @covers TC-SET-008l
	 * @covers TC-CORE-012c
	 */
	public function test_skip_and_close_records_progress_and_completes(): void {
		$user    = $this->as_role( 'administrator' );
		$modules = get_option( 'eorb_modules' );

		$response = $this->call( 'POST', '/onboarding/steps/modules', array( 'status' => 'done' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'statuses_roles', $response->get_data()['current'] );

		$response = $this->call( 'POST', '/onboarding/steps/statuses_roles', array( 'status' => 'skipped' ) );
		$data     = $response->get_data();
		$steps    = self::steps( $data );
		$this->assertTrue( $steps['modules']['done'] );
		$this->assertTrue( $steps['statuses_roles']['skipped'] );
		$this->assertSame( 'workflow', $data['current'] );
		$this->assertSame( 'workflow', json_decode( (string) get_user_option( OnboardingService::USER_KEY, $user ), true )['current'] );

		$response = $this->call( 'POST', '/onboarding/complete', array( 'skipped_steps' => array( 'workflow', 'modules' ) ) );
		$this->assertSame( 200, $response->get_status() );
		$data  = $response->get_data();
		$steps = self::steps( $data );
		$this->assertTrue( $data['completed'] );
		$this->assertTrue( $steps['modules']['done'], 'A done step stays done when it is listed as skipped.' );
		$this->assertFalse( $steps['modules']['skipped'] );
		$this->assertTrue( $steps['workflow']['skipped'] );
		$this->assertFalse( $steps['first_task']['skipped'], 'Steps not listed stay open.' );
		$this->assertFalse( get_user_option( OnboardingService::USER_KEY, $user ) );
		$this->assertSame( $modules, get_option( 'eorb_modules' ), 'Progress routes save no settings.' );

		$stored = get_option( OnboardingService::OPTION );
		$this->assertIsString( $stored['completed_at'] );
		$this->assertFalse( $stored['checklist_dismissed'] );
	}

	/**
	 * "Invite your team" (`team`, R258) comes after Review steps and can be skipped.
	 */
	public function test_team_step_follows_review_steps_and_can_be_skipped(): void {
		$this->as_admin_who_can_invite();

		$data = $this->call( 'POST', '/onboarding/steps/workflow', array( 'status' => 'done' ) )->get_data();
		$this->assertSame( 'team', $data['current'] );
		$this->assertTrue( self::steps( $data )['team']['available'] );
		$this->assertSame( array( 'site_mode', 'modules', 'statuses_roles', 'workflow', 'team', 'service_keys', 'first_task' ), array_column( $data['steps'], 'key' ) );

		$data = $this->call( 'POST', '/onboarding/steps/team', array( 'status' => 'skipped' ) )->get_data();
		$this->assertTrue( self::steps( $data )['team']['skipped'] );
		$this->assertSame( self::keys_module_on() ? 'service_keys' : 'first_task', $data['current'], 'The keys step is passed over while no module takes keys.' );
	}

	/**
	 * Several people at once, each with a role: accounts are added, each gets an invite email
	 * and Home's "Invite your team" counts as done (R258).
	 */
	public function test_invites_add_people_with_roles_and_send_emails(): void {
		$admin = $this->as_admin_who_can_invite();
		reset_phpmailer_instance();
		add_filter( 'wp_mail_from', array( self::class, 'from_address' ) );

		$service = Plugin::instance()->container()->get( OnboardingService::class );
		$this->assertFalse( array_column( $service->checklist( $admin )['items'], 'done', 'key' )['team'], 'Nobody invited yet.' );

		$response = $this->call(
			'POST',
			'/onboarding/invites',
			array(
				'invites' => array(
					array(
						'email' => 'maya.writer@lumen.test',
						'role'  => 'author',
					),
					array(
						'email' => 'li.editor@lumen.test',
						'role'  => 'editor',
					),
				),
			)
		);
		remove_filter( 'wp_mail_from', array( self::class, 'from_address' ) );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertSame( 2, $data['invited'] );

		$maya = get_user_by( 'email', 'maya.writer@lumen.test' );
		$li   = get_user_by( 'email', 'li.editor@lumen.test' );
		$this->assertInstanceOf( \WP_User::class, $maya );
		$this->assertInstanceOf( \WP_User::class, $li );
		$this->assertSame( array( 'author' ), $maya->roles );
		$this->assertSame( array( 'editor' ), $li->roles );
		$this->assertSame( 'maya.writer', $maya->user_login );
		$this->assertSame( (string) $admin, (string) get_user_meta( $maya->ID, OnboardingService::INVITED_META, true ) );
		$this->assertSame( array( $maya->ID, $li->ID ), array_column( $data['results'], 'user_id' ) );

		$to = array();
		foreach ( (array) tests_retrieve_phpmailer_instance()->mock_sent as $mail ) {
			foreach ( (array) ( $mail['to'] ?? array() ) as $address ) {
				$to[] = is_array( $address ) ? (string) $address[0] : (string) $address;
			}
		}
		$this->assertContains( 'maya.writer@lumen.test', $to );
		$this->assertContains( 'li.editor@lumen.test', $to );
		reset_phpmailer_instance();

		$this->assertTrue( array_column( $service->checklist( $admin )['items'], 'done', 'key' )['team'] );
	}

	/**
	 * Bad rows refuse the whole request, say which row is wrong and add nobody.
	 */
	public function test_bad_invites_are_refused_and_add_nobody(): void {
		$this->as_admin_who_can_invite();
		self::factory()->user->create( array( 'user_email' => 'taken@lumen.test' ) );
		$before = count_users()['total_users'];

		$response = $this->call(
			'POST',
			'/onboarding/invites',
			array(
				'invites' => array(
					array(
						'email' => 'fine@lumen.test',
						'role'  => 'author',
					),
					array(
						'email' => 'not-an-email',
						'role'  => 'author',
					),
					array(
						'email' => 'taken@lumen.test',
						'role'  => 'editor',
					),
					array(
						'email' => 'FINE@lumen.test',
						'role'  => 'no_such_role',
					),
				),
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$params = $response->get_data()['data']['params'];
		$this->assertArrayNotHasKey( 'invites.0.email', $params );
		$this->assertArrayHasKey( 'invites.1.email', $params );
		$this->assertArrayHasKey( 'invites.2.email', $params );
		$this->assertArrayHasKey( 'invites.3.email', $params, 'The same address twice.' );
		$this->assertArrayHasKey( 'invites.3.role', $params );
		$this->assertFalse( get_user_by( 'email', 'fine@lumen.test' ) );
		$this->assertSame( $before, count_users()['total_users'] );

		$this->assertSame( 400, $this->call( 'POST', '/onboarding/invites', array( 'invites' => array() ) )->get_status() );
	}

	/**
	 * Inviting needs `eorb_manage_settings` and `create_users`.
	 */
	public function test_invites_need_settings_and_create_users(): void {
		$this->as_role( 'editor' );
		$body = array(
			'invites' => array(
				array(
					'email' => 'x@lumen.test',
					'role'  => 'author',
				),
			),
		);
		$this->assertSame( 403, $this->call( 'POST', '/onboarding/invites', $body )->get_status() );

		$admin = $this->as_role( 'administrator' );
		$deny  = static function ( array $caps, string $cap ) use ( $admin ): array {
			return 'create_users' === $cap && get_current_user_id() === $admin ? array( 'do_not_allow' ) : $caps;
		};
		add_filter( 'map_meta_cap', $deny, 10, 2 );
		$refused = $this->call( 'POST', '/onboarding/invites', $body );
		$state   = self::steps( $this->call( 'GET', '/onboarding' )->get_data() );
		remove_filter( 'map_meta_cap', $deny, 10 );

		$this->assertSame( 403, $refused->get_status() );
		$this->assertFalse( $state['team']['available'], 'The step is passed over for people who can\'t add accounts.' );
		$this->assertFalse( get_user_by( 'email', 'x@lumen.test' ) );
	}

	/**
	 * A valid sender (the test site's host has no dot).
	 */
	public static function from_address(): string {
		return 'wordpress@lumen.test';
	}

	/**
	 * An administrator who may add accounts (a super admin on multisite).
	 */
	private function as_admin_who_can_invite(): int {
		$user = $this->as_role( 'administrator' );
		if ( is_multisite() ) {
			grant_super_admin( $user );
		}

		return $user;
	}

	/**
	 * Dismissing the Home checklist is stored on the server.
	 */
	public function test_dismiss_checklist_is_stored_on_the_server(): void {
		$this->as_role( 'administrator' );

		$data = $this->call( 'POST', '/onboarding/complete', array( 'dismiss_checklist' => true ) )->get_data();
		$this->assertTrue( $data['dismissed_checklist'] );
		$this->assertTrue( get_option( OnboardingService::OPTION )['checklist_dismissed'] );

		$data = $this->call( 'GET', '/onboarding' )->get_data();
		$this->assertTrue( $data['dismissed_checklist'] );
	}

	/**
	 * Run setup again: reopens at step 1, done steps kept, skips and the dismissal cleared.
	 *
	 * @covers TC-CORE-012e
	 */
	public function test_reset_reopens_setup(): void {
		$this->as_role( 'administrator' );
		SiteMode::set( SiteMode::MAIN );
		$this->call( 'POST', '/onboarding/steps/modules', array( 'status' => 'done' ) );
		$this->call(
			'POST',
			'/onboarding/complete',
			array(
				'skipped_steps'     => array( 'statuses_roles' ),
				'dismiss_checklist' => true,
			)
		);

		$response = $this->call( 'POST', '/onboarding/reset' );
		$this->assertSame( 200, $response->get_status() );
		$data  = $response->get_data();
		$steps = self::steps( $data );

		$this->assertFalse( $data['completed'] );
		$this->assertFalse( $data['dismissed_checklist'] );
		$this->assertTrue( $steps['modules']['done'] );
		$this->assertFalse( $steps['statuses_roles']['skipped'] );
		$this->assertSame( 'statuses_roles', $data['current'] );
	}

	/**
	 * "This is the main site" saves `main` and setup carries on with Features.
	 *
	 * @covers TC-HUB-007g
	 */
	public function test_main_site_choice_saves_and_continues(): void {
		$this->as_role( 'administrator' );

		$response = $this->call(
			'POST',
			'/onboarding/steps/site_mode',
			array(
				'status' => 'done',
				'mode'   => 'main',
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();

		$this->assertSame( SiteMode::MAIN, get_option( SiteMode::OPTION ) );
		$this->assertTrue( self::steps( $data )['site_mode']['done'] );
		$this->assertSame( 'modules', $data['current'] );
		$this->assertFalse( $data['completed'] );
		$this->assertArrayNotHasKey( 'redirect', $data );

		// The wizard records the step again after its save, without `mode`: that's fine once chosen.
		$this->assertSame( 200, $this->call( 'POST', '/onboarding/steps/site_mode', array( 'status' => 'done' ) )->get_status() );
		$this->assertSame( SiteMode::MAIN, get_option( SiteMode::OPTION ) );
	}

	/**
	 * "Connect this site to a main site" saves `connected`, ends setup and sends the person to
	 * Settings › Main site.
	 *
	 * @covers TC-HUB-007h
	 */
	public function test_connect_choice_ends_setup_at_the_main_site_screen(): void {
		$this->as_role( 'administrator' );

		$response = $this->call(
			'POST',
			'/onboarding/steps/site_mode',
			array(
				'status' => 'done',
				'mode'   => 'connected',
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();

		$this->assertTrue( SiteMode::is_connected() );
		$this->assertTrue( $data['completed'] );
		$this->assertTrue( $data['dismissed_checklist'] );
		$this->assertSame( SiteMode::page_url(), $data['redirect'] );
		$this->assertStringContainsString( 'page=eorb-main-site', $data['redirect'] );
	}

	/**
	 * An unknown mode, or none on a first choice, is refused; people who can't manage the site
	 * don't get the question.
	 *
	 * @covers TC-HUB-007i
	 */
	public function test_site_mode_needs_a_known_choice_and_an_administrator(): void {
		$this->as_role( 'administrator' );

		$this->assertSame( 400, $this->call( 'POST', '/onboarding/steps/site_mode', array( 'status' => 'done' ) )->get_status() );
		$bad = $this->call(
			'POST',
			'/onboarding/steps/site_mode',
			array(
				'status' => 'done',
				'mode'   => 'hub',
			)
		);
		$this->assertSame( 400, $bad->get_status() );
		$this->assertArrayHasKey( 'mode', $bad->get_data()['data']['params'] );
		$this->assertFalse( SiteMode::chosen() );

		// An administrator without manage_options (e.g. on a network) doesn't get the step.
		$service = Plugin::instance()->container()->get( OnboardingService::class );
		$deny    = static fn( array $caps, string $cap ): array => 'manage_options' === $cap ? array( 'do_not_allow' ) : $caps;
		add_filter( 'map_meta_cap', $deny, 10, 2 );
		$this->assertFalse( $service->is_available( 'site_mode' ) );
		remove_filter( 'map_meta_cap', $deny, 10 );
		$this->assertTrue( $service->is_available( 'site_mode' ) );
	}

	/**
	 * Bad input answers 400 and saves nothing.
	 */
	public function test_invalid_input_is_refused(): void {
		$this->as_role( 'administrator' );

		$this->assertSame( 400, $this->call( 'POST', '/onboarding/steps/nope', array( 'status' => 'done' ) )->get_status() );
		$this->assertSame( 400, $this->call( 'POST', '/onboarding/steps/modules', array( 'status' => 'maybe' ) )->get_status() );
		if ( ! self::keys_module_on() ) {
			$this->assertSame( 400, $this->call( 'POST', '/onboarding/steps/service_keys', array( 'status' => 'done' ) )->get_status(), 'No module takes keys.' );
		}
		$this->assertSame( 400, $this->call( 'POST', '/onboarding/complete', array( 'skipped_steps' => array( 'nope' ) ) )->get_status() );
		$this->assertSame( 400, $this->call( 'POST', '/onboarding/complete', array( 'skipped_steps' => 'modules' ) )->get_status() );
		$this->assertFalse( get_option( OnboardingService::OPTION ) );
	}

	/**
	 * Editors can't read or change the wizard, and the hidden page needs `eorb_manage_settings`.
	 *
	 * @covers TC-SET-008m
	 * @covers TC-CORE-012f
	 */
	public function test_editor_is_refused(): void {
		$editor = $this->as_role( 'editor' );

		foreach ( array(
			array( 'GET', '/onboarding' ),
			array( 'POST', '/onboarding/steps/modules' ),
			array( 'POST', '/onboarding/complete' ),
			array( 'POST', '/onboarding/reset' ),
			array( 'POST', '/onboarding/invites' ),
		) as $call ) {
			$response = $this->call( $call[0], $call[1], 'GET' === $call[0] ? array() : array( 'status' => 'done' ) );
			$this->assertSame( 403, $response->get_status(), $call[1] );
			$this->assertSame( 'rest_forbidden', $response->get_data()['code'] );
		}

		$this->assertFalse( user_can( $editor, 'eorb_manage_settings' ) );
		$this->assertNull( Plugin::instance()->container()->get( OnboardingService::class )->checklist( $editor ) );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'GET', '/onboarding' )->get_status() );
	}

	/**
	 * The first single-site activation sets the redirect flag; network activation and a
	 * site that finished setup don't.
	 */
	public function test_activation_sets_the_redirect_flag_once(): void {
		Activator::activate( false );
		$this->assertNotFalse( get_transient( OnboardingService::REDIRECT_TRANSIENT ) );

		delete_transient( OnboardingService::REDIRECT_TRANSIENT );
		OnboardingService::remember_activation( true );
		$this->assertFalse( get_transient( OnboardingService::REDIRECT_TRANSIENT ), 'Never on network activation.' );

		update_option( OnboardingService::OPTION, array( 'completed_at' => '2026-12-01 10:00:00' ) );
		OnboardingService::remember_activation( false );
		$this->assertFalse( get_transient( OnboardingService::REDIRECT_TRANSIENT ), 'Not after setup was finished.' );
	}

	/**
	 * Once offered, activating again doesn't redirect again; activating several plugins at once
	 * never does (Guideline 11, R1002).
	 */
	public function test_redirect_is_offered_once_and_never_in_bulk(): void {
		$_POST['checked'] = array( 'a/a.php', 'editorialorbit/editorialorbit.php' );
		OnboardingService::remember_activation( false );
		unset( $_POST['checked'] );
		$this->assertFalse( get_transient( OnboardingService::REDIRECT_TRANSIENT ), 'Bulk activation.' );

		OnboardingService::remember_activation( false );
		$this->as_role( 'administrator' );
		$_GET['page'] = 'eorb-welcome'; // Already there: used up without a redirect (and no exit).
		Plugin::instance()->container()->get( OnboardingService::class )->maybe_redirect();
		unset( $_GET['page'] );
		$this->assertFalse( get_transient( OnboardingService::REDIRECT_TRANSIENT ) );
		$this->assertFalse( Plugin::instance()->container()->get( OnboardingService::class )->is_completed() );

		OnboardingService::remember_activation( false );
		$this->assertFalse( get_transient( OnboardingService::REDIRECT_TRANSIENT ), 'Activated again.' );
	}

	/**
	 * Where the redirect goes: once, admins only, never on bulk activation, in AJAX or the
	 * network admin, or after setup.
	 */
	public function test_redirect_target_rules(): void {
		$wizard = admin_url( 'admin.php?page=eorb-welcome' );

		$this->assertSame( $wizard, OnboardingService::redirect_target( true, true, false, array(), false ) );
		$this->assertSame( $wizard, OnboardingService::redirect_target( true, true, false, array( 'activate' => 'true' ), false ) );
		$this->assertNull( OnboardingService::redirect_target( false, true, false, array(), false ), 'No flag.' );
		$this->assertNull( OnboardingService::redirect_target( true, false, false, array(), false ), 'Not an admin.' );
		$this->assertNull( OnboardingService::redirect_target( true, true, true, array(), false ), 'Setup finished.' );
		$this->assertNull( OnboardingService::redirect_target( true, true, false, array( 'activate-multi' => 'true' ), false ), 'Bulk activation.' );
		$this->assertNull( OnboardingService::redirect_target( true, true, false, array(), true ), 'AJAX, cron or network admin.' );
		$this->assertNull( OnboardingService::redirect_target( true, true, false, array( 'page' => 'eorb-welcome' ), false ), 'Already there.' );
	}

	/**
	 * The flag survives a non-admin's request and is used up by the first admin's request.
	 */
	public function test_flag_is_cleared_by_the_first_admin_request_only(): void {
		set_transient( OnboardingService::REDIRECT_TRANSIENT, 1, DAY_IN_SECONDS );
		update_option( OnboardingService::OPTION, array( 'completed_at' => '2026-12-01 10:00:00' ) );
		$service = Plugin::instance()->container()->get( OnboardingService::class );

		$this->as_role( 'editor' );
		$service->maybe_redirect();
		$this->assertNotFalse( get_transient( OnboardingService::REDIRECT_TRANSIENT ) );

		$this->as_role( 'administrator' );
		$service->maybe_redirect(); // Setup is finished, so no redirect (and no exit).
		$this->assertFalse( get_transient( OnboardingService::REDIRECT_TRANSIENT ) );
	}

	/**
	 * A form post is never sent to the wizard (R989): admin-post.php or any request that isn't
	 * GET keeps the flag for the next page view, so the post isn't lost to the redirect.
	 */
	public function test_a_form_post_keeps_the_flag_and_is_not_redirected(): void {
		set_transient( OnboardingService::REDIRECT_TRANSIENT, 1, DAY_IN_SECONDS );
		$service = Plugin::instance()->container()->get( OnboardingService::class );
		$this->as_role( 'administrator' );

		$pagenow                   = $GLOBALS['pagenow'] ?? null;
		$method                    = $_SERVER['REQUEST_METHOD'] ?? null;
		$GLOBALS['pagenow']        = 'admin-post.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the request under test.
		$_SERVER['REQUEST_METHOD'] = 'GET';
		try {
			$service->maybe_redirect(); // Setup isn't finished: a redirect here would exit.
			$this->assertNotFalse( get_transient( OnboardingService::REDIRECT_TRANSIENT ), 'admin-post.php' );

			$GLOBALS['pagenow']        = 'admin.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the request under test.
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$service->maybe_redirect();
			$this->assertNotFalse( get_transient( OnboardingService::REDIRECT_TRANSIENT ), 'POST' );
		} finally {
			$GLOBALS['pagenow']        = $pagenow; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the request under test.
			$_SERVER['REQUEST_METHOD'] = $method;
		}
	}
}
