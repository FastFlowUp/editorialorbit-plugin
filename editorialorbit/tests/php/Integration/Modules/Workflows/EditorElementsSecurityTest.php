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
 *   other block saved by someone without `unfiltered_html` are filtered when saved, so a later
 *   save or sync by an administrator doesn't write their script into the post.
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

	public function test_markup_saved_with_unfiltered_html_is_kept(): void {
		$this->sign_in( 'administrator' );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
		kses_remove_filters();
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
		$this->assertStringContainsString( '<script', (string) get_post_field( 'post_content', (int) $this->task( $id )->post_id ), 'Administrators keep their scripts, as in the block editor.' );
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
