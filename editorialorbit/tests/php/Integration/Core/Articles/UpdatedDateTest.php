<?php
/**
 * The "Updated" date: stamping, threshold, output and structured data (EO-CORE-024).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- the tests fire WordPress's, Yoast SEO's and Rank Math's own hooks.

namespace EditorialOrbit\Tests\Integration\Core\Articles;

use EditorialOrbit\Core\Articles\ArticlesEditor;
use EditorialOrbit\Core\Articles\UpdatedDate;
use EditorialOrbit\Core\Articles\UpdatedDateSchema;
use WP_Post;
use WP_REST_Request;

/**
 * Against real WordPress.
 */
final class UpdatedDateTest extends ArticlesTestCase {

	/**
	 * The service.
	 */
	private function updated(): UpdatedDate {
		return $this->container()->get( UpdatedDate::class );
	}

	/**
	 * Save a post through `wp/v2` as the current user.
	 *
	 * @param int                  $post_id Post.
	 * @param array<string, mixed> $body    Body.
	 */
	private function save_rest( int $post_id, array $body ): int {
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );

		return rest_get_server()->dispatch( $request )->get_status();
	}

	/**
	 * Store a stamp `$hours` after publishing.
	 *
	 * @param int $post_id Post.
	 * @param int $hours   Hours after the publish date.
	 */
	private function stamp_after( int $post_id, int $hours ): void {
		$post = get_post( $post_id );
		$this->assertInstanceOf( WP_Post::class, $post );
		update_post_meta( $post_id, UpdatedDate::META, gmdate( 'Y-m-d H:i:s', (int) strtotime( $post->post_date_gmt . ' UTC' ) + $hours * HOUR_IN_SECONDS ) );
	}

	/**
	 * Only a meaningful update stamps: `eorb_meaningful_update: true` with a block editor save,
	 * or the classic checkbox with its nonce. Ordinary saves (typo fixes) never do.
	 *
	 * @covers TC-CORE-024a
	 */
	public function test_only_a_meaningful_update_stamps_the_date(): void {
		$this->as_role( 'editor' );
		$post = $this->post_days_ago( 10 );

		$this->assertSame( 200, $this->save_rest( $post, array( 'content' => 'Typo fixed.' ) ) );
		$this->assertNull( $this->updated()->stamped( $post ) );

		$this->assertSame(
			200,
			$this->save_rest(
				$post,
				array(
					'content'                     => 'A new section.',
					ArticlesEditor::FIELD_MEANING => true,
				)
			)
		);
		$stamp = $this->updated()->stamped( $post );
		$this->assertNotNull( $stamp );
		$this->assertEqualsWithDelta( time(), (int) strtotime( $stamp . ' UTC' ), 5 );

		// The field always reads false, so the editor's switch turns itself off after saving.
		$request = new WP_REST_Request( 'GET', '/wp/v2/posts/' . $post );
		$request->set_param( 'context', 'edit' );
		$data = rest_get_server()->dispatch( $request )->get_data();
		$this->assertFalse( $data[ ArticlesEditor::FIELD_MEANING ] );
		$this->assertSame( gmdate( 'c', (int) strtotime( $stamp . ' UTC' ) ), $data[ ArticlesEditor::FIELD_UPDATED ] );

		// Classic editor: the checkbox needs its nonce.
		delete_post_meta( $post, UpdatedDate::META );
		$_POST['eorb_meaningful_update'] = '1';
		wp_update_post(
			array(
				'ID'           => $post,
				'post_content' => 'Without nonce.',
			)
		);
		$this->assertNull( $this->updated()->stamped( $post ) );

		$_POST['eorb_meaningful_update_nonce'] = wp_create_nonce( 'eorb_meaningful_update' );
		wp_update_post(
			array(
				'ID'           => $post,
				'post_content' => 'With nonce.',
			)
		);
		$this->assertNotNull( $this->updated()->stamped( $post ) );
		unset( $_POST['eorb_meaningful_update'], $_POST['eorb_meaningful_update_nonce'] );

		// A draft is never stamped.
		$draft = $this->post( array( 'post_status' => 'draft' ) );
		$this->assertNull( $this->updated()->stamp( $draft ) );
	}

	/**
	 * Readers see the date only when it is later than publishing by the threshold, on public
	 * posts.
	 *
	 * @covers TC-CORE-024b
	 */
	public function test_shown_only_past_the_threshold(): void {
		$post = $this->post_days_ago( 10 );
		$this->set_settings( array( 'updated_threshold_hours' => 24 ) );

		$this->assertNull( $this->updated()->shown( get_post( $post ) ) );
		$this->assertSame( '', eorb_get_updated_date( '', $post ) );

		$this->stamp_after( $post, 2 );
		$this->assertNull( $this->updated()->shown( get_post( $post ) ) );

		$this->set_settings( array( 'updated_threshold_hours' => 1 ) );
		$this->assertNotNull( $this->updated()->shown( get_post( $post ) ) );
		$this->assertNotSame( '', eorb_get_updated_date( 'Y-m-d', $post ) );

		$this->set_settings( array( 'updated_threshold_hours' => 24 ) );
		$this->stamp_after( $post, 30 );
		$this->assertNotNull( $this->updated()->shown( get_post( $post ) ) );

		// Not public: nothing.
		wp_update_post(
			array(
				'ID'          => $post,
				'post_status' => 'private',
			)
		);
		$this->assertNull( $this->updated()->shown( get_post( $post ) ) );
	}

	/**
	 * "Updated {date}" before the text when on, the block and the template tag; once only.
	 *
	 * @covers TC-CORE-024c
	 */
	public function test_output_before_the_text_block_and_template_tag(): void {
		$post = $this->post_days_ago( 10, array( 'post_content' => 'Body.' ) );
		$this->stamp_after( $post, 48 );

		$this->assertStringNotContainsString( 'eorb-updated-date', $this->content_of( $post ) );

		$this->set_settings( array( 'updated_auto' => true ) );
		$content = $this->content_of( $post );
		$this->assertMatchesRegularExpression( '#^<p class="eorb-updated-date"><time datetime="\d{4}-\d{2}-\d{2}T[^"]+">Updated [^<]+</time></p>#', $content );

		// With the block in the text, the automatic one steps aside.
		$with_block = $this->post_days_ago( 10, array( 'post_content' => '<!-- wp:editorialorbit/updated-date /--><p>Body.</p>' ) );
		$this->stamp_after( $with_block, 48 );
		$content = $this->content_of( $with_block );
		$this->assertSame( 1, substr_count( $content, 'Updated ' ) );
		$this->assertStringContainsString( 'wp-block-editorialorbit-updated-date', $content );

		// Template tag.
		ob_start();
		eorb_the_updated_date( 'Y-m-d', $post );
		$this->assertStringContainsString( '<time datetime=', (string) ob_get_clean() );
	}

	/**
	 * `dateModified` through Yoast SEO and Rank Math filters, or our own small JSON-LD.
	 *
	 * @covers TC-CORE-024d
	 */
	public function test_date_modified_in_structured_data(): void {
		$post = $this->post_days_ago( 10 );
		$this->go_to( get_permalink( $post ) );
		$schema = $this->container()->get( UpdatedDateSchema::class );

		// No shown update: SEO plugins' data is left alone.
		$this->assertSame( array( 'dateModified' => 'theirs' ), $schema->yoast_piece( array( 'dateModified' => 'theirs' ) ) );

		$this->stamp_after( $post, 48 );
		$iso = gmdate( 'c', (int) strtotime( (string) $this->updated()->stamped( $post ) . ' UTC' ) );

		$this->assertSame( $iso, apply_filters( 'wpseo_schema_article', array( 'dateModified' => 'theirs' ) )['dateModified'] );
		$this->assertSame( $iso, apply_filters( 'wpseo_schema_webpage', array() )['dateModified'] );

		$rank = apply_filters(
			'rank_math/json_ld',
			array(
				'richSnippet' => array(
					'@type'        => 'BlogPosting',
					'dateModified' => 'theirs',
				),
				'publisher'   => array( '@type' => 'Organization' ),
			)
		);
		$this->assertSame( $iso, $rank['richSnippet']['dateModified'] );
		$this->assertArrayNotHasKey( 'dateModified', $rank['publisher'] );

		ob_start();
		$schema->fallback();
		$json = (string) ob_get_clean();
		$this->assertStringContainsString( '"dateModified":"' . $iso . '"', $json );
		$this->assertStringContainsString( 'application/ld+json', $json );

		// Off in Settings: nothing.
		$this->set_settings( array( 'updated_schema' => false ) );
		$this->assertSame( array(), $schema->yoast_piece( array() ) );
		ob_start();
		$schema->fallback();
		$this->assertSame( '', ob_get_clean() );
	}

	/**
	 * All in One SEO's `@graph` gets the date; with any SEO plugin that prints structured data
	 * our own JSON-LD stays off, so a page never has two article entities (R941).
	 *
	 * @covers TC-CORE-024d
	 */
	public function test_other_seo_plugins_get_the_date_and_no_second_article(): void {
		$post = $this->post_days_ago( 10 );
		$this->go_to( get_permalink( $post ) );
		$this->stamp_after( $post, 48 );
		$iso = gmdate( 'c', (int) strtotime( (string) $this->updated()->stamped( $post ) . ' UTC' ) );

		$graph = apply_filters(
			'aioseo_schema_output',
			array(
				array(
					'@type'        => 'BlogPosting',
					'dateModified' => 'theirs',
				),
				array( '@type' => 'Organization' ),
			)
		);
		$this->assertSame( $iso, $graph[0]['dateModified'] );
		$this->assertArrayNotHasKey( 'dateModified', $graph[1] );

		$this->assertArrayHasKey( 'AIOSEO_VERSION', UpdatedDateSchema::SCHEMA_PLUGINS );
		$this->assertArrayHasKey( 'SEOPRESS_VERSION', UpdatedDateSchema::SCHEMA_PLUGINS );
		$this->assertArrayHasKey( 'THE_SEO_FRAMEWORK_VERSION', UpdatedDateSchema::SCHEMA_PLUGINS );

		$with_plugin = new class( $this->settings(), $this->updated() ) extends UpdatedDateSchema {
			/**
			 * As if All in One SEO were active.
			 */
			protected function schema_plugin(): ?string {
				return 'All in One SEO';
			}
		};
		ob_start();
		$with_plugin->fallback();
		$this->assertSame( '', ob_get_clean() );

		// Rank Math prints nothing until it's set up (R741): until then the JSON-LD is ours.
		$rank_math = new class( $this->settings(), $this->updated() ) extends UpdatedDateSchema {
			/**
			 * As if Rank Math were active.
			 */
			protected function rank_math_active(): bool {
				return true;
			}
		};
		add_filter( 'eorb_seo_rank_math_ready', '__return_false' );
		ob_start();
		$rank_math->fallback();
		$this->assertStringContainsString( '"dateModified":"' . $iso . '"', (string) ob_get_clean() );
		add_filter( 'eorb_seo_rank_math_ready', '__return_true', 11 );
		ob_start();
		$rank_math->fallback();
		$this->assertSame( '', ob_get_clean() );
	}

	/**
	 * `the_content` for a post's single view.
	 *
	 * @param int $post_id Post.
	 */
	private function content_of( int $post_id ): string {
		$this->go_to( get_permalink( $post_id ) );
		the_post();
		$this->settings()->forget();

		return (string) apply_filters( 'the_content', get_post_field( 'post_content', $post_id ) );
	}
}
