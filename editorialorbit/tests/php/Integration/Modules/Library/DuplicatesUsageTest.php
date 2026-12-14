<?php
/**
 * Duplicates, usage and the usage report (EO-LIB-006, EO-LIB-007, EO-LIB-008).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Library;

use EditorialOrbit\Core\Exports\ExportService;
use EditorialOrbit\Core\Exports\Jobs\ExportCsvJob;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Modules\Library\Duplicates\DuplicateService;
use EditorialOrbit\Modules\Library\Usage\UsageIndexer;
use EditorialOrbit\Modules\Library\Usage\UsageRepository;

/**
 * Hashing, merging, usage indexing and the report.
 */
final class DuplicatesUsageTest extends LibraryTestCase {

	/**
	 * The hash is the file's sha256; the hook fires; nothing is hashed in the upload request.
	 *
	 * @covers TC-LIB-006
	 */
	public function test_hash_after_upload(): void {
		$this->sign_in( 'editor' );
		$hashed = array();
		add_action(
			'eorb_asset_hashed',
			static function ( $id, $sha ) use ( &$hashed ): void {
				$hashed[ $id ] = $sha;
			},
			10,
			2
		);

		$id = $this->upload();
		$this->assertArrayNotHasKey( $id, $hashed, 'The upload request does not hash.' );
		$this->assertNotEmpty( $this->get( JobScheduler::class )->pending( DuplicateService::JOB_ONE, array( 'attachment_id' => $id ), 'library' ) );

		$this->get( DuplicateService::class )->run_one( array( 'attachment_id' => $id ) );
		$expected = hash_file( 'sha256', (string) get_attached_file( $id ) );
		$this->assertSame( $expected, $this->assets()->find( $id )['sha256'] );
		$this->assertSame( $expected, $hashed[ $id ] );
	}

	/**
	 * Use existing deletes the new upload; keep both keeps it.
	 *
	 * @covers TC-LIB-006c
	 */
	public function test_resolve_upload(): void {
		$this->sign_in( 'editor' );
		$existing = $this->upload();
		$new      = $this->upload();

		$keep = $this->call(
			'POST',
			'/duplicates/resolve-upload',
			array(
				'new_id'      => $new,
				'existing_id' => $existing,
				'action'      => 'keep_both',
			)
		);
		$this->assertSame( array( 'use_id' => $new ), $keep->get_data() );

		$use = $this->call(
			'POST',
			'/duplicates/resolve-upload',
			array(
				'new_id'      => $new,
				'existing_id' => $existing,
				'action'      => 'use_existing',
			)
		);
		$this->assertSame( array( 'use_id' => $existing ), $use->get_data() );
		$this->assertNull( get_post( $new ) );
	}

	/**
	 * Merging repoints blocks, classic images and featured images, then trashes the rest.
	 *
	 * @covers TC-LIB-006d
	 */
	public function test_merge_repoints_and_trashes(): void {
		$this->sign_in( 'editor' );
		$keep  = $this->attachment( 'dashboard-hero.png' );
		$other = $this->attachment( 'dashboard-hero-2.png' );
		$third = $this->attachment( 'dashboard-hero-3.png' );
		foreach ( array( $keep, $other, $third ) as $id ) {
			$this->assets()->upsert( $id, array( 'sha256' => str_repeat( 'a', 64 ) ) );
		}

		$post = self::factory()->post->create(
			array(
				'post_content' => '<!-- wp:image {"id":' . $other . '} --><figure class="wp-block-image"><img class="wp-image-' . $other . '" src="x"/></figure><!-- /wp:image -->',
			)
		);
		set_post_thumbnail( $post, $third );
		$this->get( UsageIndexer::class )->index( $post );

		$groups = $this->call( 'GET', '/duplicates' )->get_data();
		$this->assertCount( 3, $groups[0]['attachments'] );

		$result = $this->call( 'POST', '/duplicates/' . str_repeat( 'a', 64 ) . '/merge', array( 'keep_id' => $keep ) )->get_data();
		$this->assertSame( $keep, $result['kept'] );
		$this->assertEqualsCanonicalizing( array( $other, $third ), $result['trashed'] );
		$this->assertSame( 1, $result['repointed_posts'] );

		$content = (string) get_post_field( 'post_content', $post );
		$this->assertStringContainsString( '"id":' . $keep, $content );
		$this->assertStringContainsString( 'wp-image-' . $keep, $content );
		$this->assertSame( $keep, (int) get_post_thumbnail_id( $post ) );
		$this->assertSame( 'trash', get_post_status( $other ) );
	}

	/**
	 * A file the editor can't delete stops the whole merge.
	 *
	 * @covers TC-LIB-006e
	 */
	public function test_merge_is_all_or_nothing(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->sign_in( 'author' );
		$author_user = get_current_user_id();
		$keep        = (int) self::factory()->attachment->create( array( 'post_author' => $author_user ) );
		$theirs      = (int) self::factory()->attachment->create( array( 'post_author' => $admin ) );
		foreach ( array( $keep, $theirs ) as $id ) {
			$this->assets()->upsert( $id, array( 'sha256' => str_repeat( 'b', 64 ) ) );
		}
		get_user_by( 'id', $author_user )->add_cap( 'eorb_manage_library' );

		$response = $this->call( 'POST', '/duplicates/' . str_repeat( 'b', 64 ) . '/merge', array( 'keep_id' => $keep ) );
		$this->assertSame( 403, $response->get_status() );
		$this->assertNotSame( 'trash', get_post_status( $theirs ) );
	}

	/**
	 * Back-fill hashes in batches of 50; authors can't list duplicates.
	 *
	 * @covers TC-LIB-006f
	 * @covers TC-LIB-006g
	 */
	public function test_backfill_batches(): void {
		$uploads = wp_upload_dir();
		copy( DIR_TESTDATA . '/images/canola.jpg', $uploads['basedir'] . '/eorb-canola.jpg' );
		$ids = array();
		for ( $i = 0; $i < 55; $i++ ) {
			$ids[] = (int) self::factory()->attachment->create( array( 'file' => 'eorb-canola.jpg' ) );
		}

		$service = $this->get( DuplicateService::class );
		$jobs    = $this->get( JobScheduler::class );
		$hashed  = fn(): int => count( array_filter( $this->assets()->find_many( $ids ), static fn( array $row ): bool => null !== $row['sha256'] ) );
		$service->run_batch( array( 'after_id' => $ids[0] - 1 ) );
		$this->assertSame( 50, $hashed(), 'One batch hashes 50.' );
		$next = $jobs->pending( DuplicateService::JOB_BATCH, array(), 'library' );
		$this->assertNotEmpty( $next, 'The batch chains itself.' );
		$jobs->unschedule_matching( DuplicateService::JOB_BATCH, array(), 'library' );
		$service->run_batch( reset( $next )['payload'] );
		$this->assertSame( 55, $hashed() );

		$this->sign_in( 'author' );
		$this->assertSame( 403, $this->call( 'GET', '/duplicates' )->get_status() );
	}

	/**
	 * Usage from every context, rebuilt on save; extractors add IDs; saving only queues.
	 *
	 * @covers TC-LIB-007
	 * @covers TC-LIB-007e
	 * @covers TC-LIB-007f
	 */
	public function test_usage_index(): void {
		$this->sign_in( 'editor' );
		$featured = $this->attachment( 'f.png' );
		$image    = $this->attachment( 'i.png' );
		$gallery  = $this->attachment( 'g.png' );
		$file     = $this->attachment( 'file.pdf' );
		$video    = $this->attachment( 'v.mp4' );
		$cover    = $this->attachment( 'c.png' );
		$classic  = $this->attachment( 'classic.png' );
		$custom   = $this->attachment( 'custom.png' );
		add_filter( 'eorb_asset_usage_extractors', static fn( $list ) => array_merge( $list, array( static fn() => array( $custom => 'custom' ) ) ) ); // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.listFound -- descriptive parameter name.

		$content = '<!-- wp:image {"id":' . $image . '} /--><!-- wp:gallery {"ids":[' . $gallery . ']} /--><!-- wp:file {"id":' . $file . '} /--><!-- wp:video {"id":' . $video . '} /--><!-- wp:cover {"id":' . $cover . '} /--><p><img class="wp-image-' . $classic . '" src="x"></p>';
		$post    = self::factory()->post->create( array( 'post_content' => $content ) );
		set_post_thumbnail( $post, $featured );
		$this->assertNotEmpty( $this->get( JobScheduler::class )->pending( UsageIndexer::JOB_POST, array( 'post_id' => $post ), 'library' ), 'Saving queues the index.' );
		$this->assertSame( array(), $this->get( UsageRepository::class )->for_post( $post ), 'Nothing indexed in the save request.' );

		$this->get( UsageIndexer::class )->run_post( array( 'post_id' => $post ) );
		$uses = $this->get( UsageRepository::class )->for_post( $post );
		$this->assertSame( 'featured', $uses[ $featured ] );
		$this->assertSame( 'block', $uses[ $image ] );
		$this->assertSame( 'gallery', $uses[ $gallery ] );
		$this->assertSame( 'classic', $uses[ $classic ] );
		$this->assertSame( 'custom', $uses[ $custom ] );
		$this->assertCount( 8, $uses );
		$this->assertSame( 1, $this->assets()->find( $image )['usage_count'] );

		wp_update_post(
			array(
				'ID'           => $post,
				'post_content' => '<p>No images</p>',
			)
		);
		$this->get( UsageIndexer::class )->index( $post );
		$this->assertArrayNotHasKey( $image, $this->get( UsageRepository::class )->for_post( $post ) );
		$this->assertSame( 0, $this->assets()->find( $image )['usage_count'] );
	}

	/**
	 * "Used in" lists posts with status; the scan covers existing posts in batches of 100.
	 *
	 * @covers TC-LIB-007b
	 * @covers TC-LIB-007d
	 */
	public function test_used_in_and_scan(): void {
		$this->sign_in( 'editor' );
		$hero  = $this->attachment( 'dashboard-hero.png' );
		$posts = array();
		for ( $i = 0; $i < 105; $i++ ) {
			$posts[] = self::factory()->post->create( array( 'post_content' => '<img class="wp-image-' . $hero . '">' ) );
		}

		$indexer = $this->get( UsageIndexer::class );
		$jobs    = $this->get( JobScheduler::class );
		$indexer->run_scan( array( 'after_id' => 0 ) );
		$this->assertGreaterThanOrEqual( 95, $this->assets()->find( $hero )['usage_count'], 'The first batch indexes up to 100 posts.' );
		$this->assertLessThan( 105, $this->assets()->find( $hero )['usage_count'] );
		for ( $i = 0; $i < 5; $i++ ) {
			$next = $jobs->pending( UsageIndexer::JOB_SCAN, array(), 'library' );
			if ( array() === $next ) {
				break;
			}
			$payload = reset( $next )['payload'];
			$jobs->unschedule_matching( UsageIndexer::JOB_SCAN, array(), 'library' );
			$indexer->run_scan( $payload );
		}
		$this->assertSame( 105, $this->assets()->find( $hero )['usage_count'] );

		$asset = $this->call( 'GET', '/assets/' . $hero )->get_data();
		$this->assertSame( 105, $asset['usage_count'] );
		$this->assertSame( get_post_status( $posts[0] ), $asset['usage'][0]['status'] );
		$this->assertNotEmpty( $asset['usage'][0]['edit_url'] );
	}

	/**
	 * Unused for 12 months; per_page limit; the CSV export; authors are refused.
	 *
	 * @covers TC-LIB-008b
	 * @covers TC-LIB-008c
	 * @covers TC-LIB-008d
	 * @covers TC-LIB-008e
	 */
	public function test_usage_report(): void {
		$user  = $this->sign_in( 'administrator' );
		$a     = $this->attachment( 'a.png' );
		$b     = $this->attachment( 'b.png' );
		$c     = $this->attachment( 'c.png' );
		$brand = $this->folders()->create( 'Brand' );
		$this->folders()->move( array( $a, $c ), $brand['id'] );
		$this->assets()->upsert(
			$a,
			array(
				'usage_count'  => 0,
				'last_used_at' => gmdate( 'Y-m-d H:i:s', strtotime( '-13 months' ) ),
			)
		);
		$this->assets()->upsert(
			$b,
			array(
				'usage_count'  => 1,
				'last_used_at' => gmdate( 'Y-m-d H:i:s', strtotime( '-2 months' ) ),
			)
		);

		$ids = wp_list_pluck( $this->call( 'GET', '/usage-report', array( 'unused_months' => 12 ) )->get_data(), 'attachment_id' );
		$this->assertContains( $a, $ids );
		$this->assertContains( $c, $ids );
		$this->assertNotContains( $b, $ids );

		$this->assertSame( 400, $this->call( 'GET', '/usage-report', array( 'per_page' => 101 ) )->get_status() );

		$response = $this->call(
			'POST',
			'/usage-report/export',
			array(
				'unused_months' => 12,
				'folder'        => $brand['id'],
			)
		);
		$this->assertSame( 202, $response->get_status() );
		$export_id = (int) $response->get_data()['export_id'];
		Plugin_Run::csv( $export_id );
		$export = $this->get( ExportService::class )->find( $export_id );
		$this->assertSame( 'done', $export['status'] );
		$this->assertSame( 2, $export['row_count'] );
		$this->assertTrue( $this->get( ExportService::class )->can_access( $user, $export ) );

		$this->sign_in( 'author' );
		$this->assertSame( 403, $this->call( 'GET', '/usage-report' )->get_status() );
		$this->assertSame( 403, $this->call( 'POST', '/usage-report/export' )->get_status() );
	}
}

/**
 * Runs the CSV export job to the end.
 */
final class Plugin_Run {
 // phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound, PEAR.NamingConventions.ValidClassName.Invalid -- test helper.

	/**
	 * Run `eorb_export_csv` until the export is done.
	 *
	 * @param int $export_id Export.
	 */
	public static function csv( int $export_id ): void {
		$job = \EditorialOrbit\Plugin::instance()->container()->get( ExportCsvJob::class );
		for ( $i = 0; $i < 10; $i++ ) {
			$job->run( array( 'export_id' => $export_id ) );
			$export = \EditorialOrbit\Plugin::instance()->container()->get( ExportService::class )->find( $export_id );
			if ( 'queued' !== $export['status'] ) {
				return;
			}
		}
	}
}
