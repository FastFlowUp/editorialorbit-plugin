<?php
/**
 * Pure helpers of the bundle loader (M2-T09, M2-T10, M2-T13).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\Import;

use EditorialOrbit\Modules\Import\Bundle\BundleReader;
use EditorialOrbit\Modules\Import\IdMap;
use EditorialOrbit\Modules\Import\Importers\AssetsImporter;
use EditorialOrbit\Modules\Import\Importers\FieldsImporter;
use EditorialOrbit\Modules\Import\Importers\LabelsImporter;
use EditorialOrbit\Modules\Import\Importers\WorkflowsImporter;
use EditorialOrbit\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Zip names, hashes, keys and URL replacement.
 */
final class ImportHelpersTest extends TestCase {

	protected function set_up(): void {
		parent::set_up();
		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( static fn( $value, $flags = 0 ) => json_encode( $value, $flags ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- stand-in for WordPress.
	}

	/**
	 * Unsafe entry names are refused before extraction.
	 *
	 * @covers TC-IMP-001g
	 */
	public function test_unsafe_entry_names(): void {
		foreach ( array( '../evil.php', 'a/../../evil.php', '/etc/passwd', 'C:/evil.php', 'a\\b.json', '' ) as $name ) {
			$this->assertNotNull( BundleReader::unsafe_name( $name ), $name );
		}
		foreach ( array( 'manifest.json', 'tasks.0001.json', 'assets/ab/ab12.png', 'a..b.json' ) as $name ) {
			$this->assertNull( BundleReader::unsafe_name( $name ), $name );
		}
	}

	/**
	 * Source hashes don't depend on key order (planner, EO-IMP-006).
	 *
	 * @covers TC-IMP-006
	 */
	public function test_hash_is_canonical(): void {
		$a = array(
			'title' => 'A',
			'seo'   => array(
				'b' => 1,
				'a' => 2,
			),
			'list'  => array( 3, 1, 2 ),
		);
		$b = array(
			'list'  => array( 3, 1, 2 ),
			'seo'   => array(
				'a' => 2,
				'b' => 1,
			),
			'title' => 'A',
		);
		$this->assertSame( IdMap::hash( $a ), IdMap::hash( $b ) );
		$b['list'] = array( 1, 2, 3 );
		$this->assertNotSame( IdMap::hash( $a ), IdMap::hash( $b ), 'List order matters.' );
	}

	/**
	 * Keys and slugs the site accepts.
	 */
	public function test_keys_and_slugs(): void {
		$this->assertSame( 'target_url', FieldsImporter::key( 'target-url' ) );
		$this->assertSame( 'content_format', LabelsImporter::slug( 'content_format' ) );
		$this->assertSame( 'a_very_long_label_type_', substr( LabelsImporter::slug( 'a very long label type slug here' ), 0, 23 ) );
		$this->assertSame( 'imp-ss-blog-draft', WorkflowsImporter::step_key( 'ss-blog-draft' ) );
		$long = WorkflowsImporter::step_key( str_repeat( 'x', 120 ) );
		$this->assertLessThanOrEqual( 64, strlen( $long ) );
		$this->assertNotSame( $long, WorkflowsImporter::step_key( str_repeat( 'x', 121 ) ) );
	}

	/**
	 * CMP URLs become attachment URLs with wp-image classes.
	 *
	 * @covers TC-IMP-007e
	 */
	public function test_replace_urls(): void {
		$map  = array(
			'https://cmp.example/files/a.png' => array(
				'url' => 'https://site.test/wp-content/uploads/a.png',
				'id'  => 12,
			),
		);
		$html = '<p><img src="https://cmp.example/files/a.png" alt="A"></p><p><img class="big" src="https://cmp.example/files/a.png"></p><a href="https://cmp.example/files/a.png">file</a>';
		$out  = AssetsImporter::replace_urls( $html, $map );

		$this->assertStringNotContainsString( 'cmp.example', $out );
		$this->assertSame( 2, substr_count( $out, 'wp-image-12' ) );
		$this->assertStringContainsString( 'class="big wp-image-12"', $out );
		$this->assertSame( $html, AssetsImporter::replace_urls( $html, array() ) );
	}
}
