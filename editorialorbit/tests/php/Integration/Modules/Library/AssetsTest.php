<?php
/**
 * Asset labels, rights, expiry and archive (EO-LIB-003, EO-LIB-005, EO-LIB-009).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Library;

use EditorialOrbit\Core\Labels\LabelType;
use EditorialOrbit\Core\Labels\LabelTypeRegistry;
use EditorialOrbit\Modules\Library\Folders\MediaModalFilters;
use EditorialOrbit\Modules\Library\Jobs\ExpiryCheckJob;
use EditorialOrbit\Modules\Library\Usage\UsageIndexer;
use WP_Query;

/**
 * `GET|PATCH /assets/{id}`, archive and the expiry job.
 */
final class AssetsTest extends LibraryTestCase {

	/**
	 * Start without label taxonomies left registered by earlier tests whose label type rows
	 * rolled back (a leftover makes the same slug look taken).
	 */
	public function set_up(): void {
		parent::set_up();
		self::unregister_label_taxonomies();
	}

	/**
	 * Leave no label taxonomy behind for later tests.
	 */
	public function tear_down(): void {
		self::unregister_label_taxonomies();
		parent::tear_down();
	}

	/**
	 * Unregister every label type taxonomy.
	 */
	private static function unregister_label_taxonomies(): void {
		foreach ( get_taxonomies() as $taxonomy ) {
			if ( str_starts_with( (string) $taxonomy, LabelType::TAXONOMY_PREFIX ) ) {
				unregister_taxonomy( (string) $taxonomy );
			}
		}
	}

	/**
	 * A label type for attachments.
	 *
	 * @param string             $slug     Slug.
	 * @param array<int, string> $types    Object types.
	 * @param bool               $required Required at upload.
	 */
	private function label_type( string $slug, array $types, bool $required = false ): LabelType {
		$type = $this->get( LabelTypeRegistry::class )->create(
			array(
				'name'               => ucfirst( str_replace( '_', ' ', $slug ) ),
				'slug'               => $slug,
				'object_types'       => $types,
				'required_at_upload' => $required,
			)
		);
		wp_insert_term( 'Product', $type->taxonomy );
		wp_insert_term( 'Awareness', $type->taxonomy );

		return $type;
	}

	/**
	 * Setting labels on a file, and only types enabled for files.
	 *
	 * @covers TC-LIB-003
	 * @covers TC-LIB-003d
	 */
	public function test_labels_on_assets(): void {
		$this->sign_in( 'editor' );
		$pillar  = $this->label_type( 'content_pillar', array( 'post', 'attachment' ) );
		$posts   = $this->label_type( 'post_only', array( 'post' ) );
		$file    = $this->attachment();
		$product = get_term_by( 'name', 'Product', $pillar->taxonomy );

		$response = $this->call( 'PATCH', '/assets/' . $file, array( 'labels' => array( $pillar->taxonomy => array( $product->term_id ) ) ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$types = wp_list_pluck( $response->get_data()['labels'], 'taxonomy' );
		$this->assertContains( $pillar->taxonomy, $types );
		$this->assertNotContains( $posts->taxonomy, $types, 'Types not enabled for files are not shown.' );

		$refused = $this->call( 'PATCH', '/assets/' . $file, array( 'labels' => array( $posts->taxonomy => array( 1 ) ) ) );
		$this->assertSame( 400, $refused->get_status() );
	}

	/**
	 * Filtering media by a label.
	 *
	 * @covers TC-LIB-003b
	 */
	public function test_filter_by_label(): void {
		$this->sign_in( 'editor' );
		$pillar    = $this->label_type( 'pillar_b', array( 'attachment' ) );
		$product   = get_term_by( 'name', 'Product', $pillar->taxonomy );
		$awareness = get_term_by( 'name', 'Awareness', $pillar->taxonomy );
		$a         = $this->attachment( 'a.png' );
		$b         = $this->attachment( 'b.png' );
		wp_set_object_terms( $a, array( $product->term_id ), $pillar->taxonomy );
		wp_set_object_terms( $b, array( $awareness->term_id ), $pillar->taxonomy );

		$args = $this->get( MediaModalFilters::class )->apply(
			array(
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'fields'      => 'ids',
			),
			array( 'eorb_label' => $pillar->taxonomy . ':' . $product->term_id )
		);
		$this->assertSame( array( $a ), array_map( 'intval', ( new WP_Query( $args ) )->posts ) );
	}

	/**
	 * A required-at-upload label missing flags the file; setting it clears the flag.
	 *
	 * @covers TC-LIB-003c
	 */
	public function test_missing_labels_flag(): void {
		$this->sign_in( 'editor' );
		$stage = $this->label_type( 'journey_stage', array( 'attachment' ), true );
		$file  = $this->attachment();

		$asset = $this->call( 'GET', '/assets/' . $file )->get_data();
		$this->assertTrue( $asset['missing_labels'] );

		wp_set_object_terms( $file, array( (int) get_term_by( 'name', 'Product', $stage->taxonomy )->term_id ), $stage->taxonomy );
		$this->assertFalse( $this->call( 'GET', '/assets/' . $file )->get_data()['missing_labels'] );
	}

	/**
	 * Rights are saved; the options are exactly the five types.
	 *
	 * @covers TC-LIB-005
	 * @covers TC-LIB-005b
	 */
	public function test_rights_save_and_validate(): void {
		$this->sign_in( 'editor' );
		$file = $this->attachment();

		$response = $this->call(
			'PATCH',
			'/assets/' . $file,
			array(
				'rights_type'   => 'licensed',
				'credit'        => 'Unsplash / J. Doe',
				'source_url'    => 'https://unsplash.com/photos/abc',
				'license_notes' => 'Web only',
				'expires_on'    => '2026-11-30',
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$rights = $response->get_data()['rights'];
		$this->assertSame( 'licensed', $rights['type'] );
		$this->assertSame( 'Unsplash / J. Doe', $rights['credit'] );
		$this->assertSame( '2026-11-30', $rights['expires_on'] );

		foreach ( array( array( 'rights_type' => 'stolen' ), array( 'source_url' => 'notaurl' ) ) as $bad ) {
			$this->assertSame( 400, $this->call( 'PATCH', '/assets/' . $file, $bad )->get_status() );
		}
	}

	/**
	 * Authors can't set rights.
	 *
	 * @covers TC-LIB-005i
	 */
	public function test_author_cannot_set_rights(): void {
		$author = $this->sign_in( 'author' );
		$file   = (int) self::factory()->attachment->create(
			array(
				'post_title'     => 'mine.png',
				'post_mime_type' => 'image/png',
				'post_author'    => $author,
			)
		);

		$this->assertSame( 403, $this->call( 'PATCH', '/assets/' . $file, array( 'rights_type' => 'owned' ) )->get_status() );
		$this->assertFalse( $this->call( 'GET', '/assets/' . $file )->get_data()['can']['manage'] );
	}

	/**
	 * The expiry check notifies once about files expiring within 14 days, with their posts.
	 *
	 * @covers TC-LIB-005c
	 * @covers TC-LIB-005d
	 */
	public function test_expiry_check(): void {
		$this->sign_in( 'editor' );
		$soon  = $this->attachment( 'soon.png' );
		$later = $this->attachment( 'later.png' );
		$this->assets()->upsert( $soon, array( 'expires_on' => current_datetime()->modify( '+10 days' )->format( 'Y-m-d' ) ) );
		$this->assets()->upsert( $later, array( 'expires_on' => current_datetime()->modify( '+15 days' )->format( 'Y-m-d' ) ) );
		foreach ( array( 'Introducing Lumen 3.0', '5 ways to cut reporting time' ) as $title ) {
			$post = self::factory()->post->create( array( 'post_title' => $title ) );
			set_post_thumbnail( $post, $soon );
			$this->get( UsageIndexer::class )->index( $post );
		}

		$fired = array();
		add_action(
			'eorb_asset_expiring',
			static function ( $id, $date, $posts ) use ( &$fired ): void {
				$fired[ $id ] = $posts;
			},
			10,
			3
		);

		$job = $this->get( ExpiryCheckJob::class );
		$this->assertSame( 1, $job->run() );
		$this->assertCount( 2, $fired[ $soon ] );
		$this->assertArrayNotHasKey( $later, $fired );
		$this->assertNotNull( $this->assets()->find( $soon )['expiry_notified_at'] );
		$this->assertSame( 0, $job->run(), 'A second run sends nothing new.' );
	}

	/**
	 * Archive hides files from media queries; restore brings them back. Authors can't.
	 *
	 * @covers TC-LIB-009
	 * @covers TC-LIB-009b
	 * @covers TC-LIB-009d
	 */
	public function test_archive_and_restore(): void {
		$file  = $this->attachment( 'old.png' );
		$query = function ( string $status = '' ) use ( $file ): bool {
			$args = $this->get( MediaModalFilters::class )->apply(
				array(
					'post_type'      => 'attachment',
					'post_status'    => 'inherit',
					'fields'         => 'ids',
					'posts_per_page' => -1,
				),
				'' === $status ? array() : array( 'eorb_status' => $status )
			);
			return in_array( $file, array_map( 'intval', ( new WP_Query( $args ) )->posts ), true );
		};

		$this->sign_in( 'author' );
		$this->assertSame( 403, $this->call( 'POST', '/assets/archive', array( 'ids' => array( $file ) ) )->get_status() );
		$this->assertSame( 403, $this->call( 'POST', '/assets/restore', array( 'ids' => array( $file ) ) )->get_status() );

		$this->sign_in( 'editor' );
		$this->assertSame( array( 'archived' => 1 ), $this->call( 'POST', '/assets/archive', array( 'ids' => array( $file ) ) )->get_data() );
		$this->assertFalse( $query() );
		$this->assertTrue( $query( 'archived' ) );
		$this->assertNotEmpty( wp_get_attachment_url( $file ), 'Where it is used, it keeps working (LIB rule 6).' );

		$this->assertSame( array( 'restored' => 1 ), $this->call( 'POST', '/assets/restore', array( 'ids' => array( $file ) ) )->get_data() );
		$this->assertTrue( $query() );
	}

	/**
	 * The Expired filter.
	 *
	 * @covers TC-LIB-005g
	 * @covers TC-LIB-005h
	 */
	public function test_expired_filter(): void {
		$expired = $this->attachment( 'expired.png' );
		$fine    = $this->attachment( 'fine.png' );
		$this->assets()->upsert( $expired, array( 'expires_on' => '2020-01-01' ) );
		$this->assets()->upsert( $fine, array( 'expires_on' => '2099-01-01' ) );

		$args = $this->get( MediaModalFilters::class )->apply(
			array(
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'fields'      => 'ids',
			),
			array( 'eorb_status' => 'expired' )
		);
		$this->assertSame( array( $expired ), array_map( 'intval', ( new WP_Query( $args ) )->posts ) );
		$this->assertStringContainsString( 'expired.png', (string) wp_get_attachment_url( $expired ), 'The front end still serves it.' );
	}
}
