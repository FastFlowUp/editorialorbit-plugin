<?php
/**
 * Module switch, settings, server tools, image sizes and focal point routes (rest-api.md §13d).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Images;

use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Modules\Images\Capabilities;
use EditorialOrbit\Modules\Images\ImagesGuard;
use EditorialOrbit\Modules\Images\ImagesSettings;
use EditorialOrbit\Modules\Images\Presets\FocalCrop;
use EditorialOrbit\Modules\Images\Presets\Regenerator;

/**
 * Image optimisation tests.
 *
 * @covers \EditorialOrbit\Modules\Images\Rest\ImagesController
 * @covers \EditorialOrbit\Modules\Images\ImagesGuard
 * @covers \EditorialOrbit\Modules\Images\ImagesTab
 */
final class ImagesRestTest extends ImagesTestCase {

	/**
	 * Turn the module switch off.
	 */
	private function switch_off(): void {
		$switches           = (array) get_option( ModuleLoader::OPTION, array() );
		$switches['images'] = false;
		update_option( ModuleLoader::OPTION, $switches );
	}

	/**
	 * Turning on beside another optimiser is refused.
	 *
	 * @covers TC-IMG-008
	 */
	public function test_turning_on_beside_another_optimiser_is_refused(): void {
		$this->as_admin();
		$this->switch_off();
		$smush = static fn( $plugins ) => array( 'Smush' => static fn(): bool => true ) + (array) $plugins;
		add_filter( 'eorb_img_conflicting_plugins', $smush );

		$response = $this->call( 'PUT', '/modules', array( 'modules' => array( 'images' => true ) ) );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'eorb_module_conflict', $response->get_data()['code'] );
		$this->assertSame( 'Smush', $response->get_data()['data']['plugin'] );
		$this->assertStringContainsString( 'stays off while Smush is active', $response->get_data()['message'] );

		$list = $this->call( 'GET', '/modules' )->get_data();
		$row  = current( array_filter( $list, static fn( $m ) => 'images' === $m['key'] ) );
		$this->assertSame( 'eorb_module_conflict', $row['locked_code'] );
		$this->assertSame( 'Smush', $row['locked_plugin'] );

		remove_filter( 'eorb_img_conflicting_plugins', $smush );
	}

	/**
	 * No image editor is refused.
	 *
	 * @covers TC-IMG-001e
	 */
	public function test_no_image_editor_is_refused(): void {
		$this->as_admin();
		$this->switch_off();
		add_filter( 'wp_image_editors', '__return_empty_array' );

		$response = $this->call( 'PUT', '/modules', array( 'modules' => array( 'images' => true ) ) );
		remove_filter( 'wp_image_editors', '__return_empty_array' );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'eorb_no_image_editor', $response->get_data()['code'] );
		$this->assertSame( 'This server has no image tools. Ask your host to enable Imagick or GD.', $response->get_data()['message'] );
	}

	/**
	 * It turns itself off when another optimiser appears and never back on.
	 *
	 * @covers TC-IMG-008b
	 * @covers TC-IMG-008c
	 */
	public function test_it_turns_itself_off_when_another_optimiser_appears_and_never_back_on(): void {
		$smush = static fn( $plugins ) => array( 'Smush' => static fn(): bool => true ) + (array) $plugins;
		add_filter( 'eorb_img_conflicting_plugins', $smush );
		( new ImagesGuard() )->check_conflict();
		remove_filter( 'eorb_img_conflicting_plugins', $smush );

		$this->assertFalse( ImagesGuard::switched_on() );
		$conflict = ImagesGuard::conflict();
		$this->assertSame( 'Smush', $conflict['plugin'] ?? null );
		$this->assertStringContainsString( 'turned itself off because Smush was activated', ImagesGuard::turned_off_message( $conflict ) );

		// Smush gone: still off until someone turns it back on.
		( new ImagesGuard() )->check_conflict();
		$this->assertFalse( ImagesGuard::switched_on() );

		$this->as_admin();
		$response = $this->call( 'PUT', '/modules', array( 'modules' => array( 'images' => true ) ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertNull( ImagesGuard::conflict() );
	}

	/**
	 * The first switch-on (the setup offer or Settings › Modules) stores the Balanced defaults
	 * and logs them as saved; settings someone already changed stay as they are.
	 *
	 * @covers TC-CORE-012g
	 */
	public function test_the_first_switch_on_stores_the_balanced_defaults(): void {
		global $wpdb;
		$this->as_admin();
		$this->switch_off();
		delete_option( ImagesSettings::OPTION );

		$response = $this->call( 'PUT', '/modules', array( 'modules' => array( 'images' => true ) ) );
		$this->assertSame( 200, $response->get_status() );
		$stored = get_option( ImagesSettings::OPTION );
		$this->assertSame( ( new ImagesSettings( new Capabilities() ) )->defaults(), $stored );
		$this->assertSame( 'balanced', $stored['quality'] );
		$this->assertSame(
			array(
				'on'         => true,
				'max_width'  => 2560,
				'max_height' => 2560,
			),
			$stored['resize']
		);
		$this->assertTrue( $stored['strip']['on'] );
		$meta = $wpdb->get_var( $wpdb->prepare( "SELECT meta FROM {$wpdb->prefix}eorb_activity WHERE action = %s ORDER BY id DESC LIMIT 1", 'settings.saved' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$meta = json_decode( (string) $meta, true );
		$this->assertSame( 'images', $meta['tab'] ?? null );

		// Changed settings survive turning it off and on again.
		update_option( ImagesSettings::OPTION, array( 'quality' => 'high' ) );
		$this->switch_off();
		$this->assertSame( 200, $this->call( 'PUT', '/modules', array( 'modules' => array( 'images' => true ) ) )->get_status() );
		$this->assertSame( array( 'quality' => 'high' ), get_option( ImagesSettings::OPTION ) );
	}

	/**
	 * Server tools are listed cached and refreshed.
	 *
	 * @covers TC-IMG-001b
	 * @covers TC-IMG-001h
	 */
	public function test_server_tools_are_listed_cached_and_refreshed(): void {
		$this->as_admin();
		$data = $this->call( 'GET', '/images/capabilities' )->get_data();
		$this->assertContains( $data['editor'], array( 'gd', 'imagick' ) );
		foreach ( array( 'jpeg', 'png', 'gif', 'webp', 'avif', 'heic' ) as $format ) {
			$this->assertArrayHasKey( 'read', $data['formats'][ $format ] );
			$this->assertArrayHasKey( 'write', $data['formats'][ $format ] );
		}
		$this->assertFalse( $data['formats']['heic']['write'] );
		$this->assertIsArray( get_transient( Capabilities::TRANSIENT ) );

		$refreshed = $this->call( 'POST', '/images/capabilities/refresh' );
		$this->assertSame( 200, $refreshed->get_status() );

		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		$this->assertSame( 403, $this->call( 'GET', '/images/capabilities' )->get_status() );
		$this->assertContains( $this->call( 'GET', '/settings/images' )->get_status(), array( 403, 404 ) );
	}

	/**
	 * A format that lies about writing is not writable.
	 *
	 * @covers TC-IMG-001c
	 */
	public function test_a_format_that_lies_about_writing_is_not_writable(): void {
		$caps   = new Capabilities(
			static fn(): bool => true,
			static fn( string $mime ): array => array(
				'ok'      => 'image/avif' === $mime,
				'seconds' => 11.0,
			),
			static fn(): array => array( 'gd', '2.3' )
		);
		$result = $caps->detect();

		$this->assertFalse( $result['formats']['webp']['write'] );
		$this->assertTrue( $result['formats']['avif']['write'] );
		$this->assertTrue( $result['formats']['avif']['slow'] );
		$this->assertFalse( $result['formats']['heic']['write'] );
	}

	/**
	 * A check that throws never blocks.
	 *
	 * @covers TC-IMG-001g
	 */
	public function test_a_check_that_throws_never_blocks(): void {
		$caps   = new Capabilities(
			static function (): bool {
				throw new \RuntimeException( 'broken' );
			}
		);
		$result = $caps->refresh();
		$this->assertTrue( $result['error'] ?? false );
		$this->assertFalse( get_transient( Capabilities::TRANSIENT ) );
	}

	/**
	 * The test encode works in a request that hasn't loaded wp-admin's file helpers, as a REST
	 * request hasn't ("Check again" answered `error: true` on every site; found by
	 * tests/e2e/specs/img/settings.spec.js). Runs in a fresh PHP process, because the test
	 * suite has loaded wp-admin/includes/file.php already.
	 *
	 * @covers TC-IMG-001b
	 */
	public function test_the_test_encode_needs_no_admin_includes(): void {
		// A front-end load of the site (no wp-admin includes), then the test encode.
		$load     = wp_json_encode( ABSPATH . 'wp-load.php', JSON_UNESCAPED_SLASHES );
		$autoload = wp_json_encode( dirname( __DIR__, 5 ) . '/vendor/autoload.php', JSON_UNESCAPED_SLASHES );
		$code     = "require {$load}; "
			. 'echo function_exists( "wp_tempnam" ) ? "preloaded " : "bare "; '
			. "require_once {$autoload}; "
			. 'echo wp_json_encode( \\EditorialOrbit\\Modules\\Images\\Capabilities::test_encode( "image/webp" ) );';
		$cmd      = escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $code ) . ' 2>&1';
		$out      = (string) shell_exec( $cmd ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec -- a clean PHP process is the point.

		$this->assertStringContainsString( 'bare ', $out, $out );
		$this->assertStringNotContainsString( 'Fatal', $out );
		$this->assertMatchesRegularExpression( '/\{"ok":(true|false),"seconds":/', $out );
	}

	/**
	 * Settings defaults and field errors.
	 *
	 * @covers TC-IMG-002b
	 * @covers TC-IMG-002c
	 * @covers TC-IMG-003e
	 */
	public function test_settings_defaults_and_field_errors(): void {
		$this->as_admin();
		// The module loader read the switches before this test turned Images on; the settings
		// routes ask it, so use the same registry and repository the routes use, module on.
		$registry = new \EditorialOrbit\Core\Settings\SettingsRegistry( static fn(): bool => true );
		$registry->add_schema( new \EditorialOrbit\Modules\Images\ImagesTab( $this->container()->get( ImagesSettings::class ), $this->container()->get( Capabilities::class ) ) );
		$repository = new \EditorialOrbit\Core\Settings\SettingsRepository( $registry );
		$values     = $repository->all( 'images' );
		$this->assertTrue( $values['formats']['jpeg'] );
		$this->assertFalse( $values['formats']['svg'] );
		$this->assertSame( 20, $values['max_upload_mb'] );
		$this->assertSame( 'balanced', $values['quality'] );
		$this->assertSame(
			array(
				'on'         => true,
				'max_width'  => 2560,
				'max_height' => 2560,
			),
			$values['resize']
		);
		$this->assertFalse( $values['avif'] );

		try {
			$repository->save(
				'images',
				array(
					'max_upload_mb' => 201,
					'resize'        => array(
						'on'         => true,
						'max_width'  => 639,
						'max_height' => 8001,
					),
				),
				get_current_user_id()
			);
			$this->fail( 'Expected field errors.' );
		} catch ( \EditorialOrbit\Core\Rest\RestError $error ) {
			$this->assertSame( 400, $error->status() );
			$params = $error->to_wp_error()->get_error_data()['params'];
			$this->assertArrayHasKey( 'max_upload_mb', $params );
			$this->assertSame( 'Use 640 to 8000 pixels.', $params['resize'] );
		}

		$repository->save( 'images', array( 'quality' => 'smallest' ), get_current_user_id() );
		$this->assertSame( 'smallest', $this->container()->get( ImagesSettings::class )->get()['quality'] );
	}

	/**
	 * Image sizes list add validate and protect built ins.
	 *
	 * @covers TC-IMG-012
	 * @covers TC-IMG-012b
	 * @covers TC-IMG-012g
	 */
	public function test_image_sizes_list_add_validate_and_protect_built_ins(): void {
		$this->as_admin();
		$list = $this->call( 'GET', '/images/presets' )->get_data();
		$this->assertSame( array( 'social', 'hero', 'square' ), array_column( $list, 'slug' ) );
		$this->assertSame( array( 1200, 630 ), array( $list[0]['width'], $list[0]['height'] ) );

		$added = $this->call(
			'POST',
			'/images/presets',
			array(
				'name'    => 'Newsletter banner',
				'width'   => 1200,
				'height'  => 400,
				'crop'    => true,
				'use_for' => array( 'blocks' ),
			)
		);
		$this->assertSame( 201, $added->get_status() );
		$this->assertSame( 'newsletter-banner', $added->get_data()['slug'] );
		$this->assertSame( 'eorb-newsletter-banner', $added->get_data()['size'] );
		$this->assertArrayHasKey( 'eorb-newsletter-banner', wp_get_registered_image_subsizes() );
		$this->assertArrayHasKey( 'eorb-newsletter-banner', apply_filters( 'image_size_names_choose', array() ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.

		$bad = $this->call(
			'POST',
			'/images/presets',
			array(
				'name'   => 'Hero',
				'width'  => 15,
				'height' => 6001,
			)
		);
		$this->assertSame( 400, $bad->get_status() );
		$params = $bad->get_data()['data']['params'];
		$this->assertSame( 'There\'s already a size called Hero.', $params['name'] );
		$this->assertSame( 'Width must be between 16 and 6000', $params['width'] );

		$this->assertSame( 400, $this->call( 'DELETE', '/images/presets/social' )->get_status() );

		$deleted = $this->call( 'DELETE', '/images/presets/newsletter-banner' );
		$this->assertSame( array( 'deleted' => true ), $deleted->get_data() );

		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		$this->assertSame( 403, $this->call( 'POST', '/images/presets', array( 'name' => 'X1' ) )->get_status() );
		$this->assertSame( 200, $this->call( 'GET', '/images/presets' )->get_status() );
	}

	/**
	 * Only one size holds the social share role.
	 *
	 * @covers TC-IMG-012d
	 */
	public function test_only_one_size_holds_the_social_share_role(): void {
		$this->as_admin();
		$this->call( 'PUT', '/images/presets/hero', array( 'use_for' => array( 'social' ) ) );
		$list  = $this->call( 'GET', '/images/presets' )->get_data();
		$roles = array_column( $list, 'use_for', 'slug' );
		$this->assertSame( array( 'social' ), $roles['hero'] );
		$this->assertSame( array(), $roles['social'] );
		$this->assertSame( 'eorb-hero', apply_filters( 'eorb_share_image_sizes', array( 'eorb-social', 'large' ), 0 )[0] );
	}

	/**
	 * A size a site uses cant be deleted.
	 *
	 * @covers TC-IMG-016c
	 */
	public function test_a_size_a_site_uses_cant_be_deleted(): void {
		$this->as_admin();
		$this->call(
			'POST',
			'/images/presets',
			array(
				'name'   => 'Emea hero',
				'width'  => 1600,
				'height' => 600,
			)
		);
		$used = static fn( $names, $slug ) => 'emea-hero' === $slug ? array( 'emea.lumen.com' ) : $names;
		add_filter( 'eorb_img_preset_sites', $used, 10, 2 );

		$response = $this->call( 'DELETE', '/images/presets/emea-hero' );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'eorb_image_size_in_use', $response->get_data()['code'] );
		$this->assertSame( 'emea.lumen.com uses this size. Choose another size for it first.', $response->get_data()['message'] );
		remove_filter( 'eorb_img_preset_sites', $used, 10 );
	}

	/**
	 * Focal point is saved and crop sizes are queued.
	 *
	 * @covers TC-IMG-013b
	 * @covers TC-IMG-013g
	 */
	public function test_focal_point_is_saved_and_crop_sizes_are_queued(): void {
		$this->as_admin();
		$id = $this->upload_ok( ImageFixtures::jpeg_gps( 'focus.jpg', 1600, 1000 ) );

		$response = $this->call(
			'PUT',
			'/images/' . $id . '/focal-point',
			array(
				'x' => 0.52,
				'y' => 0.38,
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'x' => 0.52,
				'y' => 0.38,
			),
			$response->get_data()['focal_point']
		);
		$this->assertTrue( $response->get_data()['regenerating'] );
		$this->assertContains( 'eorb-social', $response->get_data()['sizes'] );
		$this->assertNotContains( 'medium', $response->get_data()['sizes'] );
		$this->assertSame(
			array(
				'x' => 0.52,
				'y' => 0.38,
			),
			FocalCrop::get( $id )
		);

		$this->assertSame(
			400,
			$this->call(
				'PUT',
				'/images/' . $id . '/focal-point',
				array(
					'x' => 1.2,
					'y' => -0.1,
				)
			)->get_status()
		);

		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );
		$this->assertContains(
			$this->call(
				'PUT',
				'/images/' . $id . '/focal-point',
				array(
					'x' => 0.5,
					'y' => 0.5,
				)
			)->get_status(),
			array( 403, 404 )
		);
	}

	/**
	 * Regenerate cuts crop sizes around the focal point.
	 *
	 * @covers TC-IMG-013e
	 * @covers TC-IMG-013f
	 */
	public function test_regenerate_cuts_crop_sizes_around_the_focal_point(): void {
		$id     = $this->upload_ok( ImageFixtures::jpeg_gps( 'cut.jpg', 3000, 1200 ) );
		$before = $this->files( $id )['meta']['sizes'];
		$medium = hash_file( 'sha256', $this->files( $id )['dir'] . '/' . $before['medium']['file'] );

		FocalCrop::save( $id, 0.0, 0.5 );
		$regen = $this->container()->get( Regenerator::class );
		$this->assertTrue( $regen->regenerate( $id, array( 'eorb-square', 'thumbnail' ) ) );

		$after = $this->files( $id );
		$this->assertSame( 1080, $after['meta']['sizes']['eorb-square']['width'] );
		$this->assertArrayHasKey( 'image/webp', $after['meta']['sizes']['eorb-square']['sources'] );
		// Other sizes keep their bytes.
		$this->assertSame( $medium, hash_file( 'sha256', $after['dir'] . '/' . $after['meta']['sizes']['medium']['file'] ) );
	}
}
