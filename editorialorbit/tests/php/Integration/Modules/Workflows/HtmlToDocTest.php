<?php
/**
 * Core blocks and classic HTML → editor content (M1-T87, EO-WF-028, EO-WF-031).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Modules\Workflows\Editor\ContentSync;
use EditorialOrbit\Modules\Workflows\Editor\DocSchema;
use EditorialOrbit\Modules\Workflows\Editor\HtmlToDoc;
use WP_UnitTestCase;

/**
 * Round trip with the golden fixtures of M1-T85: every fixture's block markup converts to a valid
 * doc that ContentSync writes back byte for byte. Unknown blocks stay blocks (`wpBlock`, R897);
 * unknown elements of classic HTML become HTML nodes with a warning.
 *
 * @covers TC-WF-031e
 * @covers TC-WF-028b
 * @covers TC-WF-048d
 */
final class HtmlToDocTest extends WP_UnitTestCase {

	public function tear_down(): void {
		remove_all_filters( 'eorb_html_to_doc' );
		parent::tear_down();
	}

	/**
	 * Fixture names.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function fixtures(): array {
		$out = array();
		foreach ( (array) glob( dirname( __DIR__, 4 ) . '/fixtures/content/*.html' ) as $file ) {
			$name         = basename( (string) $file, '.html' );
			$out[ $name ] = array( $name );
		}

		return $out;
	}

	/**
	 * Golden markup → doc → the same markup.
	 *
	 * @dataProvider fixtures
	 * @param string $name Fixture name.
	 */
	public function test_golden_markup_round_trips( string $name ): void {
		$html = (string) file_get_contents( dirname( __DIR__, 4 ) . '/fixtures/content/' . $name . '.html' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local fixture.

		$result = ( new HtmlToDoc() )->convert( $html );
		$doc    = ( new DocSchema() )->validate( $result['doc'] );

		$this->assertSame( $html, ( new ContentSync() )->to_blocks( $doc )['markup'], $name );
	}

	/**
	 * Fixture doc → markup → doc → the same markup again (stable after one pass).
	 *
	 * @dataProvider fixtures
	 * @param string $name Fixture name.
	 */
	public function test_doc_round_trip_is_stable( string $name ): void {
		$sync  = new ContentSync();
		$first = $sync->to_blocks( ContentControllerTest::fixture( $name ) )['markup'];
		$doc   = ( new HtmlToDoc() )->convert( $first )['doc'];

		$this->assertSame( $first, $sync->to_blocks( $doc )['markup'] );
	}

	public function test_core_nodes_come_back_with_their_attributes(): void {
		$doc = ( new HtmlToDoc() )->convert( (string) file_get_contents( dirname( __DIR__, 4 ) . '/fixtures/content/image.html' ) )['doc']; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local fixture.

		$this->assertSame(
			array(
				'src'     => 'https://example.com/wp-content/uploads/cat.jpg',
				'alt'     => 'A cat "sitting"',
				'id'      => 42,
				'caption' => 'Our cat & friend',
			),
			$doc['content'][0]['attrs']
		);

		$list = ( new HtmlToDoc() )->convert( (string) file_get_contents( dirname( __DIR__, 4 ) . '/fixtures/content/list.html' ) )['doc']; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local fixture.
		$this->assertSame( 'bulletList', $list['content'][0]['type'] );
		$this->assertSame( 'bulletList', $list['content'][0]['content'][1]['content'][1]['type'], 'Nested list.' );
		$this->assertSame( array( 'start' => 3 ), $list['content'][2]['attrs'] );
	}

	public function test_classic_html_converts_through_wpautop(): void {
		$html = "First line\nsecond line\n\n<h3>Title</h3>\n\n<ul>\n<li>One</li>\n<li><strong>Two</strong></li>\n</ul>\n\n<blockquote>Quoted</blockquote>\n\n<pre>code &lt;x&gt;</pre>\n\n<hr />\n\n<img src=\"https://example.com/a.jpg\" alt=\"A\" class=\"wp-image-9\" />\n\nAfter <a href=\"https://example.com\">link</a>";

		$result = ( new HtmlToDoc() )->convert( $html, 'import' );
		$doc    = ( new DocSchema() )->validate( $result['doc'] );

		$this->assertSame( array( 'paragraph', 'heading', 'bulletList', 'blockquote', 'codeBlock', 'horizontalRule', 'image', 'paragraph' ), array_column( $doc['content'], 'type' ) );
		$this->assertSame( array( 'text', 'hardBreak', 'text' ), array_column( $doc['content'][0]['content'], 'type' ) );
		$this->assertSame( 'code <x>', $doc['content'][4]['content'][0]['text'] );
		$this->assertSame( 9, $doc['content'][6]['attrs']['id'] );
		$link = array(
			'type'  => 'link',
			'attrs' => array( 'href' => 'https://example.com' ),
		);
		$this->assertSame( array( $link ), $doc['content'][7]['content'][1]['marks'] );
		$this->assertSame( array(), $result['warnings'] );
	}

	/**
	 * Other blocks are kept as themselves (EO-WF-048, R897); an unknown element in classic HTML
	 * is still an HTML node with a warning.
	 */
	public function test_unknown_blocks_are_kept_as_blocks_and_unknown_elements_as_html(): void {
		$columns = "<!-- wp:columns -->\n<div class=\"wp-block-columns\"><!-- wp:column -->\n<div class=\"wp-block-column\"><!-- wp:paragraph -->\n<p>Left</p>\n<!-- /wp:paragraph --></div>\n<!-- /wp:column --></div>\n<!-- /wp:columns -->";
		$html    = $columns . "\n\n<!-- wp:latest-posts {\"postsToShow\":3} /-->\n\n<div class=\"note\">Classic div</div>";

		$result = ( new HtmlToDoc() )->convert( $html );
		$doc    = ( new DocSchema() )->validate( $result['doc'] );

		$this->assertSame( array( 'wpBlock', 'wpBlock', 'htmlBlock' ), array_column( $doc['content'], 'type' ) );
		$this->assertSame(
			array(
				'name' => 'core/columns',
				'raw'  => $columns,
			),
			$doc['content'][0]['attrs']
		);
		$this->assertSame( '<!-- wp:latest-posts {"postsToShow":3} /-->', $doc['content'][1]['attrs']['raw'], 'A dynamic block keeps its markup.' );
		$this->assertStringContainsString( 'Classic div', $doc['content'][2]['attrs']['html'] );
		$this->assertSame( array( 'div' ), array_column( $result['warnings'], 'node' ) );
	}

	/**
	 * An image inside text (a `[caption]` in a paragraph block, a classic image beside text, an
	 * image in a heading) can't be a paragraph's content: the block is kept whole and the classic
	 * paragraph as HTML, so saving writes the image back instead of dropping it (M9 QA).
	 */
	public function test_images_inside_text_are_never_dropped(): void {
		$caption = "<!-- wp:paragraph -->\n<p>[caption id=\"attachment_5\" width=\"300\"]<img src=\"https://example.com/x.jpg\" alt=\"x\" width=\"300\" height=\"200\" /> Caption text[/caption]</p>\n<!-- /wp:paragraph -->";
		$heading = "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\"><img src=\"https://example.com/icon.png\" alt=\"\" /> Section</h2>\n<!-- /wp:heading -->";
		$plain   = "<!-- wp:paragraph -->\n<p>Plain text.</p>\n<!-- /wp:paragraph -->";
		$html    = $caption . "\n\n" . $heading . "\n\n" . $plain;

		$doc = ( new DocSchema() )->validate( ( new HtmlToDoc() )->convert( $html )['doc'] );
		$this->assertSame( array( 'wpBlock', 'wpBlock', 'paragraph' ), array_column( $doc['content'], 'type' ) );
		$this->assertSame( $html, ( new ContentSync() )->to_blocks( $doc )['markup'] );
		$this->assertSame( $html, ( new ContentSync() )->to_blocks( $doc, null, $html )['markup'] );

		$classic = "<p><img class=\"alignleft\" src=\"https://example.com/y.jpg\" alt=\"y\" width=\"100\" height=\"80\" />Text beside the image.</p>\n\nNext paragraph.";
		$result  = ( new HtmlToDoc() )->convert( $classic );
		$doc     = ( new DocSchema() )->validate( $result['doc'] );
		$this->assertSame( array( 'htmlBlock', 'paragraph' ), array_column( $doc['content'], 'type' ) );
		$markup = ( new ContentSync() )->to_blocks( $doc )['markup'];
		$this->assertStringContainsString( '<img class="alignleft" src="https://example.com/y.jpg" alt="y" width="100" height="80">Text beside the image.', $markup );
	}

	public function test_empty_content_is_an_empty_doc_and_the_filter_applies(): void {
		$this->assertSame( DocSchema::empty_doc(), ( new HtmlToDoc() )->convert( "  \n" )['doc'] );

		$seen = array();
		add_filter(
			'eorb_html_to_doc',
			static function ( array $doc, string $html, string $context ) use ( &$seen ): array {
				$seen             = array( $html, $context );
				$doc['content'][] = array( 'type' => 'horizontalRule' );
				return $doc;
			},
			10,
			3
		);

		$doc = ( new HtmlToDoc() )->convert( '<p>Hi</p>', 'import' )['doc'];

		$this->assertSame( array( '<p>Hi</p>', 'import' ), $seen );
		$this->assertSame( 'horizontalRule', $doc['content'][1]['type'] );
	}
}
