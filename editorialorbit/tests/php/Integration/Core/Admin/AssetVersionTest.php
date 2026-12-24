<?php
/**
 * The `ver` of the Orbit UI handles (EO-DS-014).
 *
 * @package EditorialOrbit\Tests
 *
 * @covers TC-DS-014e `ver` of `editorialorbit-ui` comes from the build's `.asset.php`: it changes
 *                    with a release build whose files changed and is the same for two builds of
 *                    the same commit (the hash itself: packages/ui/tests/unit/asset-version.test.ts)
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Admin;

use EditorialOrbit\Core\Admin\AssetLoader;
use WP_UnitTestCase;

/**
 * Two release builds, written as fixture build folders, registered in turn.
 */
final class AssetVersionTest extends WP_UnitTestCase {

	/**
	 * Fixture build folders made for one test.
	 *
	 * @var array<int, string>
	 */
	private array $dirs = array();

	public function tear_down(): void {
		$this->deregister();
		foreach ( $this->dirs as $dir ) {
			foreach ( (array) glob( $dir . '*' ) as $file ) {
				if ( is_string( $file ) && is_file( $file ) ) {
					wp_delete_file( $file );
				}
			}
			if ( is_dir( $dir ) ) {
				rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- test temp folder.
			}
		}
		parent::tear_down();
	}

	/**
	 * A release's build folder: orbit-ui.js, .css and .asset.php with that version.
	 *
	 * @param string $version The `.asset.php` version (the build's content hash).
	 * @return string Folder path with a trailing slash.
	 */
	private function build( string $version ): string {
		$dir = get_temp_dir() . 'eorb-asset-ver-' . wp_generate_password( 8, false ) . '/';
		wp_mkdir_p( $dir );
		$this->dirs[] = $dir;
		file_put_contents( $dir . 'orbit-ui.js', '/* orbit ui */' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
		file_put_contents( $dir . 'orbit-ui.css', '/* orbit ui */' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
		file_put_contents( $dir . 'orbit-shield.css', '/* shield */' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
			$dir . 'orbit-ui.asset.php',
			"<?php return array( 'dependencies' => array( 'react' ), 'version' => '" . $version . "' );"
		);
		return $dir;
	}

	/**
	 * Register the shared handles from one build folder and return the versions WordPress
	 * prints as `ver=` for the script, the stylesheet and the shield.
	 *
	 * @param string $dir Build folder.
	 * @return array<string, string|bool|null>
	 */
	private function versions( string $dir ): array {
		$this->deregister();
		( new AssetLoader( $dir, 'https://example.org/build/' ) )->register_shared();
		return array(
			'script' => wp_scripts()->registered[ AssetLoader::UI_HANDLE ]->ver ?? null,
			'style'  => wp_styles()->registered[ AssetLoader::UI_HANDLE ]->ver ?? null,
			'shield' => wp_styles()->registered[ AssetLoader::SHIELD_HANDLE ]->ver ?? null,
		);
	}

	/**
	 * Forget the handles between builds.
	 */
	private function deregister(): void {
		wp_deregister_script( AssetLoader::UI_HANDLE );
		wp_deregister_style( AssetLoader::UI_HANDLE );
		wp_deregister_style( AssetLoader::SHIELD_HANDLE );
	}

	/**
	 * TC-DS-014e: a new release build changes `ver`; the same build twice keeps it.
	 */
	public function test_ver_follows_the_build_and_is_stable_for_the_same_build(): void {
		$release_one = $this->build( '1a2b3c4d5e6f7a8b9c0d' );
		$release_two = $this->build( 'f0e1d2c3b4a596877869' );
		$rebuild_one = $this->build( '1a2b3c4d5e6f7a8b9c0d' );

		$one   = $this->versions( $release_one );
		$two   = $this->versions( $release_two );
		$again = $this->versions( $rebuild_one );

		$this->assertSame(
			array(
				'script' => '1a2b3c4d5e6f7a8b9c0d',
				'style'  => '1a2b3c4d5e6f7a8b9c0d',
				'shield' => '1a2b3c4d5e6f7a8b9c0d',
			),
			$one,
			'Every Orbit UI handle takes the build hash, not the plugin version.'
		);
		$this->assertSame( 'f0e1d2c3b4a596877869', $two['script'] );
		$this->assertNotSame( $one, $two, 'A new release build changes ver.' );
		$this->assertSame( $one, $again, 'Two builds of the same commit keep ver.' );
	}

	/**
	 * The printed tag carries the hash as its query string.
	 */
	public function test_the_script_tag_carries_the_hash(): void {
		$this->versions( $this->build( '0123456789abcdef0123' ) );

		ob_start();
		wp_scripts()->do_item( AssetLoader::UI_HANDLE );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'orbit-ui.js?ver=0123456789abcdef0123', $html );
	}
}
