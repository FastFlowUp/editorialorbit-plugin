<?php
/**
 * Editor content → core blocks (M1-T85, EO-WF-028).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\Workflows\Editor;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use EditorialOrbit\Modules\Workflows\Editor\ContentSync;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * Golden fixtures in tests/fixtures/content: each `*.json` doc converts to its `*.html`.
 *
 * @covers TC-WF-028
 * @covers TC-WF-028b
 * @covers TC-WF-048i
 * @covers TC-WF-048j
 */
final class ContentSyncTest extends TestCase {

	protected function set_up(): void {
		parent::set_up();
		Functions\stubTranslationFunctions();
		// The WordPress filters a `wpAttrs` goes through (R947); the integration suite runs the real ones.
		Functions\when( 'filter_block_kses_value' )->returnArg( 1 );
		Functions\when( 'safecss_filter_attr' )->returnArg( 1 );
	}

	/**
	 * The fixture pairs.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function fixtures(): array {
		$out = array();
		foreach ( (array) glob( self::dir() . '*.json' ) as $file ) {
			$name         = basename( (string) $file, '.json' );
			$out[ $name ] = array( $name );
		}

		return $out;
	}

	/**
	 * The fixture pairs this suite can check without WordPress: a `wpBlock` node's markup is
	 * written as it is only after WordPress's block parser confirms it is exactly one block
	 * (R897, security review F5), and the unit suite has no parser, so those fixtures are
	 * checked by the integration suite (HtmlToDocTest::test_golden_markup_round_trips).
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function fixtures_without_wordpress(): array {
		return array_filter(
			self::fixtures(),
			static fn( array $args ): bool => ! str_contains( (string) file_get_contents( self::dir() . $args[0] . '.json' ), '"wpBlock"' ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local fixture.
		);
	}

	/**
	 * Every node type converts to the expected core block markup, byte for byte.
	 *
	 * @dataProvider fixtures_without_wordpress
	 * @param string $name Fixture name.
	 */
	public function test_fixture_converts_to_its_golden_markup( string $name ): void {
		$result = ( new ContentSync() )->to_blocks( self::doc( $name ) );

		$this->assertSame( (string) file_get_contents( self::dir() . $name . '.html' ), $result['markup'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local fixture.
	}

	/**
	 * Converting the same content twice gives the same bytes (no new revision, TC-WF-028c).
	 *
	 * @dataProvider fixtures
	 * @param string $name Fixture name.
	 */
	public function test_conversion_is_deterministic( string $name ): void {
		$sync = new ContentSync();

		$this->assertSame( $sync->to_blocks( self::doc( $name ) )['markup'], $sync->to_blocks( self::doc( $name ) )['markup'] );
	}

	public function test_every_core_block_is_produced(): void {
		$markup = '';
		foreach ( array_keys( self::fixtures() ) as $name ) {
			$markup .= ( new ContentSync() )->to_blocks( self::doc( $name ) )['markup'];
		}

		foreach ( array( 'paragraph', 'heading', 'list', 'list-item', 'image', 'quote', 'table', 'embed', 'separator', 'code', 'html' ) as $block ) {
			$this->assertStringContainsString( '<!-- wp:' . $block, $markup, $block );
		}
	}

	public function test_custom_node_becomes_html_block_with_a_warning_and_no_failure(): void {
		Actions\expectDone( 'eorb_content_sync_failed' )->never();

		$result = ( new ContentSync() )->to_blocks( self::doc( 'custom-node' ) );

		$this->assertSame( array( 'callout', 'mention' ), array_column( $result['warnings'], 'node' ) );
		$this->assertStringContainsString( "<!-- wp:html -->\n<div>Inside a callout</div>\n<!-- /wp:html -->", $result['markup'] );
	}

	public function test_node_filter_can_convert_a_custom_node(): void {
		Filters\expectApplied( 'eorb_content_node_to_block' )
			->atLeast()->once()
			->andReturnUsing(
				static fn( $markup, array $node ) => 'callout' === $node['type'] ? "<!-- wp:group -->\n<div class=\"wp-block-group\">Callout</div>\n<!-- /wp:group -->" : $markup
			);

		$result = ( new ContentSync() )->to_blocks( self::doc( 'custom-node' ) );

		$this->assertStringContainsString( '<!-- wp:group -->', $result['markup'] );
		$this->assertSame( array( 'mention' ), array_column( $result['warnings'], 'node' ) );
	}

	public function test_comment_ai_and_suggestion_marks_never_reach_the_post(): void {
		$markup = ( new ContentSync() )->to_blocks( self::doc( 'editor-marks' ) )['markup'];

		$this->assertStringNotContainsString( 'c_1', $markup );
		$this->assertStringNotContainsString( 'inserted', $markup, 'Pending insertions are not content yet.' );
		$this->assertStringContainsString( 'deleted', $markup, 'Pending deletions are still content.' );
		$this->assertStringContainsString( 'AI words', $markup );
	}

	public function test_unsafe_link_is_dropped(): void {
		$markup = ( new ContentSync() )->to_blocks( self::doc( 'paragraph' ) )['markup'];

		$this->assertStringNotContainsString( 'javascript:', $markup );
		$this->assertStringContainsString( '<p>Unsafe link</p>', $markup );
	}

	public function test_to_blocks_filter_runs_last(): void {
		Filters\expectApplied( 'eorb_content_to_blocks' )->once()->andReturn( 'filtered' );

		$this->assertSame( 'filtered', ( new ContentSync() )->to_blocks( self::doc( 'heading' ) )['markup'] );
	}

	/**
	 * R947: a heading's level comes from the node (in place in the block attributes when the
	 * block had it, last otherwise, none for level 2) and the tag follows it.
	 */
	public function test_styled_heading_takes_its_level_from_the_node(): void {
		$wp_attrs = '{"block":"core/heading","attrs":{"level":3,"className":"x"},"html":" class=\\"wp-block-heading x\\""}';
		$plain    = '{"block":"core/heading","attrs":{"className":"x"},"html":" class=\\"wp-block-heading x\\""}';

		$this->assertSame( "<!-- wp:heading {\"level\":4,\"className\":\"x\"} -->\n<h4 class=\"wp-block-heading x\">T</h4>\n<!-- /wp:heading -->", self::one( self::heading( 4, $wp_attrs ) ) );
		$this->assertSame( "<!-- wp:heading {\"className\":\"x\"} -->\n<h2 class=\"wp-block-heading x\">T</h2>\n<!-- /wp:heading -->", self::one( self::heading( 2, $wp_attrs ) ) );
		$this->assertSame( "<!-- wp:heading {\"className\":\"x\",\"level\":5} -->\n<h5 class=\"wp-block-heading x\">T</h5>\n<!-- /wp:heading -->", self::one( self::heading( 5, $plain ) ) );
	}

	/**
	 * R947: `wpAttrs` comes from the client. A wrong block name, broken JSON, attributes that
	 * aren't name="value" pairs or a JSON list give the plain block; event handlers, unknown
	 * attributes and unsafe class tokens are left out; block attributes can't close the comment.
	 */
	public function test_tampered_wp_attrs_are_neutralised(): void {
		$plain_p = "<!-- wp:paragraph -->\n<p>T</p>\n<!-- /wp:paragraph -->";
		foreach (
			array(
				'{"block":"core/heading","attrs":{"align":"center"},"html":" class=\\"a\\""}',
				'{"block":"core/paragraph","attrs":["x"],"html":""}',
				'{"block":"core/paragraph","attrs":{},"html":"><script>alert(1)</script"}',
				'{"block":"core/paragraph","attrs":{},"html":" class=a onclick=alert(1)"}',
				'{"block":"core/paragraph","attrs":{},"html":" class=\\"a\\"/><script>x</script><p"}',
				'["core/paragraph"]',
				'not json',
				str_repeat( ' ', 9000 ),
			) as $bad
		) {
			$this->assertSame( $plain_p, self::one( self::paragraph( $bad ) ), $bad );
		}

		$markup = self::one( self::paragraph( '{"block":"core/paragraph","attrs":{"className":"a --> <script>x</script> <!--","align":"center"},"html":" class=\\"ok bad<x ok-2 b@d\\" onclick=\\"alert(1)\\" onmouseover=\\"x\\" href=\\"javascript:alert(1)\\" id=\\"a b\\" data-x=\\"&quot;&gt;&lt;script&gt;\\" aria-label=\\"Lead\\" dir=\\"sideways\\""}' ) );

		$this->assertSame( "<!-- wp:paragraph {\"className\":\"a \\u002d\\u002d\\u003e \\u003cscript\\u003ex\\u003c/script\\u003e \\u003c!\\u002d\\u002d\",\"align\":\"center\"} -->\n<p class=\"ok ok-2\" data-x=\"&quot;&gt;&lt;script&gt;\" aria-label=\"Lead\">T</p>\n<!-- /wp:paragraph -->", $markup );
		$this->assertSame( 1, preg_match_all( '/<!--/', $markup ) - 1, 'Only the opening and closing delimiters are comments.' );
	}

	/**
	 * R947: Enter in the middle of a styled heading gives two nodes with the same `wpAttrs`; the
	 * second one is written without the anchor.
	 */
	public function test_a_repeated_anchor_is_written_once(): void {
		$wp_attrs = '{"block":"core/paragraph","attrs":{"anchor":"intro","align":"center"},"html":" id=\\"intro\\" class=\\"has-text-align-center\\""}';
		$markup   = ( new ContentSync() )->to_blocks(
			array(
				'type'    => 'doc',
				'content' => array( self::paragraph( $wp_attrs ), self::paragraph( $wp_attrs ) ),
			)
		)['markup'];

		$this->assertSame(
			"<!-- wp:paragraph {\"anchor\":\"intro\",\"align\":\"center\"} -->\n<p id=\"intro\" class=\"has-text-align-center\">T</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph {\"align\":\"center\"} -->\n<p class=\"has-text-align-center\">T</p>\n<!-- /wp:paragraph -->",
			$markup
		);
	}

	/**
	 * A paragraph node with text "T".
	 *
	 * @param string $wp_attrs Its `wpAttrs`.
	 * @return array<string, mixed>
	 */
	private static function paragraph( string $wp_attrs ): array {
		return array(
			'type'    => 'paragraph',
			'attrs'   => array( 'wpAttrs' => $wp_attrs ),
			'content' => array(
				array(
					'type' => 'text',
					'text' => 'T',
				),
			),
		);
	}

	/**
	 * A heading node with text "T".
	 *
	 * @param int    $level    Level.
	 * @param string $wp_attrs Its `wpAttrs`.
	 * @return array<string, mixed>
	 */
	private static function heading( int $level, string $wp_attrs ): array {
		return array(
			'type'    => 'heading',
			'attrs'   => array(
				'level'   => $level,
				'wpAttrs' => $wp_attrs,
			),
			'content' => array(
				array(
					'type' => 'text',
					'text' => 'T',
				),
			),
		);
	}

	/**
	 * The markup of a doc with one node.
	 *
	 * @param array<string, mixed> $node Node.
	 */
	private static function one( array $node ): string {
		return ( new ContentSync() )->to_blocks(
			array(
				'type'    => 'doc',
				'content' => array( $node ),
			)
		)['markup'];
	}

	/**
	 * The fixture folder.
	 */
	private static function dir(): string {
		return dirname( __DIR__, 5 ) . '/fixtures/content/';
	}

	/**
	 * A fixture doc.
	 *
	 * @param string $name Fixture name.
	 * @return array<string, mixed>
	 */
	private static function doc( string $name ): array {
		$doc = json_decode( (string) file_get_contents( self::dir() . $name . '.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local fixture.

		return is_array( $doc ) ? $doc : array();
	}
}
