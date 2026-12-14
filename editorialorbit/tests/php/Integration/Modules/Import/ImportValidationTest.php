<?php
/**
 * Validation refuses broken bundles and writes nothing (M2-T09, EO-IMP-001).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Import;

use EditorialOrbit\Modules\Import\Bundle\BundleException;
use EditorialOrbit\Modules\Import\Bundle\BundleReader;
use EditorialOrbit\Modules\Import\ImportRun;
use EditorialOrbit\Modules\Import\ImportStorage;

/**
 * The fixture bundles from the importer (R418) plus broken variants built here.
 */
final class ImportValidationTest extends ImportTestCase {

	/**
	 * Checksum mismatch writes nothing.
	 *
	 * @covers TC-IMP-001c
	 */
	public function test_checksum_mismatch_writes_nothing(): void {
		$before = $this->counts();
		$run    = $this->import( self::fixture( 'broken-checksum.zip' ) );

		$this->assertSame( ImportRun::FAILED, $run->status );
		$this->assertSame( $before, $this->counts() );
		$errors = $this->report( $run )['validation']['errors'];
		$this->assertContains( 'checksum mismatch', array_column( $errors, 'reason' ) );
		$this->assertNotEmpty( array_filter( array_column( $errors, 'file' ) ) );
	}

	/**
	 * Missing campaign reference writes nothing.
	 *
	 * @covers TC-IMP-001d
	 */
	public function test_missing_campaign_reference_writes_nothing(): void {
		$before = $this->counts();
		$run    = $this->import( self::fixture( 'bad-reference.zip' ) );

		$this->assertSame( ImportRun::FAILED, $run->status );
		$this->assertSame( $before, $this->counts() );
		$errors = $this->report( $run )['validation']['errors'];
		$match  = array_values( array_filter( $errors, static fn( array $error ): bool => 'cmp-8812' === $error['source_id'] ) );
		$this->assertNotEmpty( $match );
		$this->assertStringStartsWith( 'Missing campaign reference', $match[0]['reason'] );
		$this->assertSame( 'tasks.json', $match[0]['file'] );
	}

	/**
	 * Schema error names file record and field.
	 *
	 * @covers TC-IMP-001e
	 */
	public function test_schema_error_names_file_record_and_field(): void {
		$dir = $this->unzip_fixture( 'valid.zip' );
		self::rewrite(
			$dir,
			'tasks.json',
			static function ( array $data ): array {
				$data['records'][2]['title'] = 42;
				return $data;
			}
		);
		$zip = $dir . '.zip';
		self::zip_dir( $dir, $zip );

		$before = $this->counts();
		$run    = $this->import( $zip );

		$this->assertSame( ImportRun::FAILED, $run->status );
		$this->assertSame( $before, $this->counts() );
		$errors = $this->report( $run )['validation']['errors'];
		$this->assertSame( 'tasks.json', $errors[0]['file'] );
		$this->assertSame( 't03', $errors[0]['source_id'] );
		$this->assertStringStartsWith( 'title', $errors[0]['reason'] );
	}

	/**
	 * Newer major is refused with the update message.
	 *
	 * @covers TC-IMP-001f
	 */
	public function test_newer_major_is_refused_with_the_update_message(): void {
		$before = $this->counts();
		$run    = $this->import( self::fixture( 'newer-major.zip' ) );

		$this->assertSame( ImportRun::FAILED, $run->status );
		$this->assertSame( 'Update EditorialOrbit to import this bundle', $run->error );
		$this->assertSame( $before, $this->counts() );
	}

	/**
	 * Zip slip entries are refused before anything is written.
	 *
	 * @covers TC-IMP-001g
	 */
	public function test_zip_slip_entries_are_refused_before_anything_is_written(): void {
		$storage = new ImportStorage( $this->base );
		$target  = $storage->create_run_dir();
		$this->assertFileExists( $target . '/index.php' );
		$this->assertStringContainsString( 'Require all denied', (string) file_get_contents( $target . '/.htaccess' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test read.
		$this->assertSame( 32, strlen( basename( $target ) ) );

		$cases = array(
			'../evil.php'     => 'traversal',
			'/tmp/evil.php'   => 'absolute',
			'a\\..\\evil.php' => 'backslash',
		);
		foreach ( $cases as $name => $label ) {
			$zip     = $this->base . '/' . $label . '.zip';
			$archive = new \ZipArchive();
			$archive->open( $zip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE );
			$archive->addFromString( 'manifest.json', '{}' );
			$archive->addFromString( $name, '<?php echo 1;' );
			$archive->close();

			try {
				( new BundleReader() )->unpack( $zip, $target . '/bundle-' . $label );
				$this->fail( 'Expected the ' . $label . ' entry to be refused.' );
			} catch ( BundleException $error ) {
				$this->assertSame( 'unsafe_zip', $error->error_code );
			}
			$this->assertDirectoryDoesNotExist( $target . '/bundle-' . $label );
		}
		$this->assertFileDoesNotExist( dirname( $target ) . '/evil.php' );

		$zip     = $this->base . '/symlink.zip';
		$archive = new \ZipArchive();
		$archive->open( $zip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE );
		$archive->addFromString( 'link', '/etc/passwd' );
		$archive->setExternalAttributesName( 'link', \ZipArchive::OPSYS_UNIX, ( 0120777 << 16 ) );
		$archive->close();
		$this->expectException( BundleException::class );
		( new BundleReader() )->unpack( $zip, $target . '/bundle-link' );
	}

	/**
	 * An unsafe upload fails the run with a report; nothing is imported.
	 *
	 * @covers TC-IMP-001g
	 */
	public function test_unsafe_bundle_fails_the_run(): void {
		$zip     = $this->base . '-slip.zip';
		$archive = new \ZipArchive();
		$archive->open( $zip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE );
		$archive->addFromString( '../../evil.php', '<?php echo 1;' );
		$archive->close();

		$before = $this->counts();
		$run    = $this->import( $zip );
		$this->assertSame( ImportRun::FAILED, $run->status );
		$this->assertSame( $before, $this->counts() );
		$this->assertSame( 'unsafe_zip', $this->report( $run )['validation']['errors'][0]['code'] );
	}
}
