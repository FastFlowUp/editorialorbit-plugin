<?php
/**
 * Translations for lazy-loaded chunks (R253).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Admin;

use EditorialOrbit\Core\Admin\AssetLoader;
use WP_UnitTestCase;

/**
 * A screen's tabs, panels and dialogs load on demand as their own chunks; their strings are
 * merged into the entry's translations, so `__()` in a chunk is translated too.
 */
final class ChunkTranslationsTest extends WP_UnitTestCase {

	private const HANDLE = 'eorb-test-chunked-entry';
	private const LOCALE = 'de_DE';

	/**
	 * Languages folder made for one test.
	 *
	 * @var string
	 */
	private string $dir = '';

	/**
	 * Files written outside $dir (wp-content/languages/plugins).
	 *
	 * @var array<int, string>
	 */
	private array $written = array();

	public function set_up(): void {
		parent::set_up();
		$this->dir = get_temp_dir() . 'eorb-chunk-i18n-' . wp_generate_password( 8, false );
		wp_mkdir_p( $this->dir );
		add_filter( 'pre_determine_locale', static fn(): string => self::LOCALE );
	}

	public function tear_down(): void {
		foreach ( array_merge( $this->written, (array) glob( $this->dir . '/*.json' ) ) as $file ) {
			if ( is_string( $file ) && is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
		if ( is_dir( $this->dir ) ) {
			rmdir( $this->dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- test temp folder.
		}
		wp_deregister_script( self::HANDLE );
		parent::tear_down();
	}

	/**
	 * The entry's own strings and its chunk's strings come back as one translation file.
	 *
	 * @covers TC-CORE-SEC-04b
	 */
	public function test_chunk_strings_are_merged_into_the_entry(): void {
		$this->register_entry( array( 'fake-chunk.js' ) );
		$this->write_json(
			$this->dir,
			'build/fake-entry.js',
			array(
				'Plan'    => array( 'Planung' ),
				'Details' => array( 'Einzelheiten (Eintrag)' ),
			)
		);
		$this->write_json(
			$this->dir,
			'build/fake-chunk.js',
			array(
				'Details'   => array( 'Einzelheiten (Chunk)' ),
				'Add field' => array( 'Feld hinzufügen' ),
			)
		);

		$messages = $this->messages( load_script_textdomain( self::HANDLE, 'editorialorbit', $this->dir ) );

		$this->assertSame( array( 'Planung' ), $messages['Plan'] );
		$this->assertSame( array( 'Feld hinzufügen' ), $messages['Add field'], 'The chunk string is in the entry translations.' );
		$this->assertSame( array( 'Einzelheiten (Eintrag)' ), $messages['Details'], 'The entry wins when both translate a string.' );
		$this->assertArrayHasKey( '', $messages, 'The entry header (plural forms, language) is kept.' );
	}

	/**
	 * An entry without a translation file of its own still gets its chunks' strings.
	 *
	 * @covers TC-CORE-SEC-04b
	 */
	public function test_chunk_strings_load_when_the_entry_has_no_file(): void {
		$this->register_entry( array( 'fake-chunk.js', 'fake-other.js' ) );
		$this->write_json( $this->dir, 'build/fake-chunk.js', array( 'Add field' => array( 'Feld hinzufügen' ) ) );
		$this->write_json( $this->dir, 'build/fake-other.js', array( 'History' => array( 'Verlauf' ) ) );

		$messages = $this->messages( load_script_textdomain( self::HANDLE, 'editorialorbit', $this->dir ) );

		$this->assertSame( array( 'Feld hinzufügen' ), $messages['Add field'] );
		$this->assertSame( array( 'Verlauf' ), $messages['History'] );
	}

	/**
	 * Nothing changes for another text domain, or when no chunk has a file.
	 *
	 * @covers TC-CORE-SEC-04b
	 */
	public function test_other_domains_and_missing_files_are_left_alone(): void {
		$this->register_entry( array( 'fake-chunk.js' ) );

		$this->assertFalse( load_script_textdomain( self::HANDLE, 'editorialorbit', $this->dir ), 'No entry or chunk file: no translations.' );

		$this->write_json( $this->dir, 'build/fake-chunk.js', array( 'Add field' => array( 'Feld hinzufügen' ) ) );
		$this->assertFalse( load_script_textdomain( self::HANDLE, 'other-domain', $this->dir ), 'Chunks are merged only for the domain they were registered with.' );
	}

	/**
	 * The real task entry lists its lazy chunks in task.asset.php, and a language pack file
	 * for `build/task-details.js` in wp-content/languages/plugins reaches the task script.
	 *
	 * @covers TC-CORE-SEC-04b
	 */
	public function test_built_task_entry_gets_its_details_chunk_from_a_language_pack(): void {
		$asset_file = EORB_PATH . 'build/task.asset.php';
		if ( ! is_readable( $asset_file ) ) {
			$this->markTestSkipped( 'Run `npm run build -w editorialorbit` first.' );
		}
		$asset = require $asset_file;
		$this->assertIsArray( $asset );
		$this->assertContains( 'task-details.js', $asset['chunks'] ?? array(), 'The build lists the lazy chunks in the .asset.php.' );

		$packs = WP_LANG_DIR . '/plugins';
		if ( ! wp_mkdir_p( $packs ) || ! wp_is_writable( $packs ) ) {
			$this->markTestSkipped( 'wp-content/languages/plugins is not writable.' );
		}
		$this->written[] = $this->write_json( $packs, 'build/task-details.js', array( 'Add field' => array( 'Feld hinzufügen' ) ) );

		$loader = new AssetLoader( EORB_PATH . 'build/', plugins_url( 'build/', EORB_FILE ) );
		$this->assertTrue( $loader->enqueue_entry( 'task' ) );

		$messages = $this->messages( load_script_textdomain( 'editorialorbit-task', 'editorialorbit', EORB_PATH . 'languages' ) );
		$this->assertSame( array( 'Feld hinzufügen' ), $messages['Add field'] );

		wp_dequeue_script( 'editorialorbit-task' );
		wp_deregister_script( 'editorialorbit-task' );
	}

	/**
	 * Register the fake entry `build/fake-entry.js` of this plugin with its chunks.
	 *
	 * @param array<int, string> $chunks Chunk files, relative to build/.
	 */
	private function register_entry( array $chunks ): void {
		wp_register_script( self::HANDLE, plugins_url( 'build/fake-entry.js', EORB_FILE ), array(), '1', true );
		wp_set_script_translations( self::HANDLE, 'editorialorbit', $this->dir );
		AssetLoader::translate_chunks( self::HANDLE, array( 'chunks' => $chunks ), 'editorialorbit', $this->dir );
	}

	/**
	 * Write a Jed translation file the way `wp i18n make-json` names it.
	 *
	 * @param string                            $dir      Folder.
	 * @param string                            $relative Script path relative to the plugin folder.
	 * @param array<string, array<int, string>> $strings  Translations.
	 * @return string The file written.
	 */
	private function write_json( string $dir, string $relative, array $strings ): string {
		$file = $dir . '/editorialorbit-' . self::LOCALE . '-' . md5( $relative ) . '.json';
		$data = array(
			'translation-revision-date' => '2026-12-05 00:00+0000',
			'generator'                 => 'WP-CLI/2.11.0',
			'source'                    => $relative,
			'domain'                    => 'messages',
			'locale_data'               => array(
				'messages' => array(
					'' => array(
						'domain'       => 'messages',
						'lang'         => self::LOCALE,
						'plural-forms' => 'nplurals=2; plural=(n != 1);',
					),
				) + $strings,
			),
		);
		file_put_contents( $file, (string) wp_json_encode( $data ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.

		return $file;
	}

	/**
	 * The messages of a JSON translation string.
	 *
	 * @param string|false $json Translations.
	 * @return array<string, mixed> Messages.
	 */
	private function messages( $json ): array {
		$this->assertIsString( $json, 'Translations were loaded.' );
		$data = json_decode( $json, true );
		$this->assertIsArray( $data );

		return $data['locale_data']['messages'];
	}
}
