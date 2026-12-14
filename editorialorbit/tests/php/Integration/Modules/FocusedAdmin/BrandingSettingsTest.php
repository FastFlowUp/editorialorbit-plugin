<?php
/**
 * `GET|PUT /settings/branding` and `GET /branding/admin-items` (SCR-SET-08).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\FocusedAdmin;

use EditorialOrbit\Core\Modules\ModuleRegistry;
use EditorialOrbit\Core\Settings\SettingsRegistry;
use EditorialOrbit\Core\Settings\SettingsServiceProvider;
use EditorialOrbit\Modules\FocusedAdmin\AdminItemsSnapshot;
use EditorialOrbit\Modules\FocusedAdmin\BrandingSettings;
use EditorialOrbit\Modules\FocusedAdmin\BrandingTab;
use EditorialOrbit\Modules\FocusedAdmin\Rest\AdminItemsController;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Core\Rest\RestTestCase;

/**
 * EO-ADM-001…008 and EO-SET-012 through the REST routes.
 */
final class BrandingSettingsTest extends RestTestCase {

	/**
	 * Whether module `focused_admin` reads as on.
	 *
	 * @var bool
	 */
	private bool $module_on = true;

	/**
	 * Activity entries written.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $logged = array();

	/**
	 * Files to delete after the test.
	 *
	 * @var list<string>
	 */
	private array $files = array();

	public function set_up(): void {
		parent::set_up();

		$container = Plugin::instance()->container();
		( new SettingsServiceProvider() )->register( $container );
		$registry = new SettingsRegistry( fn( string $module ): bool => 'focused_admin' === $module ? $this->module_on : true );
		$container->instance( SettingsRegistry::class, $registry );
		$registry->add_schema( new BrandingTab() );

		add_action(
			'rest_api_init',
			static function (): void {
				( new AdminItemsController( new AdminItemsSnapshot() ) )->register_routes();
			}
		);
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();

		delete_option( BrandingSettings::OPTION );
		delete_option( AdminItemsSnapshot::OPTION );
		$this->logged = array();
		add_action(
			'eorb_activity_logged',
			function ( int $id, array $entry ): void {
				$this->logged[] = $entry;
			},
			10,
			2
		);
	}

	public function tear_down(): void {
		foreach ( $this->files as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test clean-up.
			}
		}
		( new SettingsServiceProvider() )->register( Plugin::instance()->container() );
		parent::tear_down();
	}

	/**
	 * Sign in as an administrator.
	 */
	private function as_admin(): int {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );

		return $user;
	}

	/**
	 * Fresh install: module and switch off; defaults hide Comments, Tools, Appearance and Plugins
	 * for every role but Administrator.
	 *
	 * @covers TC-ADM-001f
	 * @covers TC-ADM-002
	 */
	public function test_defaults(): void {
		$this->as_admin();

		$this->assertFalse( ModuleRegistry::with_built_ins()->get( 'focused_admin' )->default_on() );

		$response = $this->call( 'GET', '/settings/branding' );
		$this->assertSame( 200, $response->get_status() );
		$values = (array) $response->get_data()['values'];

		$this->assertFalse( $values['enabled'] );
		$this->assertTrue( $values['hide_foreign_notices'] );
		$this->assertArrayNotHasKey( 'administrator', $values['hidden_menus'] );
		$this->assertSame( array( 'edit-comments.php', 'tools.php', 'themes.php', 'plugins.php' ), $values['hidden_menus']['author'] );
		$this->assertSame( array( 'wp-logo', 'updates', 'comments', 'new-content' ), $values['hidden_admin_bar']['editor'] );
		$this->assertContains(
			array(
				'role'   => 'author',
				'screen' => 'home',
			),
			$values['landing']
		);
		$this->assertSame( '', $values['sender_email'] );
		$this->assertFalse( ( new BrandingSettings() )->enabled() );
	}

	/**
	 * Each save logs `settings.saved` with tab `branding` and its changed keys.
	 *
	 * @covers TC-ADM-001e
	 * @covers TC-ADM-001c
	 */
	public function test_save_logs_and_keeps_choices_when_off(): void {
		$admin = $this->as_admin();

		$response = $this->save(
			array(
				'enabled'        => true,
				'login_bg_color' => '#f0f0f1',
				'sender_name'    => 'Lumen Content',
				'sender_email'   => 'content@lumen.example',
				'howdy_text'     => 'Hi, %s',
				'hidden_menus'   => array( 'author' => array( 'upload.php' ) ),
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$entry = end( $this->logged );
		$this->assertSame( 'settings.saved', $entry['action'] );
		$meta = $entry['meta'];
		$this->assertSame( 'branding', $meta['tab'] );
		$this->assertContains( 'sender_email', $meta['changed_keys'] );
		$this->assertSame( $admin, (int) $entry['actor_id'] );

		$this->save( array( 'enabled' => false ) );
		$stored = get_option( BrandingSettings::OPTION );
		$this->assertFalse( $stored['enabled'] );
		$this->assertSame( '#F0F0F1', $stored['login_bg_color'] );
		$this->assertSame( 'Lumen Content', $stored['sender_name'] );
		$this->assertSame( array( 'upload.php' ), $stored['hidden_menus']['author'] );
	}

	/**
	 * Administrator rows and the locked admin bar items are dropped from a save.
	 *
	 * @covers TC-ADM-002c
	 * @covers TC-ADM-004b
	 * @covers TC-ADM-SAFE-01
	 */
	public function test_administrator_and_locked_items_are_stripped(): void {
		$this->as_admin();

		$response = $this->save(
			array(
				'hidden_menus'     => array(
					'administrator' => array( 'plugins.php' ),
					'editor'        => array( 'tools.php' ),
				),
				'hidden_admin_bar' => array(
					'author' => array( 'eo-notifications', 'my-account', 'wp-logo' ),
				),
			)
		);
		$this->assertSame( 200, $response->get_status() );

		$stored = get_option( BrandingSettings::OPTION );
		$this->assertSame( array( 'editor' => array( 'tools.php' ) ), $stored['hidden_menus'] );
		$this->assertSame( array( 'author' => array( 'wp-logo' ) ), $stored['hidden_admin_bar'] );
	}

	/**
	 * Only `#rrggbb` colours; nothing is stored when any value fails.
	 *
	 * @covers TC-ADM-006c
	 */
	public function test_colours_must_be_six_digit_hex(): void {
		$this->as_admin();

		$response = $this->save(
			array(
				'login_bg_color'          => '#33C',
				'login_button_color'      => 'red',
				'login_button_text_color' => '#3346C9;}body{}',
				'sender_name'             => 'Fine',
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$params = $response->get_data()['data']['params'];
		$this->assertArrayHasKey( 'login_bg_color', $params );
		$this->assertArrayHasKey( 'login_button_color', $params );
		$this->assertArrayHasKey( 'login_button_text_color', $params );
		$this->assertFalse( get_option( BrandingSettings::OPTION ) );

		$ok = $this->save( array( 'login_button_color' => '#3346c9' ) );
		$this->assertSame( 200, $ok->get_status() );
		$this->assertSame( '#3346C9', get_option( BrandingSettings::OPTION )['login_button_color'] );
	}

	/**
	 * Footer text keeps links and basic formatting only; the greeting is plain text up to 50.
	 *
	 * @covers TC-ADM-007d
	 * @covers TC-ADM-007e
	 */
	public function test_footer_and_greeting_are_cleaned(): void {
		$this->as_admin();

		$footer = '<a href="https://x" target="_blank">Help</a> <strong>b</strong> <script>alert(1)</script> <img src=x onerror=alert(1)> <a href="javascript:alert(1)">x</a>';
		$this->assertSame( 200, $this->save( array( 'footer_text' => $footer ) )->get_status() );
		$stored = (string) get_option( BrandingSettings::OPTION )['footer_text'];
		$this->assertStringContainsString( '<a href="https://x" target="_blank">Help</a>', $stored );
		$this->assertStringContainsString( '<strong>b</strong>', $stored );
		$this->assertStringNotContainsString( '<script', $stored );
		$this->assertStringNotContainsString( '<img', $stored );
		$this->assertStringNotContainsString( 'javascript:', $stored );

		$long = $this->save( array( 'howdy_text' => str_repeat( 'a', 51 ) ) );
		$this->assertSame( 400, $long->get_status() );

		$this->save( array( 'howdy_text' => '<b>Hi</b>, %s' ) );
		$this->assertSame( 'Hi, %s', get_option( BrandingSettings::OPTION )['howdy_text'] );

		$this->save( array( 'howdy_text' => 'Welcome back' ) );
		$this->assertSame( 'Welcome back', get_option( BrandingSettings::OPTION )['howdy_text'] );
	}

	/**
	 * A sender address must be an email; empty falls back; a name can't carry headers.
	 *
	 * @covers TC-ADM-008b
	 * @covers TC-ADM-008d
	 */
	public function test_sender_is_validated(): void {
		$this->as_admin();

		foreach ( array( 'content@', 'not an email' ) as $bad ) {
			$response = $this->save( array( 'sender_email' => $bad ) );
			$this->assertSame( 400, $response->get_status(), $bad );
			$this->assertArrayHasKey( 'sender_email', $response->get_data()['data']['params'] );
		}
		$this->assertSame( 200, $this->save( array( 'sender_email' => '' ) )->get_status() );

		$injected = $this->save( array( 'sender_name' => "Lumen\r\nBcc: x@y" ) );
		$this->assertSame( 400, $injected->get_status() );
		$this->assertArrayHasKey( 'sender_name', $injected->get_data()['data']['params'] );
	}

	/**
	 * Landing rows: known screens or a wp-admin path; external addresses refused.
	 *
	 * @covers TC-ADM-005e
	 */
	public function test_landing_refuses_external_addresses(): void {
		$this->as_admin();

		foreach ( array( 'https://evil.example/', '//evil.example', 'javascript:alert(1)', '../wp-login.php' ) as $bad ) {
			$response = $this->save(
				array(
					'landing' => array(
						array(
							'role'   => 'author',
							'screen' => $bad,
						),
					),
				)
			);
			$this->assertSame( 400, $response->get_status(), $bad );
		}

		$ok = $this->save(
			array(
				'landing' => array(
					array(
						'role'   => 'eorb_approver',
						'screen' => 'calendar',
					),
					array(
						'role'   => 'author',
						'screen' => 'edit.php?post_type=page',
					),
				),
			)
		);
		$this->assertSame( 200, $ok->get_status() );
	}

	/**
	 * Logo: PNG, JPG, SVG or WebP up to 1 MB; favicon: PNG, ICO or SVG up to 200 KB.
	 *
	 * @covers TC-SET-012b
	 * @covers TC-ADM-006e
	 * @covers TC-ADM-007f
	 */
	public function test_images_are_checked(): void {
		$this->as_admin();

		$gif   = $this->attachment( 'logo.gif', 'image/gif', 1000 );
		$big   = $this->attachment( 'big.png', 'image/png', 1536 * 1024 );
		$small = $this->attachment( 'logo.png', 'image/png', 20 * 1024 );
		$jpg   = $this->attachment( 'icon.jpg', 'image/jpeg', 1000 );
		$heavy = $this->attachment( 'icon.png', 'image/png', 300 * 1024 );

		$this->assertSame( 400, $this->save( array( 'login_logo_id' => $gif ) )->get_status() );
		$this->assertSame( 400, $this->save( array( 'login_logo_id' => $big ) )->get_status() );
		$this->assertSame( 200, $this->save( array( 'login_logo_id' => $small ) )->get_status() );
		$this->assertSame( 400, $this->save( array( 'favicon_id' => $jpg ) )->get_status() );
		$this->assertSame( 400, $this->save( array( 'favicon_id' => $heavy ) )->get_status() );
		$this->assertSame( 200, $this->save( array( 'favicon_id' => $small ) )->get_status() );
		$this->assertSame( 400, $this->save( array( 'login_logo_id' => 999999 ) )->get_status() );
	}

	/**
	 * People without `eorb_manage_settings` are refused; a missing nonce is refused by core.
	 *
	 * @covers TC-ADM-001g
	 */
	public function test_permissions(): void {
		foreach ( array( 'editor', 'author' ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			$this->assertSame( 403, $this->save( array( 'enabled' => true ) )->get_status(), $role );
			$this->assertSame( 403, $this->call( 'GET', '/branding/admin-items' )->get_status(), $role );
		}

		wp_set_current_user( 0 );
		$this->assertContains( $this->call( 'GET', '/branding/admin-items' )->get_status(), array( 401, 403 ) );
		$this->assertFalse( get_option( BrandingSettings::OPTION ) );
	}

	/**
	 * With module `focused_admin` off the tab is hidden and the saved choices are kept.
	 *
	 * @covers TC-ADM-001d
	 */
	public function test_tab_hidden_with_module_off(): void {
		$this->as_admin();
		update_option( BrandingSettings::OPTION, array( 'enabled' => true ) );

		$this->module_on = false;
		$response        = $this->call( 'GET', '/settings/branding' );
		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'eorb_tab_hidden', $response->get_data()['code'] );
		$this->assertSame( array( 'enabled' => true ), get_option( BrandingSettings::OPTION ) );
	}

	/**
	 * The snapshot lists other plugins' menus, widgets and admin bar items, without capabilities.
	 *
	 * @covers TC-ADM-002
	 */
	public function test_admin_items_route(): void {
		$this->as_admin();
		update_option(
			AdminItemsSnapshot::OPTION,
			array(
				'menus'             => array(
					array(
						'slug'       => 'noisy',
						'title'      => 'Noisy',
						'capability' => 'read',
					),
				),
				'pages'             => array( 'admin.php?page=noisy' => 'read' ),
				'dashboard_widgets' => array(
					array(
						'id'    => 'noisy_widget',
						'title' => 'Noisy',
					),
				),
				'admin_bar_nodes'   => array(
					array(
						'id'    => 'noisy-node',
						'title' => 'Noisy',
					),
				),
				'captured_at'       => '2026-12-06T10:00:00+00:00',
			)
		);

		$data = $this->call( 'GET', '/branding/admin-items' )->get_data();
		$this->assertSame(
			array(
				array(
					'slug'  => 'noisy',
					'title' => 'Noisy',
				),
			),
			$data['menus']
		);
		$this->assertSame( 'noisy_widget', $data['dashboard_widgets'][0]['id'] );
		$this->assertSame( 'noisy-node', $data['admin_bar_nodes'][0]['id'] );
		$this->assertArrayNotHasKey( 'pages', $data );
	}

	/**
	 * `PUT /settings/branding`.
	 *
	 * @param array<string, mixed> $values Values.
	 */
	private function save( array $values ): \WP_REST_Response {
		return $this->call( 'PUT', '/settings/branding', array( 'values' => $values ) );
	}

	/**
	 * An attachment with a real file of a given size.
	 *
	 * @param string $name  File name.
	 * @param string $mime  MIME type.
	 * @param int    $bytes Size.
	 */
	private function attachment( string $name, string $mime, int $bytes ): int {
		$upload = wp_upload_dir();
		$path   = trailingslashit( $upload['path'] ) . wp_unique_filename( $upload['path'], $name );
		file_put_contents( $path, str_repeat( 'x', $bytes ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
		$this->files[] = $path;

		return (int) self::factory()->attachment->create_object(
			array(
				'file'           => $path,
				'post_mime_type' => $mime,
				'post_title'     => $name,
			)
		);
	}
}
