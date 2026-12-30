<?php
/**
 * M9 security review: markup carried by editor elements (M9-T02, EO-WF-047, EO-WF-048).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Modules\Workflows\Editor\ContentSync;
use WP_Block_Type_Registry;

/**
 * - An HTML block, a shortcode block and the `raw` markup of a gallery, pull quote, video or any
 *   other block are filtered when saved, whoever saves them, so neither that save nor a later
 *   one writes a script into the post. What the post had already stays (R998).
 * - `raw` markup that holds more than one block is never trusted as one block.
 * - The preview never runs a shortcode that runs code, even when a block's output or a JSON
 *   escape produces it.
 *
 * @group security
 * @covers TC-WF-047e
 * @covers TC-WF-048d
 */
final class EditorElementsSecurityTest extends WorkflowsTestCase {

	public function set_up(): void {
		parent::set_up();
		add_shortcode( 'php', static fn(): string => 'ran code' );
		if ( ! WP_Block_Type_Registry::get_instance()->is_registered( 'eorb-test/label' ) ) {
			register_block_type(
				'eorb-test/label',
				array(
					'title'           => 'Label',
					'attributes'      => array( 'text' => array( 'type' => 'string' ) ),
					'render_callback' => static fn( array $attributes ): string => '<p>' . (string) ( $attributes['text'] ?? '' ) . '</p>',
				)
			);
		}
	}

	public function tear_down(): void {
		remove_shortcode( 'php' );
		if ( WP_Block_Type_Registry::get_instance()->is_registered( 'eorb-test/label' ) ) {
			unregister_block_type( 'eorb-test/label' );
		}
		parent::tear_down();
	}

	/**
	 * A doc with every element that carries markup, each with a script in it.
	 *
	 * @return array<string, mixed>
	 */
	private static function hostile_doc(): array {
		$script = '<script>alert(document.cookie)</script><img src="x" onerror="alert(1)">';

		return array(
			'type'    => 'doc',
			'content' => array(
				array(
					'type'    => 'paragraph',
					'content' => array(
						array(
							'type' => 'text',
							'text' => 'Hello',
						),
					),
				),
				array(
					'type'  => 'htmlBlock',
					'attrs' => array( 'html' => '<p>Kept</p>' . $script ),
				),
				array(
					'type'  => 'shortcode',
					'attrs' => array( 'text' => '[gallery]' . $script ),
				),
				array(
					'type'  => 'wpBlock',
					'attrs' => array(
						'name' => 'acme/note',
						'raw'  => '<!-- wp:acme/note --><div class="note">Note' . $script . '</div><!-- /wp:acme/note -->',
					),
				),
				array(
					'type'  => 'pullquote',
					'attrs' => array( 'raw' => '<!-- wp:pullquote --><figure class="wp-block-pullquote"><blockquote><p>Quote</p>' . $script . '</blockquote></figure><!-- /wp:pullquote -->' ),
				),
			),
		);
	}

	public function test_markup_saved_without_unfiltered_html_is_filtered_before_anyone_syncs_it(): void {
		$author_id = $this->sign_in( 'author' );
		$this->assertFalse( current_user_can( 'unfiltered_html' ) );
		$id      = $this->make_task( array( 'assignee_id' => $author_id ) );
		$post_id = (int) $this->task( $id )->post_id;
		$this->assertGreaterThan( 0, $post_id );

		$get = $this->call( 'GET', '/tasks/' . $id . '/content' );
		$this->assertSame( 200, $get->get_status(), (string) wp_json_encode( $get->get_data() ) );
		$put = $this->call(
			'PUT',
			'/tasks/' . $id . '/content',
			array(
				'doc'              => self::hostile_doc(),
				'expected_version' => $get->get_data()['version'],
			)
		);
		$this->assertSame( 200, $put->get_status(), (string) wp_json_encode( $put->get_data() ) );

		$stored = (string) wp_json_encode( $this->call( 'GET', '/tasks/' . $id . '/content' )->get_data()['doc'] );
		$this->assertStringNotContainsString( '<script', $stored, 'The stored doc keeps no script.' );
		$this->assertStringNotContainsString( 'onerror', $stored );
		$this->assertStringContainsString( '<p>Kept<\/p>', $stored, 'Allowed HTML stays.' );

		// An administrator (with unfiltered_html) syncs the stored content again.
		$this->sign_in( 'administrator' );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
		kses_remove_filters();
		$this->assertTrue( current_user_can( 'unfiltered_html' ) );
		$sync = $this->call( 'POST', '/tasks/' . $id . '/content/sync' );
		$this->assertLessThan( 300, $sync->get_status(), (string) wp_json_encode( $sync->get_data() ) );

		$content = (string) get_post_field( 'post_content', $post_id );
		$this->assertStringContainsString( 'Kept', $content );
		$this->assertStringNotContainsString( '<script', $content, 'The author\'s script never reaches the post.' );
		$this->assertStringNotContainsString( 'onerror', $content );
		kses_init();
	}

	/**
	 * Sign in an administrator who has `unfiltered_html`, as the block editor would let them.
	 */
	private function sign_in_unfiltered(): void {
		$this->sign_in( 'administrator' );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
		kses_remove_filters();
		$this->assertTrue( current_user_can( 'unfiltered_html' ) );
	}

	/**
	 * Nobody saves a script through EditorialOrbit, not even with `unfiltered_html` (R998).
	 */
	public function test_markup_saved_with_unfiltered_html_is_filtered_too(): void {
		$this->sign_in_unfiltered();
		$id  = $this->make_task();
		$get = $this->call( 'GET', '/tasks/' . $id . '/content' );
		$put = $this->call(
			'PUT',
			'/tasks/' . $id . '/content',
			array(
				'doc'              => self::hostile_doc(),
				'expected_version' => $get->get_data()['version'],
			)
		);
		$this->assertSame( 200, $put->get_status(), (string) wp_json_encode( $put->get_data() ) );
		$this->assertTrue( $put->get_data()['removed_code'], 'The writer is told.' );

		$content = (string) get_post_field( 'post_content', (int) $this->task( $id )->post_id );
		$this->assertStringContainsString( 'Kept', $content );
		$this->assertStringNotContainsString( '<script', $content );
		$this->assertStringNotContainsString( 'onerror', $content );
		kses_init();
	}

	/**
	 * A post that already has a script in it: its untouched blocks stay byte for byte when the
	 * text around them changes; the script can't be edited into another one.
	 */
	public function test_scripts_already_in_the_post_survive_an_edit_around_them(): void {
		$this->sign_in_unfiltered();
		$widget  = "<!-- wp:html -->\n<div id=\"w\"  data-x='1'></div><script async src=\"https://widgets.lumen.example/w.js\"></script>\n<!-- /wp:html -->"; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- post content under test.
		$custom  = '<!-- wp:acme/note --><div class="note">Note<script>note()</script></div><!-- /wp:acme/note -->';
		$id      = $this->make_task();
		$post_id = (int) $this->task( $id )->post_id;
		wp_update_post(
			wp_slash(
				array(
					'ID'           => $post_id,
					'post_content' => "<!-- wp:paragraph -->\n<p>Before</p>\n<!-- /wp:paragraph -->\n\n" . $widget . "\n\n" . $custom,
				)
			)
		);
		global $wpdb;
		$wpdb->delete( $wpdb->prefix . 'eorb_contents', array( 'task_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the content is made again from the post, as for a post that was there first.
		$get = $this->call( 'GET', '/tasks/' . $id . '/content' )->get_data();
		$doc = $get['doc'];
		$this->assertStringContainsString( 'w.js', (string) wp_json_encode( $doc ) );

		$doc['content'][0]['content'][0]['text'] = 'After';
		$put                                     = $this->call(
			'PUT',
			'/tasks/' . $id . '/content',
			array(
				'doc'              => $doc,
				'expected_version' => $get['version'],
			)
		);
		$this->assertSame( 200, $put->get_status(), (string) wp_json_encode( $put->get_data() ) );
		$this->assertArrayNotHasKey( 'removed_code', $put->get_data() );
		$content = (string) get_post_field( 'post_content', $post_id );
		$this->assertStringContainsString( '<p>After</p>', $content );
		$this->assertStringContainsString( $widget, $content, 'The HTML block is byte for byte the same.' );
		$this->assertStringContainsString( $custom, $content, 'So is the other plugin\'s block.' );

		// Change the script itself: it is new markup now.
		array_walk_recursive(
			$doc,
			static function ( &$value ): void {
				$value = is_string( $value ) ? str_replace( 'widgets.lumen.example', 'evil.example', $value ) : $value;
			}
		);
		$put = $this->call(
			'PUT',
			'/tasks/' . $id . '/content',
			array(
				'doc'              => $doc,
				'expected_version' => $put->get_data()['version'],
			)
		);
		$this->assertTrue( $put->get_data()['removed_code'] );
		$this->assertStringNotContainsString( 'evil.example', (string) get_post_field( 'post_content', $post_id ) );
		kses_init();
	}

	public function test_raw_markup_with_several_blocks_is_not_one_block(): void {
		$raw    = '<!-- wp:acme/note --><div>a</div><!-- /wp:acme/note --><!-- wp:html --><script>alert(1)</script><!-- /wp:html --><!-- wp:acme/note --><div>b</div><!-- /wp:acme/note -->';
		$result = ( new ContentSync() )->to_blocks(
			array(
				'type'    => 'doc',
				'content' => array(
					array(
						'type'  => 'wpBlock',
						'attrs' => array(
							'name' => 'acme/note',
							'raw'  => $raw,
						),
					),
				),
			)
		);

		$this->assertStringStartsWith( "<!-- wp:html -->\n", $result['markup'] );
		$this->assertStringNotContainsString( '<!-- wp:acme/note', $result['markup'], 'No block delimiter is smuggled through.' );
		$this->assertCount( 1, array_filter( parse_blocks( $result['markup'] ), static fn( array $block ): bool => null !== $block['blockName'] ) );
		$this->assertSame( 'acme/note', $result['warnings'][0]['node'] );
	}

	public function test_preview_never_runs_a_code_shortcode_that_a_block_produces(): void {
		$this->sign_in( 'editor' );
		$id = $this->make_task();

		// The attribute spells `[php]` with JSON escapes, so it isn't in the markup as text.
		$response = $this->call( 'POST', '/tasks/' . $id . '/content/render', array( 'markup' => '<!-- wp:eorb-test/label {"text":"\u005bphp\u005d"} /-->' ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertStringNotContainsString( 'ran code', $response->get_data()['html'] );
		$this->assertStringContainsString( '[php]', $response->get_data()['html'], 'Left as text.' );
		$this->assertTrue( shortcode_exists( 'php' ), 'The shortcode is back after the preview.' );
	}
}
