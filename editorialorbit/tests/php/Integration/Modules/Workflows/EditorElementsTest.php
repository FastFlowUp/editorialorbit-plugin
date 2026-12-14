<?php
/**
 * Shortcodes, galleries, pullquotes, videos and other blocks in the Write tab (M9-T02,
 * EO-WF-047, EO-WF-048).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Modules\Workflows\Editor\ContentSync;
use EditorialOrbit\Modules\Workflows\Editor\DocSchema;
use EditorialOrbit\Modules\Workflows\Editor\Elements\ElementCatalog;
use EditorialOrbit\Modules\Workflows\Editor\HtmlToDoc;
use WP_Block_Type_Registry;

/**
 * A publisher's post (theme shortcodes, nested shortcodes, a gallery, a pullquote, a video, a
 * third-party carousel block, a dynamic block, core blocks the editor has no node for) converts
 * to a doc and back to the same bytes; edits rewrite only what changed; the shortcode and block
 * lists say where each one comes from; the preview renders one shortcode or block for people who
 * can edit the post.
 *
 * @covers TC-WF-047a
 * @covers TC-WF-047c
 * @covers TC-WF-047e
 * @covers TC-WF-048a
 * @covers TC-WF-048b
 * @covers TC-WF-048c
 * @covers TC-WF-048d
 * @covers TC-WF-048e
 * @covers TC-WF-048h
 * @covers TC-WF-048i
 * @covers TC-WF-048j
 */
final class EditorElementsTest extends WorkflowsTestCase {

	/**
	 * A Gutenberg gallery: wide, a style, images linked to their files.
	 */
	private const GALLERY = "<!-- wp:gallery {\"linkTo\":\"media\",\"align\":\"wide\",\"className\":\"is-style-rounded\"} -->\n<figure class=\"wp-block-gallery alignwide has-nested-images columns-default is-cropped is-style-rounded\"><!-- wp:image {\"id\":101,\"sizeSlug\":\"large\",\"linkDestination\":\"media\"} -->\n<figure class=\"wp-block-image size-large\"><a href=\"https://example.com/wp-content/uploads/p1.jpg\"><img src=\"https://example.com/wp-content/uploads/p1-1024x768.jpg\" alt=\"Pier\" class=\"wp-image-101\"/></a><figcaption class=\"wp-element-caption\">The pier</figcaption></figure>\n<!-- /wp:image -->\n\n<!-- wp:image {\"id\":102,\"sizeSlug\":\"large\",\"linkDestination\":\"media\"} -->\n<figure class=\"wp-block-image size-large\"><a href=\"https://example.com/wp-content/uploads/p2.jpg\"><img src=\"https://example.com/wp-content/uploads/p2-1024x768.jpg\" alt=\"Boats\" class=\"wp-image-102\"/></a></figure>\n<!-- /wp:image --></figure>\n<!-- /wp:gallery -->";

	/**
	 * A styled pullquote with a link in the text and formatting in the citation.
	 */
	private const PULLQUOTE = "<!-- wp:pullquote {\"textAlign\":\"left\",\"className\":\"is-style-solid-color\"} -->\n<figure class=\"wp-block-pullquote has-text-align-left is-style-solid-color\"><blockquote><p>We moved 4,000 posts and kept <a href=\"https://example.com/x\">every shortcode</a>.</p><cite>Head of digital, <em>The Courier</em></cite></blockquote></figure>\n<!-- /wp:pullquote -->";

	/**
	 * A video that plays muted and loops.
	 */
	private const VIDEO = "<!-- wp:video {\"id\":31} -->\n<figure class=\"wp-block-video\"><video autoplay controls loop muted src=\"https://example.com/wp-content/uploads/launch.mp4\" playsinline></video><figcaption class=\"wp-element-caption\">Launch film</figcaption></figure>\n<!-- /wp:video -->";

	/**
	 * A static carousel block from a plugin that isn't installed here.
	 */
	private const CAROUSEL = "<!-- wp:acme/carousel {\"autoplay\":true,\"slides\":3,\"label\":\"Spring \\u0026 summer\"} -->\n<div class=\"wp-block-acme-carousel\"><figure><img src=\"https://example.com/1.jpg\" alt=\"\"/></figure><figure><img src=\"https://example.com/2.jpg\" alt=\"\"/></figure></div>\n<!-- /wp:acme/carousel -->";

	public function set_up(): void {
		parent::set_up();
		add_shortcode( 'lumen_button', static fn( $atts ): string => '<a class="lumen-button" href="' . esc_url( is_array( $atts ) ? (string) ( $atts['url'] ?? '' ) : '' ) . '">' . esc_html( is_array( $atts ) ? (string) ( $atts['label'] ?? 'Go' ) : 'Go' ) . '</a>' );
		add_shortcode( 'phone', static fn(): string => '0800 123 456' );
		add_shortcode( 'tabs', static fn( $atts, $content = '' ): string => '<div class="tabs">' . do_shortcode( (string) $content ) . '</div>' );
		add_shortcode( 'tab', static fn( $atts, $content = '' ): string => '<section>' . esc_html( (string) $content ) . '</section>' );
		add_shortcode( 'php', static fn(): string => 'ran code' );
		if ( ! WP_Block_Type_Registry::get_instance()->is_registered( 'eorb-test/carousel' ) ) {
			register_block_type(
				'eorb-test/carousel',
				array(
					'title'           => 'Carousel',
					'attributes'      => array( 'slides' => array( 'type' => 'number' ) ),
					'render_callback' => static fn( array $attributes ): string => '<div class="eorb-test-carousel">' . (int) ( $attributes['slides'] ?? 0 ) . ' slides</div>',
				)
			);
		}
	}

	public function tear_down(): void {
		foreach ( array( 'lumen_button', 'phone', 'tabs', 'tab', 'php' ) as $tag ) {
			remove_shortcode( $tag );
		}
		if ( WP_Block_Type_Registry::get_instance()->is_registered( 'eorb-test/carousel' ) ) {
			unregister_block_type( 'eorb-test/carousel' );
		}
		remove_all_filters( 'eorb_editor_shortcodes' );
		parent::tear_down();
	}

	/**
	 * The whole publisher post.
	 */
	private static function article(): string {
		return implode(
			"\n\n",
			array(
				"<!-- wp:paragraph -->\n<p>Questions? Call [phone] or [lumen_button url=\"https://example.com/contact\" label=\"Write to us\"] today. Not a shortcode: [[phone]]. <strong>[phone]</strong> stays bold.</p>\n<!-- /wp:paragraph -->",
				"<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Plans</h2>\n<!-- /wp:heading -->",
				"<!-- wp:shortcode -->\n[tabs][tab title=\"Plans\"]One plan for every team.[/tab][tab title=\"Billing\"]By seat.[/tab][/tabs]\n<!-- /wp:shortcode -->",
				self::GALLERY,
				self::PULLQUOTE,
				self::VIDEO,
				self::CAROUSEL,
				'<!-- wp:eorb-test/carousel {"slides":4} /-->',
				"<!-- wp:columns -->\n<div class=\"wp-block-columns\"><!-- wp:column -->\n<div class=\"wp-block-column\"><!-- wp:paragraph -->\n<p>Left</p>\n<!-- /wp:paragraph --></div>\n<!-- /wp:column --></div>\n<!-- /wp:columns -->",
				"<!-- wp:quote -->\n<blockquote class=\"wp-block-quote\"><!-- wp:paragraph -->\n<p>Inside a quote</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:acme/note {\"tone\":\"info\"} /--></blockquote>\n<!-- /wp:quote -->",
			)
		);
	}

	/**
	 * The node types of a doc's top level.
	 *
	 * @param array<string, mixed> $doc Doc.
	 * @return list<string>
	 */
	private static function types( array $doc ): array {
		return array_column( $doc['content'], 'type' );
	}

	public function test_publisher_post_round_trips_byte_for_byte(): void {
		$html   = self::article();
		$result = ( new HtmlToDoc() )->convert( $html );
		$doc    = ( new DocSchema() )->validate( $result['doc'] );

		$this->assertSame( array( 'paragraph', 'heading', 'shortcode', 'gallery', 'pullquote', 'video', 'wpBlock', 'wpBlock', 'wpBlock', 'blockquote' ), self::types( $doc ) );
		$this->assertSame( array(), $result['warnings'], 'Nothing is flattened to HTML any more.' );
		$this->assertSame( $html, ( new ContentSync() )->to_blocks( $doc )['markup'] );

		$sync = new ContentSync();
		$this->assertSame( $sync->to_blocks( $doc )['markup'], $sync->to_blocks( $doc )['markup'], 'Deterministic.' );
	}

	public function test_shortcodes_in_text_become_chips_and_escaped_or_formatted_ones_stay_text(): void {
		$doc    = ( new HtmlToDoc() )->convert( self::article() )['doc'];
		$inline = $doc['content'][0]['content'];

		$chips = array_values( array_filter( $inline, static fn( array $node ): bool => 'shortcodeInline' === $node['type'] ) );
		$this->assertSame( array( '[phone]', '[lumen_button url="https://example.com/contact" label="Write to us"]' ), array_column( array_column( $chips, 'attrs' ), 'text' ) );
		$texts = implode( '|', array_column( $inline, 'text' ) );
		$this->assertStringContainsString( '[[phone]]', $texts, 'An escaped shortcode is text.' );
		$bold = array_values( array_filter( $inline, static fn( array $node ): bool => isset( $node['marks'] ) ) );
		$this->assertSame( '[phone]', $bold[0]['text'], 'A formatted shortcode stays text with its formatting.' );

		$this->assertSame( '[tabs][tab title="Plans"]One plan for every team.[/tab][tab title="Billing"]By seat.[/tab][/tabs]', $doc['content'][2]['attrs']['text'], 'Nested shortcodes are kept whole.' );
	}

	public function test_enclosing_shortcode_in_a_paragraph_is_one_chip(): void {
		$html = "<!-- wp:paragraph -->\n<p>Prices: [tabs][tab title=\"A\"]x[/tab][/tabs] end</p>\n<!-- /wp:paragraph -->";
		$doc  = ( new HtmlToDoc() )->convert( $html )['doc'];

		$this->assertSame( array( 'text', 'shortcodeInline', 'text' ), array_column( $doc['content'][0]['content'], 'type' ) );
		$this->assertSame( '[tabs][tab title="A"]x[/tab][/tabs]', $doc['content'][0]['content'][1]['attrs']['text'] );
		$this->assertSame( $html, ( new ContentSync() )->to_blocks( $doc )['markup'] );
	}

	public function test_classic_shortcode_on_its_own_line_becomes_a_shortcode_block(): void {
		$html   = "Intro text.\n\n[lumen_button url=\"https://example.com\"]\n\nOutro [phone] here.\n\n[[lumen_button]]";
		$result = ( new HtmlToDoc() )->convert( $html, 'import' );
		$doc    = ( new DocSchema() )->validate( $result['doc'] );

		$this->assertSame( array( 'paragraph', 'shortcode', 'paragraph', 'paragraph' ), self::types( $doc ) );
		$this->assertSame( '[lumen_button url="https://example.com"]', $doc['content'][1]['attrs']['text'] );
		$this->assertSame( array( 'text', 'shortcodeInline', 'text' ), array_column( $doc['content'][2]['content'], 'type' ) );
		$this->assertSame( '[[lumen_button]]', $doc['content'][3]['content'][0]['text'] );
		$this->assertStringContainsString( "<!-- wp:shortcode -->\n[lumen_button url=\"https://example.com\"]\n<!-- /wp:shortcode -->", ( new ContentSync() )->to_blocks( $doc )['markup'] );
	}

	public function test_unregistered_shortcodes_stay_text(): void {
		$html = "<!-- wp:paragraph -->\n<p>Old [retired_plugin id=\"3\"] code.</p>\n<!-- /wp:paragraph -->";
		$doc  = ( new HtmlToDoc() )->convert( $html )['doc'];

		$this->assertSame( array( 'text' ), array_column( $doc['content'][0]['content'], 'type' ) );
		$this->assertSame( $html, ( new ContentSync() )->to_blocks( $doc )['markup'] );
	}

	public function test_gallery_node_holds_images_link_and_layout_and_an_edit_rewrites_it(): void {
		$doc     = ( new HtmlToDoc() )->convert( self::GALLERY )['doc'];
		$gallery = $doc['content'][0];

		$this->assertSame( 'gallery', $gallery['type'] );
		$this->assertSame( 'media', $gallery['attrs']['linkTo'] );
		$this->assertSame( 'wide', $gallery['attrs']['align'] );
		$this->assertSame( 'is-style-rounded', $gallery['attrs']['className'] );
		$this->assertSame(
			array(
				'id'      => 101,
				'src'     => 'https://example.com/wp-content/uploads/p1-1024x768.jpg',
				'alt'     => 'Pier',
				'caption' => 'The pier',
				'href'    => 'https://example.com/wp-content/uploads/p1.jpg',
			),
			$gallery['attrs']['images'][0]
		);
		$this->assertSame( self::GALLERY, $gallery['attrs']['raw'] );

		// The editor sends every attribute, null when unset: still unchanged.
		$sent          = $gallery;
		$sent['attrs'] = array_merge(
			array(
				'columns'   => null,
				'caption'   => null,
				'imageCrop' => null,
			),
			$sent['attrs']
		);
		$this->assertSame(
			self::GALLERY,
			( new ContentSync() )->to_blocks(
				array(
					'type'    => 'doc',
					'content' => array( $sent ),
				)
			)['markup']
		);

		// A new caption on the second image: the gallery is written again, links and layout kept.
		$sent['attrs']['images'][1]['caption'] = 'Boats & nets';
		$markup                                = ( new ContentSync() )->to_blocks(
			array(
				'type'    => 'doc',
				'content' => array( $sent ),
			)
		)['markup'];
		$this->assertStringStartsWith( '<!-- wp:gallery {"linkTo":"media","align":"wide","className":"is-style-rounded"} -->', $markup );
		$this->assertStringContainsString( 'class="wp-block-gallery has-nested-images columns-default is-cropped alignwide is-style-rounded"', $markup );
		$this->assertStringContainsString( '<a href="https://example.com/wp-content/uploads/p2.jpg"><img src="https://example.com/wp-content/uploads/p2-1024x768.jpg" alt="Boats" class="wp-image-102"/></a><figcaption class="wp-element-caption">Boats &amp; nets</figcaption>', $markup );
		$this->assertSame( 2, substr_count( $markup, '"linkDestination":"media"' ) );

		// What was written reads back to the same node and stays stable.
		$again = ( new HtmlToDoc() )->convert( $markup )['doc'];
		$this->assertSame( $markup, ( new ContentSync() )->to_blocks( $again )['markup'] );
	}

	public function test_older_gallery_markup_is_read(): void {
		$html = "<!-- wp:gallery {\"ids\":[5,6],\"columns\":2,\"linkTo\":\"file\"} -->\n<figure class=\"wp-block-gallery columns-2 is-cropped\"><ul class=\"blocks-gallery-grid\"><li class=\"blocks-gallery-item\"><figure><a href=\"https://example.com/a.jpg\"><img src=\"https://example.com/a-300x200.jpg\" alt=\"A\" data-id=\"5\" class=\"wp-image-5\"/></a><figcaption class=\"blocks-gallery-item__caption\">First</figcaption></figure></li><li class=\"blocks-gallery-item\"><figure><a href=\"https://example.com/b.jpg\"><img src=\"https://example.com/b-300x200.jpg\" alt=\"B\" data-id=\"6\" class=\"wp-image-6\"/></a></figure></li></ul><figcaption class=\"blocks-gallery-caption\">Both</figcaption></figure>\n<!-- /wp:gallery -->";

		$node = ( new HtmlToDoc() )->convert( $html )['doc']['content'][0];

		$this->assertSame( 'gallery', $node['type'] );
		$this->assertSame( array( 5, 6 ), array_column( $node['attrs']['images'], 'id' ) );
		$this->assertSame( 'First', $node['attrs']['images'][0]['caption'] );
		$this->assertSame( 'media', $node['attrs']['linkTo'] );
		$this->assertSame( 2, $node['attrs']['columns'] );
		$this->assertSame( 'Both', $node['attrs']['caption'] );
		$this->assertSame(
			$html,
			( new ContentSync() )->to_blocks(
				array(
					'type'    => 'doc',
					'content' => array( $node ),
				)
			)['markup'],
			'Unchanged: written as it was.'
		);
	}

	public function test_pullquote_edit_keeps_its_figure_and_style(): void {
		$doc       = ( new HtmlToDoc() )->convert( self::PULLQUOTE )['doc'];
		$pullquote = $doc['content'][0];

		$this->assertSame( array( 'pullquoteText', 'pullquoteCitation' ), array_column( $pullquote['content'], 'type' ) );
		$this->assertSame( 'link', $pullquote['content'][0]['content'][1]['marks'][0]['type'] );
		$this->assertSame( self::PULLQUOTE, ( new ContentSync() )->to_blocks( $doc )['markup'] );

		// A comment anchored on the text doesn't count as a change.
		$commented = $doc;
		$commented['content'][0]['content'][0]['content'][0]['marks'] = array(
			array(
				'type'  => 'eoComment',
				'attrs' => array( 'mark_id' => 'c1' ),
			),
		);
		$this->assertSame( self::PULLQUOTE, ( new ContentSync() )->to_blocks( $commented )['markup'] );

		$doc['content'][0]['content'][0]['content'][0]['text'] = 'We moved 5,000 posts and kept ';
		$markup = ( new ContentSync() )->to_blocks( $doc )['markup'];
		$this->assertSame( str_replace( '4,000', '5,000', self::PULLQUOTE ), $markup );
	}

	public function test_video_keeps_its_playback_settings(): void {
		$doc   = ( new HtmlToDoc() )->convert( self::VIDEO )['doc'];
		$video = $doc['content'][0];

		$this->assertSame( 'video', $video['type'] );
		$this->assertTrue( $video['attrs']['autoplay'] );
		$this->assertTrue( $video['attrs']['loop'] );
		$this->assertTrue( $video['attrs']['muted'] );
		$this->assertTrue( $video['attrs']['playsInline'] );
		$this->assertSame( self::VIDEO, ( new ContentSync() )->to_blocks( $doc )['markup'] );

		$doc['content'][0]['attrs']['caption'] = 'Launch film (2026)';
		$this->assertSame( str_replace( 'Launch film<', 'Launch film (2026)<', self::VIDEO ), ( new ContentSync() )->to_blocks( $doc )['markup'], 'Rewritten in the block editor\'s own order.' );
	}

	public function test_other_blocks_are_kept_as_themselves(): void {
		$doc = ( new HtmlToDoc() )->convert( self::article() )['doc'];

		$this->assertSame(
			array(
				array(
					'name' => 'acme/carousel',
					'raw'  => self::CAROUSEL,
				),
				array(
					'name' => 'eorb-test/carousel',
					'raw'  => '<!-- wp:eorb-test/carousel {"slides":4} /-->',
				),
			),
			array( $doc['content'][6]['attrs'], $doc['content'][7]['attrs'] )
		);
		$this->assertSame( 'core/columns', $doc['content'][8]['attrs']['name'] );
		$this->assertStringContainsString( '<!-- wp:paragraph -->', $doc['content'][8]['attrs']['raw'], 'Inner blocks keep their delimiters.' );
		$this->assertSame( '<!-- wp:acme/note {"tone":"info"} /-->', $doc['content'][9]['content'][1]['attrs']['raw'], 'A block inside a quote too.' );
	}

	public function test_changed_block_attributes_are_written_and_broken_markup_is_not_trusted(): void {
		$node = array(
			'type'  => 'wpBlock',
			'attrs' => array(
				'name' => 'eorb-test/carousel',
				'raw'  => '<!-- wp:eorb-test/carousel {"slides":6} /-->',
			),
		);
		$sync = new ContentSync();
		$this->assertSame(
			'<!-- wp:eorb-test/carousel {"slides":6} /-->',
			$sync->to_blocks(
				array(
					'type'    => 'doc',
					'content' => array( $node ),
				)
			)['markup']
		);

		$node['attrs']['raw'] = '<script>alert(1)</script><!-- /wp:acme/other -->';
		$result               = $sync->to_blocks(
			array(
				'type'    => 'doc',
				'content' => array( $node ),
			)
		);
		$this->assertStringStartsWith( "<!-- wp:html -->\n", $result['markup'] );
		$this->assertStringContainsString( '&lt;!-- /wp:acme/other --&gt;', $result['markup'], 'No delimiter can be smuggled in.' );
		$this->assertSame( 'eorb-test/carousel', $result['warnings'][0]['node'] );
	}

	public function test_saving_the_imported_post_unchanged_writes_the_same_bytes_and_no_revision(): void {
		$this->sign_in( 'administrator' );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
			kses_init();
		}
		$id      = $this->make_task();
		$post_id = (int) $this->task( $id )->post_id;
		ContentSync::while_syncing(
			$post_id,
			static fn() => wp_update_post(
				wp_slash(
					array(
						'ID'           => $post_id,
						'post_content' => self::article(),
					)
				)
			)
		);

		$get = $this->call( 'GET', '/tasks/' . $id . '/content' );
		$this->assertSame( 200, $get->get_status() );
		$data = $get->get_data();
		$this->assertSame( 'gallery', $data['doc']['content'][3]['type'] );

		$revisions = count( wp_get_post_revisions( $post_id ) );
		$put       = $this->call(
			'PUT',
			'/tasks/' . $id . '/content',
			array(
				'doc'              => $data['doc'],
				'expected_version' => $data['version'],
			)
		);
		$this->assertSame( 200, $put->get_status(), (string) wp_json_encode( $put->get_data() ) );
		$this->assertSame( self::article(), get_post_field( 'post_content', $post_id ) );
		$this->assertCount( $revisions, wp_get_post_revisions( $post_id ), 'Same bytes: no new revision.' );
	}

	public function test_shortcode_list_names_each_source_and_leaves_out_internal_and_code_shortcodes(): void {
		$this->sign_in( 'editor' );

		$response = $this->call( 'GET', '/editor/shortcodes' );
		$this->assertSame( 200, $response->get_status() );
		$items = array_column( $response->get_data(), null, 'tag' );

		$this->assertSame( 'Lumen button', $items['lumen_button']['label'] );
		$this->assertSame( 'plugin', $items['lumen_button']['source']['type'], 'Defined in a plugin\'s folder (this test, inside EditorialOrbit).' );
		$this->assertSame( 'editorialorbit', $items['lumen_button']['source']['slug'] );
		$this->assertSame(
			array(
				'type' => ElementCatalog::CORE,
				'slug' => ElementCatalog::CORE,
				'name' => 'WordPress',
			),
			$items['gallery']['source']
		);
		$this->assertSame( 'Gallery', $items['gallery']['label'] );
		if ( isset( $items['eorb_related_posts'] ) ) {
			$this->assertSame( 'Related posts', $items['eorb_related_posts']['label'], 'Our own shortcode reads as its feature (R937).' );
		}
		foreach ( array( 'caption', 'wp_caption', 'embed', 'php' ) as $hidden ) {
			$this->assertArrayNotHasKey( $hidden, $items, $hidden );
		}
		$order = array_column( array_column( $response->get_data(), 'source' ), 'type' );
		$this->assertSame( $order, array_merge( array_filter( $order, static fn( string $type ): bool => 'plugin' === $type ), array_filter( $order, static fn( string $type ): bool => 'plugin' !== $type ) ), 'Plugins come before WordPress.' );
	}

	public function test_sources_of_theme_plugin_and_core_files(): void {
		$catalog = new ElementCatalog();

		$theme = $catalog->source_of_file( get_stylesheet_directory() . '/functions.php' );
		$this->assertSame( 'theme', $theme['type'] );
		$this->assertSame( wp_get_theme()->get( 'Name' ), $theme['name'] );

		$this->assertSame( 'plugin', $catalog->source_of_file( WP_PLUGIN_DIR . '/editorialorbit/src/Plugin.php' )['type'] );
		$this->assertSame( 'EditorialOrbit', $catalog->source_of_file( WP_PLUGIN_DIR . '/editorialorbit/src/Plugin.php' )['name'] );
		$this->assertSame( ElementCatalog::CORE, $catalog->source_of_file( ABSPATH . 'wp-includes/media.php' )['type'] );
		$this->assertSame( 'other', $catalog->source_of_callable( 'strlen' )['type'], 'A PHP built-in has no file.' );
	}

	public function test_shortcode_list_filter_and_permissions(): void {
		add_filter(
			'eorb_editor_shortcodes',
			static fn( array $items ): array => array_merge(
				array_values( array_filter( $items, static fn( array $item ): bool => 'phone' !== $item['tag'] ) ),
				array(
					array(
						'tag'   => 'php',
						'label' => 'Sneaky',
					),
				)
			)
		);
		$this->sign_in( 'editor' );
		$tags = array_column( $this->call( 'GET', '/editor/shortcodes' )->get_data(), 'tag' );
		$this->assertNotContains( 'phone', $tags );
		$this->assertNotContains( 'php', $tags, 'A filter can\'t bring back a shortcode that runs code.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->call( 'GET', '/editor/shortcodes' )->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'GET', '/editor/blocks' )->get_status() );
	}

	public function test_block_list_has_titles_sources_and_dynamic(): void {
		$this->sign_in( 'editor' );

		$response = $this->call( 'GET', '/editor/blocks' );
		$this->assertSame( 200, $response->get_status() );
		$blocks = array_column( $response->get_data(), null, 'name' );

		$this->assertSame( 'Carousel', $blocks['eorb-test/carousel']['title'] );
		$this->assertTrue( $blocks['eorb-test/carousel']['dynamic'] );
		$this->assertSame( 'EditorialOrbit', $blocks['eorb-test/carousel']['source']['name'], 'Found from the render callback\'s file.' );
		$this->assertSame( ElementCatalog::CORE, $blocks['core/columns']['source']['type'] );
		$this->assertFalse( $blocks['core/columns']['dynamic'] );
	}

	public function test_preview_renders_one_shortcode_or_block_for_people_who_can_edit(): void {
		$this->sign_in( 'editor' );
		$id = $this->make_task();

		$shortcode = $this->call( 'POST', '/tasks/' . $id . '/content/render', array( 'markup' => '[lumen_button url="https://example.com/x" label="Buy"]' ) );
		$this->assertSame( 200, $shortcode->get_status(), (string) wp_json_encode( $shortcode->get_data() ) );
		$this->assertSame( '<a class="lumen-button" href="https://example.com/x">Buy</a>', $shortcode->get_data()['html'] );
		$this->assertIsArray( $shortcode->get_data()['styles'] );

		$block = $this->call( 'POST', '/tasks/' . $id . '/content/render', array( 'markup' => '<!-- wp:eorb-test/carousel {"slides":4} /-->' ) );
		$this->assertSame( 200, $block->get_status() );
		$this->assertSame( '<div class="eorb-test-carousel">4 slides</div>', $block->get_data()['html'] );

		$nested = $this->call( 'POST', '/tasks/' . $id . '/content/render', array( 'markup' => '[tabs][tab]One[/tab][/tabs]' ) );
		$this->assertSame( '<div class="tabs"><section>One</section></div>', $nested->get_data()['html'] );

		foreach ( array(
			'[php]'            => 'eorb_not_previewable',
			'[retired_plugin]' => 'eorb_not_previewable',
			'[phone] and text' => 'eorb_not_previewable',
			"<!-- wp:shortcode -->\n[php]\n<!-- /wp:shortcode -->" => 'eorb_not_previewable',
			'<!-- wp:paragraph --><p>a</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>b</p><!-- /wp:paragraph -->' => 'rest_invalid_param',
		) as $markup => $code ) {
			$refused = $this->call( 'POST', '/tasks/' . $id . '/content/render', array( 'markup' => $markup ) );
			$this->assertSame( 400, $refused->get_status(), $markup );
			$this->assertSame( $code, $refused->get_data()['code'], $markup );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->call( 'POST', '/tasks/' . $id . '/content/render', array( 'markup' => '[phone]' ) )->get_status() );
	}

	/**
	 * A legacy post with core blocks the editor has no attributes for: alignment, classes,
	 * colours, a linked aligned image, a heading anchor, a responsive embed.
	 */
	private static function styled(): string {
		return implode(
			"\n\n",
			array(
				"<!-- wp:paragraph {\"align\":\"center\",\"className\":\"is-style-lead\"} -->\n<p class=\"has-text-align-center is-style-lead\">Centred lead.</p>\n<!-- /wp:paragraph -->",
				"<!-- wp:heading {\"level\":3,\"className\":\"section-title\"} -->\n<h3 class=\"wp-block-heading section-title\" id=\"prices\">Prices</h3>\n<!-- /wp:heading -->",
				"<!-- wp:image {\"id\":94,\"sizeSlug\":\"medium\",\"linkDestination\":\"custom\",\"align\":\"right\"} -->\n<figure class=\"wp-block-image alignright size-medium\"><a href=\"https://example.com/x\"><img src=\"https://example.com/900.jpg\" alt=\"Orchard\" class=\"wp-image-94\"/></a></figure>\n<!-- /wp:image -->",
				"<!-- wp:separator {\"className\":\"is-style-dots\"} -->\n<hr class=\"wp-block-separator has-alpha-channel-opacity is-style-dots\"/>\n<!-- /wp:separator -->",
				"<!-- wp:embed {\"url\":\"https://www.youtube.com/watch?v=abcdefghijk\",\"type\":\"video\",\"providerNameSlug\":\"youtube\",\"responsive\":true,\"className\":\"wp-embed-aspect-16-9 wp-has-aspect-ratio\"} -->\n<figure class=\"wp-block-embed is-type-video is-provider-youtube wp-block-embed-youtube wp-embed-aspect-16-9 wp-has-aspect-ratio\"><div class=\"wp-block-embed__wrapper\">\nhttps://www.youtube.com/watch?v=abcdefghijk\n</div></figure>\n<!-- /wp:embed -->",
				"<!-- wp:paragraph {\"style\":{\"color\":{\"background\":\"#fff3cd\"}}} -->\n<p class=\"has-background\" style=\"background-color:#fff3cd\">Highlighted note.</p>\n<!-- /wp:paragraph -->",
			)
		);
	}

	/**
	 * A styled paragraph (align, colours, font size, class, anchor, inline style) and a styled
	 * heading (level 2 with a colour, an anchor and a class), as the block editor writes them.
	 */
	private const STYLED_PARAGRAPH = "<!-- wp:paragraph {\"align\":\"center\",\"className\":\"is-style-lead\",\"style\":{\"typography\":{\"lineHeight\":\"1.6\"}},\"backgroundColor\":\"pale-yellow\",\"textColor\":\"vivid-red\",\"fontSize\":\"large\"} -->\n<p id=\"intro\" class=\"has-text-align-center is-style-lead has-vivid-red-color has-pale-yellow-background-color has-text-color has-background has-large-font-size\" style=\"line-height:1.6\">Lead with <strong>bold</strong> text.</p>\n<!-- /wp:paragraph -->";

	private const STYLED_HEADING = "<!-- wp:heading {\"textAlign\":\"right\",\"className\":\"is-style-underline\",\"style\":{\"color\":{\"text\":\"#1a4548\"}}} -->\n<h2 class=\"wp-block-heading has-text-align-right is-style-underline has-text-color\" id=\"plans\" style=\"color:#1a4548\">Prices &amp; plans</h2>\n<!-- /wp:heading -->";

	/**
	 * Put content on a task's post as WordPress would (not through the editor) and open it.
	 *
	 * @param string $content Post content.
	 * @return array{0: int, 1: int, 2: array<string, mixed>} Task, post, GET /content data.
	 */
	private function legacy_task( string $content ): array {
		$this->sign_in( 'administrator' );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
			kses_init();
		}
		$id      = $this->make_task();
		$post_id = (int) $this->task( $id )->post_id;
		ContentSync::while_syncing(
			$post_id,
			static fn() => wp_update_post(
				wp_slash(
					array(
						'ID'           => $post_id,
						'post_content' => $content,
					)
				)
			)
		);
		$get = $this->call( 'GET', '/tasks/' . $id . '/content' );
		$this->assertSame( 200, $get->get_status() );

		return array( $id, $post_id, $get->get_data() );
	}

	/**
	 * QA round (m9-journeys-report.md): opening a legacy post and saving it unchanged rewrote it
	 * without the attributes the editor doesn't model (a responsive embed lost its aspect ratio,
	 * a classic pull quote its class), with a new revision. Now the post isn't written.
	 */
	public function test_saving_a_styled_or_classic_legacy_post_unchanged_writes_nothing(): void {
		$classic = "Our classic archive story.\n\n<blockquote class=\"pullquote\">Old pull quote in classic HTML.</blockquote>\n\n[phone]";
		foreach ( array( self::styled(), $classic ) as $content ) {
			list( $id, $post_id, $data ) = $this->legacy_task( $content );

			$revisions = count( wp_get_post_revisions( $post_id ) );
			$put       = $this->call(
				'PUT',
				'/tasks/' . $id . '/content',
				array(
					'doc'              => $data['doc'],
					'expected_version' => $data['version'],
				)
			);
			$this->assertSame( 200, $put->get_status(), (string) wp_json_encode( $put->get_data() ) );
			$this->assertSame( $content, get_post_field( 'post_content', $post_id ) );
			$this->assertCount( $revisions, wp_get_post_revisions( $post_id ), 'Unchanged: no new revision.' );
		}
	}

	/**
	 * Changing one paragraph rewrites that block only, with its own attributes (R947); every
	 * other block keeps its markup.
	 */
	public function test_an_edit_rewrites_only_the_changed_block(): void {
		list( $id, $post_id, $data ) = $this->legacy_task( self::styled() );

		$doc = $data['doc'];
		$this->assertSame( 'paragraph', $doc['content'][5]['type'] );
		$doc['content'][5]['content'][0]['text'] = 'Highlighted note, updated.';

		$put = $this->call(
			'PUT',
			'/tasks/' . $id . '/content',
			array(
				'doc'              => $doc,
				'expected_version' => $data['version'],
			)
		);
		$this->assertSame( 200, $put->get_status(), (string) wp_json_encode( $put->get_data() ) );

		$expected = str_replace(
			'Highlighted note.</p>',
			'Highlighted note, updated.</p>',
			self::styled()
		);
		$this->assertSame( $expected, get_post_field( 'post_content', $post_id ) );

		$sync = new ContentSync();
		$this->assertSame( $sync->to_blocks( $doc, null, self::styled() )['markup'], $sync->to_blocks( $doc, null, self::styled() )['markup'], 'Deterministic.' );
	}

	/**
	 * R947: changing the text of styled paragraphs and headings keeps their block attributes,
	 * classes, anchor and inline style; the other blocks keep their bytes; the same doc gives the
	 * same bytes again; a doc stored before `wpAttrs` existed still keeps the untouched blocks.
	 */
	public function test_editing_styled_text_keeps_the_block_attributes(): void {
		$content                     = implode( "\n\n", array( self::styled(), self::STYLED_PARAGRAPH, self::STYLED_HEADING ) );
		list( $id, $post_id, $data ) = $this->legacy_task( $content );

		$doc = $data['doc'];
		$this->assertSame( array( 'paragraph', 'heading' ), array( $doc['content'][6]['type'], $doc['content'][7]['type'] ) );
		$this->assertIsString( $doc['content'][6]['attrs']['wpAttrs'] ?? null );
		$this->assertIsString( $doc['content'][7]['attrs']['wpAttrs'] ?? null );
		$doc['content'][0]['content'][0]['text'] = 'Centred lead, edited.';
		$doc['content'][1]['content'][0]['text'] = 'Prices, edited';
		$doc['content'][6]['content'][0]['text'] = 'Lead, edited ';
		$doc['content'][7]['content'][0]['text'] = 'Plans & prices, edited';

		$put = $this->call(
			'PUT',
			'/tasks/' . $id . '/content',
			array(
				'doc'              => $doc,
				'expected_version' => $data['version'],
			)
		);
		$this->assertSame( 200, $put->get_status(), (string) wp_json_encode( $put->get_data() ) );

		$expected = str_replace(
			array( 'Centred lead.</p>', '>Prices</h3>', '>Lead with <strong>', '>Prices &amp; plans</h2>' ),
			array( 'Centred lead, edited.</p>', '>Prices, edited</h3>', '>Lead, edited <strong>', '>Plans &amp; prices, edited</h2>' ),
			$content
		);
		$this->assertSame( $expected, get_post_field( 'post_content', $post_id ) );

		$sync = new ContentSync();
		$this->assertSame( $sync->to_blocks( $doc, null, $content )['markup'], $sync->to_blocks( $doc, null, $content )['markup'], 'Deterministic.' );
		$this->assertSame( $expected, $sync->to_blocks( $doc, null, $content )['markup'] );

		// A doc stored before `wpAttrs`: the untouched styled blocks still keep their markup.
		$old = $data['doc'];
		foreach ( $old['content'] as $index => $node ) {
			unset( $old['content'][ $index ]['attrs']['wpAttrs'] );
		}
		$this->assertSame( $content, $sync->to_blocks( $old, null, $content )['markup'] );
	}

	/**
	 * R947: a `wpAttrs` changed by the client can't add script, event handlers or unsafe CSS, and
	 * a paragraph's `wpAttrs` on a heading (a paragraph turned into a heading) isn't used.
	 */
	public function test_a_tampered_wp_attrs_is_neutralised(): void {
		list( $id, $post_id, $data ) = $this->legacy_task( self::STYLED_PARAGRAPH );

		$doc            = $data['doc'];
		$paragraph      = $doc['content'][0];
		$tampered       = (string) wp_json_encode(
			array(
				'block' => 'core/paragraph',
				'attrs' => array(
					'className' => 'x --><script>alert(1)</script><!--',
					'style'     => array( 'color' => array( 'text' => '"><script>alert(2)</script>' ) ),
				),
				'html'  => ' class="ok" onclick="alert(3)" style="background:url(javascript:alert(4));color:red" id="intro" data-ok="1"',
			)
		);
		$doc['content'] = array(
			array(
				'type'    => 'paragraph',
				'attrs'   => array( 'wpAttrs' => $tampered ),
				'content' => array(
					array(
						'type' => 'text',
						'text' => 'Changed text',
					),
				),
			),
			array(
				'type'    => 'heading',
				'attrs'   => array(
					'level'   => 3,
					'wpAttrs' => $paragraph['attrs']['wpAttrs'],
				),
				'content' => array(
					array(
						'type' => 'text',
						'text' => 'Was a paragraph',
					),
				),
			),
		);

		$put = $this->call(
			'PUT',
			'/tasks/' . $id . '/content',
			array(
				'doc'              => $doc,
				'expected_version' => $data['version'],
			)
		);
		$this->assertSame( 200, $put->get_status(), (string) wp_json_encode( $put->get_data() ) );

		$markup = (string) get_post_field( 'post_content', $post_id );
		$this->assertStringNotContainsString( '<script', $markup );
		$this->assertStringNotContainsString( 'onclick', $markup );
		$this->assertStringNotContainsString( 'javascript:', $markup );
		$this->assertStringContainsString( '<p class="ok" style="color:red" id="intro" data-ok="1">Changed text</p>', $markup );
		$this->assertStringContainsString( "<!-- wp:heading {\"level\":3} -->\n<h3 class=\"wp-block-heading\">Was a paragraph</h3>\n<!-- /wp:heading -->", $markup );
		$blocks = array_values( array_filter( parse_blocks( $markup ), static fn( array $block ): bool => null !== $block['blockName'] ) );
		$this->assertSame( array( 'core/paragraph', 'core/heading' ), array_column( $blocks, 'blockName' ), 'Nothing broke out of the block comment.' );
	}
}
