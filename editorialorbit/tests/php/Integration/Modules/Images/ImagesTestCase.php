<?php
/**
 * Shared set-up for the Image optimisation tests: the module loaded and on, defaults, helpers.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Images;

use EditorialOrbit\Core\Capabilities\Capabilities as RoleCapabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Modules\Images\Bulk\BulkOptimiser;
use EditorialOrbit\Modules\Images\Capabilities;
use EditorialOrbit\Modules\Images\ImagesServiceProvider;
use EditorialOrbit\Modules\Images\ImagesSettings;
use EditorialOrbit\Modules\Images\Rest\ImagesController;
use EditorialOrbit\Plugin;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Base for the IMG integration tests. The image editor is chosen by the CI job
 * (compatibility.md §9, R715): `EORB_TEST_IMAGE_EDITOR=gd` (the default) or `imagick` forces
 * that editor through `wp_image_editors`; `EORB_TEST_NO_AVIF=1` swaps in editors that report
 * no AVIF support, the way a host without libavif or an AV1 encoder answers.
 */
abstract class ImagesTestCase extends WP_UnitTestCase {

	/**
	 * Attachments made by a test.
	 *
	 * @var list<int>
	 */
	protected array $attachments = array();

	/**
	 * The real capability check, made once per run (the AVIF test encode is slow).
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $caps = null;

	/**
	 * Set up.
	 */
	public function set_up(): void {
		// Hooks are added after the parent saved or restored them, so every test has one set of
		// the module's hooks (added before, they would pile up from the second test on and the
		// pipeline would run twice per upload).
		parent::set_up();

		$container = $this->container();
		$existing  = null;
		foreach ( Plugin::instance()->providers() as $provider ) {
			if ( $provider instanceof ImagesServiceProvider ) {
				$existing = $provider;
			}
		}
		if ( null === $existing ) {
			Plugin::instance()->add_provider( new ImagesServiceProvider() );
		} else {
			if ( ! $container->has( ImagesController::class ) ) {
				$existing->register( $container );
			}
			$existing->boot();
		}

		( new RoleInstaller( new RoleCapabilities() ) )->install();
		$switches           = get_option( ModuleLoader::OPTION, array() );
		$switches           = is_array( $switches ) ? $switches : array();
		$switches['images'] = true;
		update_option( ModuleLoader::OPTION, $switches );
		delete_option( ImagesSettings::OPTION );
		delete_option( BulkOptimiser::OPTION );
		// The editor of this CI job (compatibility.md §9): GD unless the job says Imagick.
		add_filter( 'wp_image_editors', array( self::class, 'job_editors' ) );
		if ( null === self::$caps ) {
			self::$caps = ( new Capabilities() )->detect();
		}
		set_transient( Capabilities::TRANSIENT, self::$caps, DAY_IN_SECONDS );

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();
	}

	/**
	 * `wp_image_editors`: GD only.
	 *
	 * @return list<string>
	 */
	public static function gd_only(): array {
		return array( 'WP_Image_Editor_GD' );
	}

	/**
	 * The editor this job runs on: `EORB_TEST_IMAGE_EDITOR` (`gd` or `imagick`), with
	 * `EORB_TEST_NO_AVIF` swapping in the editors without AVIF.
	 *
	 * @return list<string>
	 */
	public static function job_editors(): array {
		$no_avif = '' !== (string) getenv( 'EORB_TEST_NO_AVIF' ) && '0' !== (string) getenv( 'EORB_TEST_NO_AVIF' );

		if ( 'imagick' === self::job_editor() ) {
			return array( $no_avif ? NoAvifImagickEditor::class : 'WP_Image_Editor_Imagick' );
		}

		return array( $no_avif ? NoAvifGdEditor::class : 'WP_Image_Editor_GD' );
	}

	/**
	 * `gd` or `imagick`, from `EORB_TEST_IMAGE_EDITOR`.
	 */
	public static function job_editor(): string {
		return 'imagick' === strtolower( (string) getenv( 'EORB_TEST_IMAGE_EDITOR' ) ) ? 'imagick' : 'gd';
	}

	/**
	 * Tear down: delete the files the test made.
	 */
	public function tear_down(): void {
		foreach ( $this->attachments as $id ) {
			wp_delete_attachment( $id, true );
		}
		$this->attachments         = array();
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		wp_set_current_user( 0 );
		delete_option( ImagesSettings::OPTION );
		parent::tear_down();
	}

	/**
	 * The plugin container.
	 */
	protected function container(): Container {
		return Plugin::instance()->container();
	}

	/**
	 * Change some settings directly.
	 *
	 * @param array<string, mixed> $changes Keys.
	 */
	protected function settings( array $changes ): void {
		$stored = get_option( ImagesSettings::OPTION, array() );
		update_option( ImagesSettings::OPTION, array_merge( is_array( $stored ) ? $stored : array(), $changes ) );
	}

	/**
	 * Upload a file the way the Media Library does (through wp_handle_sideload and the
	 * attachment metadata step). Returns the attachment ID or the error message.
	 *
	 * @param string $path Source file (copied).
	 * @return int|string
	 */
	protected function upload( string $path ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$tmp = wp_tempnam( wp_basename( $path ) );
		copy( $path, $tmp );

		$id = media_handle_sideload(
			array(
				'name'     => wp_basename( $path ),
				'tmp_name' => $tmp,
				'size'     => filesize( $tmp ),
				'error'    => 0,
			),
			0
		);
		if ( is_wp_error( $id ) ) {
			return $id->get_error_message();
		}
		$this->attachments[] = (int) $id;

		return (int) $id;
	}

	/**
	 * Upload and assert it worked.
	 *
	 * @param string $path Source file.
	 */
	protected function upload_ok( string $path ): int {
		$id = $this->upload( $path );
		$this->assertIsInt( $id, is_string( $id ) ? $id : '' );

		return (int) $id;
	}

	/**
	 * Every file of an attachment by role: main, original, sizes, versions.
	 *
	 * @param int $id Attachment ID.
	 * @return array{dir: string, meta: array<string, mixed>, main: string}
	 */
	protected function files( int $id ): array {
		$meta = wp_get_attachment_metadata( $id );
		$file = (string) get_attached_file( $id );

		return array(
			'dir'  => dirname( $file ),
			'meta' => is_array( $meta ) ? $meta : array(),
			'main' => $file,
		);
	}

	/**
	 * A REST call as the current user.
	 *
	 * @param string               $method Method.
	 * @param string               $path   Path under the namespace.
	 * @param array<string, mixed> $params Params.
	 */
	protected function call( string $method, string $path, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/editorialorbit/v1' . $path );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * An administrator, signed in.
	 */
	protected function as_admin(): int {
		$id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $id );

		return $id;
	}
}
