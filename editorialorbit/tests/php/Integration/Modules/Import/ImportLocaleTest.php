<?php
/**
 * A bundle task's locale survives the load (M2-T49, EO-CORE-016, R54d).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Import;

use EditorialOrbit\Modules\Import\ImportRun;

/**
 * `valid.zip` with `locale: es_ES` on t03 and none on t04.
 */
final class ImportLocaleTest extends ImportTestCase {

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		remove_all_filters( 'locale' );
		parent::tear_down();
	}

	/**
	 * The given locale is kept; a task without one gets the site locale; a value WordPress
	 * can't use counts as none.
	 *
	 * @covers TC-CORE-016e
	 */
	public function test_bundle_locale_kept_else_site_locale(): void {
		add_filter( 'locale', static fn(): string => 'de_DE' );
		$dir = $this->unzip_fixture( 'valid.zip' );
		self::rewrite(
			$dir,
			'tasks.json',
			static function ( array $data ): array {
				foreach ( $data['records'] as $i => $record ) {
					if ( 't03' === $record['source_id'] ) {
						$data['records'][ $i ]['locale'] = 'es_ES';
					}
					if ( 't04' === $record['source_id'] ) {
						unset( $data['records'][ $i ]['locale'] );
					}
					if ( 't05' === $record['source_id'] ) {
						$data['records'][ $i ]['locale'] = '<script>';
					}
				}
				return $data;
			}
		);
		self::zip_dir( $dir, $dir . '.zip' );

		$run = $this->import( $dir . '.zip' );
		$this->assertSame( ImportRun::DONE, $run->status, (string) $run->error );

		$this->assertSame( 'es_ES', $this->task( (int) $this->local( 'tasks', 't03' ) )->locale );
		$this->assertSame( 'de_DE', $this->task( (int) $this->local( 'tasks', 't04' ) )->locale );
		$this->assertSame( 'de_DE', $this->task( (int) $this->local( 'tasks', 't05' ) )->locale );
	}
}
