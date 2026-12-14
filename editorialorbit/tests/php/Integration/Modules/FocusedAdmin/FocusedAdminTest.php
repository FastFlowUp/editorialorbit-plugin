<?php
/**
 * What Focused admin changes in wp-admin, on the login page and in emails.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\FocusedAdmin;

use EditorialOrbit\Core\Admin\ColorScheme;
use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Core\Notifications\EmailFrom;
use EditorialOrbit\Modules\FocusedAdmin\AdminBarCleaner;
use EditorialOrbit\Modules\FocusedAdmin\AdminItemsSnapshot;
use EditorialOrbit\Modules\FocusedAdmin\AdminTexts;
use EditorialOrbit\Modules\FocusedAdmin\BrandingSettings;
use EditorialOrbit\Modules\FocusedAdmin\ForceColorScheme;
use EditorialOrbit\Modules\FocusedAdmin\FocusedAdminServiceProvider;
use EditorialOrbit\Modules\FocusedAdmin\LandingRedirect;
use EditorialOrbit\Modules\FocusedAdmin\LoginBranding;
use EditorialOrbit\Modules\FocusedAdmin\MailFrom;
use EditorialOrbit\Modules\FocusedAdmin\MenuHider;
use EditorialOrbit\Modules\FocusedAdmin\NoticeFilter;
use EditorialOrbit\Modules\FocusedAdmin\WidgetFilter;
use EditorialOrbit\Core\Container;
use WP_Admin_Bar;
use WP_UnitTestCase;
use WP_User;

/**
 * EO-ADM-001…008 against real WordPress.
 */
final class FocusedAdminTest extends WP_UnitTestCase {

	/**
	 * Branding settings reader.
	 *
	 * @var BrandingSettings
	 */
	private BrandingSettings $settings;

	/**
	 * A file defining a "foreign" notice callback, outside the plugin folder.
	 *
	 * @var string
	 */
	private static string $foreign_file = '';

	public function set_up(): void {
		parent::set_up();
		( new RoleInstaller( new Capabilities() ) )->install();
		delete_option( BrandingSettings::OPTION );
		delete_option( AdminItemsSnapshot::OPTION );
		$this->settings = new BrandingSettings();
		reset_phpmailer_instance();
	}

	public function tear_down(): void {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	public static function tear_down_after_class(): void {
		if ( '' !== self::$foreign_file && is_file( self::$foreign_file ) ) {
			unlink( self::$foreign_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test clean-up.
		}
		parent::tear_down_after_class();
	}

	/**
	 * Save branding values.
	 *
	 * @param array<string, mixed> $values Values.
	 */
	private function brand( array $values ): void {
		update_option( BrandingSettings::OPTION, array_merge( (array) get_option( BrandingSettings::OPTION, array() ), $values ) );
	}

	/**
	 * A user with roles.
	 *
	 * @param string ...$roles Roles.
	 */
	private function user( string ...$roles ): WP_User {
		$user = self::factory()->user->create_and_get( array( 'role' => array_shift( $roles ) ) );
		foreach ( $roles as $role ) {
			$user->add_role( $role );
		}

		return $user;
	}

	/**
	 * Switched off, nothing applies; switched on, the saved choices do; off again, they stop.
	 *
	 * @covers TC-ADM-001
	 * @covers TC-ADM-001b
	 * @covers TC-ADM-001c
	 * @covers TC-SET-012c
	 */
	public function test_switch_applies_and_removes_everything(): void {
		$author = $this->user( 'author' );
		$this->brand(
			array(
				'enabled'          => false,
				'hidden_menus'     => array( 'author' => array( 'upload.php' ) ),
				'hidden_admin_bar' => array( 'author' => array( 'wp-logo' ) ),
				'login_logo_url'   => 'https://lumen.example',
				'howdy_text'       => 'Hi, %s',
				'sender_name'      => 'Lumen Content',
			)
		);

		$hider   = new MenuHider( $this->settings );
		$bar     = new AdminBarCleaner( $this->settings );
		$login   = new LoginBranding( $this->settings );
		$texts   = new AdminTexts( $this->settings );
		$sender  = new MailFrom( $this->settings );
		$landing = new LandingRedirect( $this->settings, new AdminItemsSnapshot() );
		$from    = array(
			'name'  => 'General',
			'email' => '',
		);

		$this->assertSame( 'https://wordpress.org/', $login->header_url( 'https://wordpress.org/' ) );
		$texts->maybe_greeting();
		$this->assertFalse( has_filter( 'gettext', array( $texts, 'greeting' ) ) );
		$this->assertSame( $from, $sender->from( $from ) );
		$this->assertSame( 'core', $landing->redirect( 'core', '', $author ) );
		$this->assertSame( array( 'upload.php' ), $hider->hidden( $author ), 'choices are read, but hide() does nothing while off' );
		wp_set_current_user( $author->ID );
		$login->enqueue();
		$this->assertFalse( wp_style_is( LoginBranding::HANDLE, 'enqueued' ) );

		$this->brand( array( 'enabled' => true ) );
		$texts->maybe_greeting();
		$this->assertNotFalse( has_filter( 'gettext', array( $texts, 'greeting' ) ) );
		$this->assertSame( 'https://lumen.example', $login->header_url( 'https://wordpress.org/' ) );
		$this->assertSame( 'Hi, %s', $texts->greeting( 'Howdy, %s', 'Howdy, %s', 'default' ) );
		$this->assertSame( 'Lumen Content', $sender->from( $from )['name'] );
		$this->assertSame( array( 'upload.php' ), $hider->hidden( $author ) );
		$this->assertSame( array( 'wp-logo' ), $bar->hidden( $author ) );

		$this->brand( array( 'enabled' => false ) );
		$this->assertSame( $from, $sender->from( $from ) );
		$this->assertSame( 'https://wordpress.org/', $login->header_url( 'https://wordpress.org/' ) );
		$this->assertSame( 'Lumen Content', get_option( BrandingSettings::OPTION )['sender_name'] );
	}

	/**
	 * Menus are removed with `remove_menu_page`; administrators keep everything, also with
	 * other roles; someone with two roles keeps what either role sees.
	 *
	 * @covers TC-ADM-002b
	 * @covers TC-ADM-SAFE-02
	 * @covers TC-ADM-SAFE-01
	 */
	public function test_menus_hidden_per_role(): void {
		global $menu;

		$this->brand(
			array(
				'enabled'      => true,
				'hidden_menus' => array(
					'contributor'   => array( 'upload.php', 'noisy' ),
					'author'        => array( 'tools.php', 'plugins.php' ),
					'eorb_approver' => array( 'tools.php' ),
				),
			)
		);
		$hider = new MenuHider( $this->settings );

		$contributor = $this->user( 'contributor' );
		wp_set_current_user( $contributor->ID );
		$menu = array( // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the admin menu under test.
			array( 'Posts', 'edit_posts', 'edit.php' ),
			array( 'Media', 'upload_files', 'upload.php' ),
			array( 'Noisy', 'read', 'noisy' ),
		);
		$hider->hide();
		$this->assertSame( array( 'edit.php' ), array_values( array_map( static fn( array $item ): string => $item[2], $menu ) ) );

		$admin_author = $this->user( 'administrator', 'author' );
		$this->assertSame( array(), $hider->hidden( $admin_author ) );
		$this->assertSame( array(), $hider->hidden( $this->user( 'administrator' ) ) );

		$multi = $this->user( 'author', 'eorb_approver' );
		$this->assertSame( array( 'tools.php' ), $hider->hidden( $multi ) );
	}

	/**
	 * Hiding every menu changes no capability.
	 *
	 * @covers TC-ADM-002e
	 * @covers TC-ADM-002d
	 */
	public function test_hiding_changes_no_capability(): void {
		$editor = $this->user( 'editor' );
		$before = array( wp_roles()->roles, user_can( $editor, 'edit_others_posts' ), user_can( $editor, 'manage_options' ) );

		$this->brand(
			array(
				'enabled'      => true,
				'hidden_menus' => array( 'editor' => array( 'tools.php', 'edit.php', 'upload.php', 'users.php', 'index.php' ) ),
			)
		);
		wp_set_current_user( $editor->ID );
		( new MenuHider( $this->settings ) )->hide();

		$this->assertSame( $before, array( wp_roles()->roles, user_can( $editor, 'edit_others_posts' ), user_can( $editor, 'manage_options' ) ) );
	}

	/**
	 * Dashboard: EditorialOrbit's own and allowed widgets stay for non-admins; admins see all.
	 *
	 * @covers TC-ADM-003
	 * @covers TC-ADM-003c
	 */
	public function test_dashboard_widgets(): void {
		global $wp_meta_boxes;

		$this->brand(
			array(
				'enabled'         => true,
				'allowed_widgets' => array( 'author' => array( 'dashboard_activity' ) ),
			)
		);
		$widgets = static function (): void {
			global $wp_meta_boxes;
			$wp_meta_boxes = array( // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- dashboard under test.
				'dashboard' => array(
					'normal' => array(
						'core' => array(
							'dashboard_activity'  => array(
								'id'    => 'dashboard_activity',
								'title' => 'Activity',
							),
							'dashboard_right_now' => array(
								'id'    => 'dashboard_right_now',
								'title' => 'At a Glance',
							),
							'noisy_widget'        => array(
								'id'    => 'noisy_widget',
								'title' => 'Noisy',
							),
							'eorb_my_work'        => array(
								'id'    => 'eorb_my_work',
								'title' => 'My work',
							),
						),
					),
				),
			);
		};

		require_once ABSPATH . 'wp-admin/includes/template.php';
		$filter = new WidgetFilter( $this->settings );

		$widgets();
		wp_set_current_user( $this->user( 'author' )->ID );
		$filter->filter();
		$kept = array_keys( array_filter( $wp_meta_boxes['dashboard']['normal']['core'] ) );
		$this->assertSame( array( 'dashboard_activity', 'eorb_my_work' ), $kept );

		$widgets();
		wp_set_current_user( $this->user( 'administrator' )->ID );
		$filter->filter();
		$this->assertCount( 4, array_filter( $wp_meta_boxes['dashboard']['normal']['core'] ) );
	}

	/**
	 * Other plugins' notices go for non-admins; WordPress's and EditorialOrbit's stay; admins see all.
	 *
	 * @covers TC-ADM-003b
	 * @covers TC-ADM-003c
	 * @covers TC-ADM-003d
	 */
	public function test_foreign_notices(): void {
		if ( '' === self::$foreign_file ) {
			self::$foreign_file = wp_tempnam( 'noisy-plugin' ) . '.php';
			file_put_contents( self::$foreign_file, "<?php\nfunction eorb_test_noisy_notice() { echo 'Noisy notice'; }\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture outside the plugin.
			require_once self::$foreign_file;
		}

		$this->brand( array( 'enabled' => true ) );
		$filter = new NoticeFilter( $this->settings );
		$own    = static function (): void {
			echo 'Needs approval before publishing';
		};

		foreach ( NoticeFilter::HOOKS as $hook ) {
			add_action( $hook, 'eorb_test_noisy_notice' );
		}
		add_action( 'admin_notices', $own );
		add_action( 'admin_notices', 'settings_errors' );

		wp_set_current_user( $this->user( 'administrator' )->ID );
		$filter->filter();
		$this->assertNotFalse( has_action( 'admin_notices', 'eorb_test_noisy_notice' ) );

		wp_set_current_user( $this->user( 'author' )->ID );
		$filter->filter();
		foreach ( NoticeFilter::HOOKS as $hook ) {
			$this->assertFalse( has_action( $hook, 'eorb_test_noisy_notice' ), $hook );
		}
		$this->assertNotFalse( has_action( 'admin_notices', $own ) );
		$this->assertNotFalse( has_action( 'admin_notices', 'settings_errors' ) );

		$this->brand( array( 'hide_foreign_notices' => false ) );
		add_action( 'admin_notices', 'eorb_test_noisy_notice' );
		$filter->filter();
		$this->assertNotFalse( has_action( 'admin_notices', 'eorb_test_noisy_notice' ) );
	}

	/**
	 * Hidden admin bar items go; notifications and the account menu always stay; admins unchanged.
	 *
	 * @covers TC-ADM-004
	 * @covers TC-ADM-004b
	 * @covers TC-ADM-004c
	 */
	public function test_admin_bar(): void {
		require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';
		$this->brand(
			array(
				'enabled'          => true,
				'hidden_admin_bar' => array( 'author' => array( 'wp-logo', 'updates', 'comments', 'new-content', 'noisy-node', 'eo-notifications', 'my-account' ) ),
			)
		);
		$cleaner = new AdminBarCleaner( $this->settings );
		$build   = static function (): WP_Admin_Bar {
			$bar = new WP_Admin_Bar();
			foreach ( array( 'wp-logo', 'updates', 'comments', 'new-content', 'noisy-node', 'eo-notifications', 'my-account', 'site-name' ) as $id ) {
				$bar->add_node(
					array(
						'id'    => $id,
						'title' => $id,
					)
				);
			}
			return $bar;
		};

		wp_set_current_user( $this->user( 'author' )->ID );
		$bar = $build();
		$cleaner->clean( $bar );
		$this->assertSame( array( 'eo-notifications', 'my-account', 'site-name' ), array_values( array_keys( (array) $bar->get_nodes() ) ) );

		wp_set_current_user( $this->user( 'administrator' )->ID );
		$bar = $build();
		$cleaner->clean( $bar );
		$this->assertCount( 8, (array) $bar->get_nodes() );
	}

	/**
	 * Landing per role, first matching role wins, `redirect_to` wins, a module that's off or a
	 * page the role can't open falls back to the Dashboard, admins keep theirs.
	 *
	 * @covers TC-ADM-005
	 * @covers TC-ADM-005b
	 * @covers TC-ADM-005c
	 * @covers TC-ADM-005d
	 * @covers TC-ADM-005e
	 * @covers TC-ADM-005f
	 */
	public function test_landing(): void {
		update_option(
			AdminItemsSnapshot::OPTION,
			array(
				'pages' => array(
					'plugins.php'             => 'activate_plugins',
					'edit.php?post_type=page' => 'edit_pages',
				),
			)
		);
		$this->brand(
			array(
				'enabled' => true,
				'landing' => array(
					array(
						'role'   => 'eorb_approver',
						'screen' => 'calendar',
					),
					array(
						'role'   => 'author',
						'screen' => 'home',
					),
					array(
						'role'   => 'editor',
						'screen' => 'board',
					),
					array(
						'role'   => 'contributor',
						'screen' => 'plugins.php',
					),
				),
			)
		);
		$plan    = true;
		$landing = new LandingRedirect(
			$this->settings,
			new AdminItemsSnapshot(),
			static function () use ( &$plan ): bool {
				return $plan;
			}
		);
		$core    = admin_url();

		$this->assertSame( admin_url( 'admin.php?page=eorb-home' ), $landing->redirect( $core, '', $this->user( 'author' ) ) );
		$this->assertSame( admin_url( 'admin.php?page=eorb-plan&view=board' ), $landing->redirect( $core, '', $this->user( 'editor' ) ) );

		$multi = $this->user( 'author', 'eorb_approver' );
		$this->assertSame( admin_url( 'admin.php?page=eorb-plan&view=calendar' ), $landing->redirect( $core, '', $multi ) );

		$asked = admin_url( 'post.php?post=123&action=edit' );
		$this->assertSame( $asked, $landing->redirect( $asked, $asked, $this->user( 'author' ) ) );

		$this->assertSame( admin_url( 'index.php' ), $landing->redirect( $core, '', $this->user( 'contributor' ) ) );

		$admin = $this->user( 'administrator' );
		$this->assertSame( $core, $landing->redirect( $core, '', $admin ) );

		$plan = false;
		$this->assertSame( admin_url( 'index.php' ), $landing->redirect( $core, '', $this->user( 'author' ) ) );
	}

	/**
	 * Logo, colours and link on the login page; Google and Microsoft buttons never recoloured;
	 * without a logo the site icon, else WordPress's own.
	 *
	 * @covers TC-ADM-006
	 * @covers TC-ADM-006b
	 */
	public function test_login_branding(): void {
		$logo = self::factory()->attachment->create_object(
			array(
				'file'           => 'logo.png',
				'post_mime_type' => 'image/png',
			)
		);
		$this->brand(
			array(
				'enabled'            => true,
				'login_logo_id'      => $logo,
				'login_logo_url'     => 'https://lumen.example',
				'login_bg_color'     => '#F0F0F1',
				'login_button_color' => '#3346C9',
			)
		);
		$branding = new LoginBranding( $this->settings );

		$css = $branding->css();
		$this->assertStringContainsString( 'background:#F0F0F1', $css );
		$this->assertStringContainsString( 'background:#3346C9', $css );
		$this->assertStringContainsString( ':not(.eo-login-provider)', $css );
		$this->assertStringContainsString( 'logo.png', $css );
		$this->assertSame( 'https://lumen.example', $branding->header_url( 'https://wordpress.org/' ) );

		$header = $branding->header_text( '<span class="eo-login__mark">M</span><span class="eo-login__site">Lumen</span>' );
		$this->assertStringContainsString( 'eo-login__brand-logo', $header );
		$this->assertStringContainsString( 'logo.png', $header );
		$this->assertSame( 'Powered by WordPress', $branding->header_text( 'Powered by WordPress' ) );

		$this->brand( array( 'login_logo_id' => 0 ) );
		$this->assertSame( '', $branding->logo_url() );
		update_option( 'site_icon', $logo );
		$this->assertNotSame( '', $branding->logo_url() );
		delete_option( 'site_icon' );
	}

	/**
	 * The greeting replaces only "Howdy, %s"; footer and favicon print on wp-admin pages.
	 *
	 * @covers TC-ADM-007c
	 * @covers TC-ADM-007g
	 */
	public function test_admin_texts(): void {
		$icon = self::factory()->attachment->create_object(
			array(
				'file'           => 'icon.png',
				'post_mime_type' => 'image/png',
			)
		);
		$this->brand(
			array(
				'enabled'     => true,
				'howdy_text'  => 'Hi, %s — 100% ready',
				'footer_text' => '<a href="https://lumen.example">Help</a>',
				'favicon_id'  => $icon,
			)
		);
		$texts = new AdminTexts( $this->settings );

		$greeting = $texts->greeting( 'Hallo, %s', 'Howdy, %s', 'default' );
		$this->assertSame( 'Hi, Maya — 100% ready', sprintf( $greeting, 'Maya' ) );
		$this->assertSame( 'Speichern', $texts->greeting( 'Speichern', 'Save', 'default' ) );
		$this->assertSame( 'Howdy, %s', $texts->greeting( 'Howdy, %s', 'Howdy, %s', 'other-plugin' ) );
		$this->assertSame( 'Welcome', sprintf( AdminTexts::format( 'Welcome' ), 'Maya' ) );

		$this->assertSame( '<a href="https://lumen.example">Help</a>', $texts->footer( 'Thank you for creating with WordPress.' ) );

		ob_start();
		$texts->favicon();
		$this->assertStringContainsString( 'icon.png', (string) ob_get_clean() );
	}

	/**
	 * The scheme is forced for chosen roles and offered (not forced) to the others.
	 *
	 * @covers TC-ADM-007
	 * @covers TC-ADM-007b
	 */
	public function test_force_color_scheme(): void {
		$this->brand(
			array(
				'enabled'            => true,
				'color_scheme_roles' => array( 'author' ),
			)
		);
		$force   = new ForceColorScheme( $this->settings );
		$author  = $this->user( 'author' );
		$contrib = $this->user( 'contributor' );

		$this->assertSame( ColorScheme::SLUG, $force->force( 'fresh', 'admin_color', $author ) );
		$this->assertSame( 'fresh', $force->force( 'fresh', 'admin_color', $contrib ) );

		ob_start();
		$force->picker( $author->ID );
		$this->assertStringContainsString( 'Set by your administrator.', (string) ob_get_clean() );

		$this->brand( array( 'enabled' => false ) );
		$this->assertSame( 'fresh', $force->force( 'fresh', 'admin_color', $author ) );
	}

	/**
	 * EditorialOrbit's emails use the Branding sender; WordPress's and other plugins' don't.
	 *
	 * @covers TC-ADM-008
	 * @covers TC-ADM-008c
	 * @covers TC-ADM-008d
	 */
	public function test_mail_from(): void {
		$base = static fn(): string => 'wordpress@lumen.test';
		add_filter( 'wp_mail_from', $base );
		add_filter( 'eorb_email_from', array( new MailFrom( $this->settings ), 'from' ), 20 );
		$this->brand(
			array(
				'enabled'      => true,
				'sender_name'  => "Lumen Content\r\nBcc: x@y",
				'sender_email' => 'content@lumen.example',
			)
		);

		EmailFrom::around( static fn() => wp_mail( 'a@lumen.test', 'Assigned', 'Body' ) );
		$mailer = tests_retrieve_phpmailer_instance();
		$this->assertSame( 'content@lumen.example', $mailer->From ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
		$this->assertSame( 'Lumen ContentBcc: x@y', $mailer->FromName ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.

		reset_phpmailer_instance();
		wp_mail( 'a@lumen.test', 'Password reset', 'Body' );
		$mailer = tests_retrieve_phpmailer_instance();
		$this->assertSame( 'wordpress@lumen.test', $mailer->From ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
		$this->assertSame( 'WordPress', $mailer->FromName ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
		remove_filter( 'wp_mail_from', $base );
	}

	/**
	 * The provider hooks every part, and the snapshot records menus for administrators only.
	 *
	 * @covers TC-ADM-001d
	 * @covers TC-ADM-002
	 */
	public function test_provider_and_snapshot(): void {
		global $menu, $submenu;

		$provider = new FocusedAdminServiceProvider();
		$provider->register( new Container() );
		$provider->boot();
		$this->assertNotFalse( has_action( 'admin_menu' ) );
		$this->assertNotFalse( has_filter( 'login_redirect' ) );
		$this->assertNotFalse( has_filter( 'eorb_email_from' ) );

		$menu    = array( // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the admin menu under test.
			array( 'Comments <span class="awaiting-mod"><span class="pending-count">3</span></span>', 'edit_posts', 'edit-comments.php' ),
			array( '', 'read', 'separator1' ),
			array( 'Noisy', 'read', 'noisy' ),
		);
		$submenu = array( 'tools.php' => array( array( 'Noisy tool', 'manage_options', 'noisy-tool' ) ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the admin menu under test.

		$snapshot = new AdminItemsSnapshot();
		wp_set_current_user( $this->user( 'author' )->ID );
		$snapshot->capture_menus();
		$this->assertFalse( get_option( AdminItemsSnapshot::OPTION ) );

		wp_set_current_user( $this->user( 'administrator' )->ID );
		$snapshot->capture_menus();
		$stored = $snapshot->get();
		$this->assertSame( array( 'Comments', 'Noisy' ), array_column( $stored['menus'], 'title' ) );
		$this->assertSame( 'read', $stored['pages']['admin.php?page=noisy'] );
		$this->assertSame( 'manage_options', $stored['pages']['tools.php?page=noisy-tool'] );
	}
}
