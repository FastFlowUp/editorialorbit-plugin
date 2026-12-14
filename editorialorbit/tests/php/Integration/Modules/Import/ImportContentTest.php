<?php
/**
 * Article HTML → editor content, SEO and damaged files (M2-T13, M2-T22, M2-T23;
 * EO-IMP-007, EO-IMP-010, EO-IMP-011).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Import;

use EditorialOrbit\Modules\Import\ImportRun;

/**
 * Variants of `valid.zip` with a rich article, unknown markup, SEO cases and a damaged file.
 */
final class ImportContentTest extends ImportTestCase {

	/**
	 * The article of TC-IMP-011: every node the editor knows, with a CMP image URL.
	 */
	private const ARTICLE = '<p>Intro with <strong>bold</strong> and <a href="https://lumen.com/a">a link</a>.</p>'
		. '<h2>Why it matters</h2><h3>Details</h3>'
		. '<ul><li>One</li><li>Two</li></ul><ol><li>First</li><li>Second</li></ol>'
		. '<p><img src="https://cmp-assets.welcomesoftware.com/files/as01.png" alt="Logo"></p>'
		. '<blockquote><p>Quoted words.</p></blockquote>'
		. '<table><thead><tr><th>Plan</th><th>Price</th></tr></thead><tbody><tr><td>Basic</td><td>$9</td></tr></tbody></table>'
		. '<p><iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ" width="560" height="315"></iframe></p>'
		. '<hr>';

	/**
	 * A bundle with task t01's content (and anything else) changed.
	 *
	 * @param callable $change `fn(array $task): array` for t01.
	 */
	private function bundle_with( callable $change ): string {
		$dir = $this->unzip_fixture( 'valid.zip' );
		self::rewrite(
			$dir,
			'tasks.json',
			static function ( array $data ) use ( $change ): array {
				$data['records'][0] = $change( $data['records'][0] );
				return $data;
			}
		);
		self::zip_dir( $dir, $dir . '.zip' );

		return $dir . '.zip';
	}

	/**
	 * The linked post's content of a source task.
	 *
	 * @param string $source_id Task source ID.
	 */
	private function post_content( string $source_id ): string {
		$task = $this->task( (int) $this->local( 'tasks', $source_id ) );

		return (string) get_post_field( 'post_content', (int) $task->post_id );
	}

	/**
	 * Article becomes editor nodes and core blocks.
	 *
	 * @covers TC-IMP-011
	 * @covers TC-IMP-011c
	 */
	public function test_article_becomes_editor_nodes_and_core_blocks(): void {
		$zip = $this->bundle_with(
			static function ( array $task ): array {
				$task['content']['html'] = self::ARTICLE;
				return $task;
			}
		);
		if ( is_multisite() ) {
			// The golden file is unfiltered output; on a network only super admins skip kses.
			grant_super_admin( get_current_user_id() );
			kses_init(); // Drops the kses filters now that the user may post unfiltered HTML.
		}
		$run = $this->import( $zip );
		$this->assertSame( ImportRun::DONE, $run->status, (string) $run->error );

		global $wpdb;
		$task_id = (int) $this->local( 'tasks', 't01' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$doc   = json_decode( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT doc FROM %i WHERE task_id = %d', $wpdb->prefix . 'eorb_contents', $task_id ) ), true );
		$types = array_column( $doc['content'], 'type' );
		$this->assertSame( array( 'paragraph', 'heading', 'heading', 'bulletList', 'orderedList', 'image', 'blockquote', 'table', 'embed', 'horizontalRule' ), $types );

		$content  = $this->post_content( 't01' );
		$expected = array( 'wp:paragraph', 'wp:heading', 'wp:list', 'wp:image', 'wp:quote', 'wp:table', 'wp:embed', 'wp:separator' );
		foreach ( $expected as $block ) {
			$this->assertStringContainsString( '<!-- ' . $block, $content );
		}
		$this->assertStringNotContainsString( 'welcomesoftware.com', $content );
		$this->assertStringNotContainsString( 'welcomesoftware.com', (string) wp_json_encode( $doc ) );

		$url    = (string) wp_get_attachment_url( (int) $this->local( 'assets', 'as01' ) );
		$golden = (string) file_get_contents( dirname( __DIR__, 4 ) . '/fixtures/editor/cmp-article.blocks.html' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- golden fixture.
		$id     = (string) $this->local( 'assets', 'as01' );
		$this->assertSame( trim( str_replace( array( '{{image_url}}', '{{image_id}}' ), array( $url, $id ), $golden ) ), trim( $content ) );
	}

	/**
	 * Unknown markup is kept as html and reported.
	 *
	 * @covers TC-IMP-011b
	 */
	public function test_unknown_markup_is_kept_as_html_and_reported(): void {
		$zip = $this->bundle_with(
			static function ( array $task ): array {
				$task['content']['html'] = '<p>Before</p><form action="/x"><input name="q"></form><div class="cta">Buy now</div>';
				return $task;
			}
		);
		$run = $this->import( $zip );

		$content = $this->post_content( 't01' );
		$this->assertSame( 2, substr_count( $content, '<!-- wp:html -->' ) );
		$kept = array_values( array_filter( $this->report( $run )['kept_as_html'], static fn( array $row ): bool => 't01' === $row['source_id'] ) );
		$this->assertNotEmpty( $kept );
		$this->assertSame( array( 'form', 'div' ), $kept[0]['nodes'] );
		$this->assertStringStartsWith( 'TSK-', $kept[0]['ref'] );
	}

	/**
	 * Seo from the bundle wins and existing meta fills the gap.
	 *
	 * @covers TC-IMP-010e
	 */
	public function test_seo_from_the_bundle_wins_and_existing_meta_fills_the_gap(): void {
		$master = self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_title'  => 'Old launch post',
			)
		);
		update_post_meta( $master, '_yoast_wpseo_title', 'Yoast title from the post' );
		update_post_meta( $master, '_yoast_wpseo_metadesc', 'Yoast description' );
		$other = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		update_post_meta( $other, 'rank_math_title', 'Rank Math title' );

		$home = home_url( '/' );
		$dir  = $this->unzip_fixture( 'valid.zip' );
		self::rewrite(
			$dir,
			'tasks.json',
			static function ( array $data ) use ( $home, $master, $other ): array {
				$data['records'][0]['seo']          = null;
				$data['records'][0]['destinations'] = array(
					array(
						'site_url'       => $home,
						'remote_post_id' => $master,
						'status'         => 'published',
						'seo'            => null,
					),
				);
				$data['records'][1]['destinations'] = array(
					array(
						'site_url'       => $home,
						'remote_post_id' => $other,
						'status'         => 'draft',
						'seo'            => null,
					),
				);
				$data['records'][1]['seo']          = array(
					'title'       => 'Bundle title',
					'description' => 'Bundle description',
				);
				return $data;
			}
		);
		self::zip_dir( $dir, $dir . '.zip' );
		$run = $this->import( $dir . '.zip' );
		$this->assertSame( ImportRun::DONE, $run->status, (string) $run->error );

		global $wpdb;
		$first = $this->task( (int) $this->local( 'tasks', 't01' ) );
		$this->assertSame( $master, $first->post_id, 'The master destination\'s post on this site (and its task) is used, not copied.' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$seo = json_decode( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT seo FROM %i WHERE task_id = %d', $wpdb->prefix . 'eorb_contents', $first->id ) ), true );
		$this->assertSame( 'Yoast title from the post', $seo['title'] );
		$this->assertSame( 'Yoast description', $seo['description'] );

		$second = $this->task( (int) $this->local( 'tasks', 't02' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$seo = json_decode( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT seo FROM %i WHERE task_id = %d', $wpdb->prefix . 'eorb_contents', $second->id ) ), true );
		$this->assertSame( 'Bundle title', $seo['title'] );
	}

	/**
	 * Damaged file fails alone.
	 *
	 * @covers TC-IMP-007c
	 */
	public function test_damaged_file_fails_alone(): void {
		$dir   = $this->unzip_fixture( 'valid.zip' );
		$asset = json_decode( (string) file_get_contents( $dir . '/assets.json' ), true )['records'][0]; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test fixture.
		file_put_contents( $dir . '/' . $asset['file']['path'], 'not the same bytes' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
		self::zip_dir( $dir, $dir . '.zip' );

		$run    = $this->import( $dir . '.zip' );
		$report = $this->report( $run );
		$this->assertSame( ImportRun::DONE, $run->status );
		$this->assertSame( 1, $report['totals']['assets']['failed'] );
		$this->assertSame( 14, $report['totals']['assets']['created'] );
		$failure = array_values( array_filter( $report['failures'], static fn( array $row ): bool => 'assets' === $row['entity'] ) )[0];
		$this->assertSame( $asset['source_id'], $failure['source_id'] );
		$this->assertSame( 'checksum mismatch', $failure['reason'] );
		$this->assertNull( $this->local( 'assets', $asset['source_id'] ) );
		$this->assertSame( 1, $report['assets']['checksum_failed'] );
	}
}
