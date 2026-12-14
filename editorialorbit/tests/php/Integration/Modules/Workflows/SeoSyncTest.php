<?php
/**
 * SEO fields to Yoast, Rank Math or EditorialOrbit meta, and the fallback tags (M1-T88, EO-WF-029).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Core\Seo\SeoMetaWriter;
use EditorialOrbit\Core\Settings\SettingsRegistry;
use EditorialOrbit\Modules\Workflows\Gate\GateGuard;
use EditorialOrbit\Plugin;

/**
 * Saving the content writes the SEO fields to the active SEO plugin's meta on sync; with neither
 * plugin, EditorialOrbit meta is printed once in `wp_head`. Canonical parameters not on the
 * allowed list are removed and named.
 *
 * @covers TC-WF-029
 * @covers TC-WF-029b
 * @covers TC-WF-029c
 * @covers TC-WF-029d
 * @covers TC-WF-029e
 */
final class SeoSyncTest extends WorkflowsTestCase {

	/**
	 * Every SEO field.
	 *
	 * @var array<string, mixed>
	 */
	private const SEO = array(
		'title'         => 'Pricing explained | Lumen',
		'description'   => 'Why we changed our prices, in plain words.',
		'focus_keyword' => 'pricing',
		'canonical'     => 'https://lumen.example/pricing',
		'slug'          => 'Pricing Explained',
		'og'            => array(
			'title'       => 'Our new prices',
			'description' => 'What changes for you.',
		),
	);

	/**
	 * The last task saved by save_with_seo().
	 *
	 * @var int
	 */
	private int $last_task = 0;

	/**
	 * Whether the test added `title-tag` theme support.
	 *
	 * @var bool
	 */
	private bool $added_title_tag = false;

	public function tear_down(): void {
		if ( $this->added_title_tag ) {
			remove_theme_support( 'title-tag' );
		}
		$this->writer()->set_detector( null );
		delete_option( SettingsRegistry::option_name( 'general' ) );
		parent::tear_down();
	}

	public function test_yoast_meta_is_written_on_sync(): void {
		$this->writer()->set_detector( static fn(): string => 'yoast' );
		$post_id = $this->save_with_seo();

		$this->assertSame( 'Pricing explained | Lumen', get_post_meta( $post_id, '_yoast_wpseo_title', true ) );
		$this->assertSame( 'Why we changed our prices, in plain words.', get_post_meta( $post_id, '_yoast_wpseo_metadesc', true ) );
		$this->assertSame( 'pricing', get_post_meta( $post_id, '_yoast_wpseo_focuskw', true ) );
		$this->assertSame( 'https://lumen.example/pricing', get_post_meta( $post_id, '_yoast_wpseo_canonical', true ) );
		$this->assertSame( 'Our new prices', get_post_meta( $post_id, '_yoast_wpseo_opengraph-title', true ) );
		$this->assertSame( '', get_post_meta( $post_id, '_eorb_seo_title', true ), 'No fallback meta with Yoast.' );
		$this->assertSame( 'pricing-explained', get_post_field( 'post_name', $post_id ) );
	}

	public function test_rank_math_meta_is_written_on_sync(): void {
		$this->writer()->set_detector( static fn(): string => 'rank_math' );
		$post_id = $this->save_with_seo();

		$this->assertSame( 'Pricing explained | Lumen', get_post_meta( $post_id, 'rank_math_title', true ) );
		$this->assertSame( 'Why we changed our prices, in plain words.', get_post_meta( $post_id, 'rank_math_description', true ) );
		$this->assertSame( 'pricing', get_post_meta( $post_id, 'rank_math_focus_keyword', true ) );
		$this->assertSame( 'https://lumen.example/pricing', get_post_meta( $post_id, 'rank_math_canonical_url', true ) );
		$this->assertSame( '', get_post_meta( $post_id, '_yoast_wpseo_title', true ) );
	}

	public function test_fallback_meta_is_printed_once_in_wp_head(): void {
		$this->writer()->set_detector( static fn(): string => 'eo' );
		$post_id = $this->save_with_seo();

		$this->assertSame( 'Pricing explained | Lumen', get_post_meta( $post_id, SeoMetaWriter::META_TITLE, true ) );
		$this->assertSame( 'https://lumen.example/pricing', get_post_meta( $post_id, SeoMetaWriter::META_CANONICAL, true ) );

		GateGuard::allow( $post_id, static fn() => wp_publish_post( $post_id ) );
		$this->assertSame( 'publish', get_post_status( $post_id ) );

		wp_set_current_user( 0 );
		if ( ! current_theme_supports( 'title-tag' ) ) {
			$this->setExpectedIncorrectUsage( 'add_theme_support' ); // Registered late, as the test runs after wp_loaded.
			add_theme_support( 'title-tag' );
			$this->added_title_tag = true;
		}
		$this->go_to( (string) get_permalink( $post_id ) );
		$this->assertTrue( is_singular() );

		ob_start();
		wp_head();
		$head = (string) ob_get_clean();

		$this->assertSame( 1, substr_count( $head, 'rel="canonical"' ), $head );
		$this->assertStringContainsString( '<link rel="canonical" href="https://lumen.example/pricing" />', $head );
		$this->assertSame( 1, substr_count( $head, '<meta name="description"' ) );
		$this->assertStringContainsString( 'content="Why we changed our prices, in plain words."', $head );
		$this->assertStringContainsString( '<meta property="og:title" content="Our new prices" />', $head );
		$this->assertSame( 1, substr_count( $head, '<title>' ), $head );
		$this->assertStringContainsString( '<title>Pricing explained | Lumen</title>', $head );
	}

	/**
	 * Rank Math installed but not set up prints nothing in `<head>`: the values written to its
	 * meta are printed by the fallback, once. Once it is set up (or skipped), nothing (R741).
	 *
	 * @covers TC-WF-029c
	 */
	public function test_rank_math_not_set_up_falls_back_to_one_description(): void {
		$this->writer()->set_detector( static fn(): string => 'rank_math' );
		$post_id = $this->save_with_seo();
		GateGuard::allow( $post_id, static fn() => wp_publish_post( $post_id ) );
		foreach ( array( 'rank_math_wizard_completed', 'rank_math_registration_skip', 'rank_math_connect_data' ) as $option ) {
			delete_option( $option );
		}

		wp_set_current_user( 0 );
		$this->go_to( (string) get_permalink( $post_id ) );
		ob_start();
		wp_head();
		$head = (string) ob_get_clean();

		$this->assertSame( 1, substr_count( $head, '<meta name="description"' ), $head );
		$this->assertStringContainsString( 'content="Why we changed our prices, in plain words."', $head );
		$this->assertSame( 1, substr_count( $head, 'rel="canonical"' ), $head );
		$this->assertStringContainsString( '<meta property="og:title" content="Our new prices" />', $head );

		update_option( 'rank_math_registration_skip', '1' );
		$this->go_to( (string) get_permalink( $post_id ) );
		ob_start();
		wp_head();
		$head = (string) ob_get_clean();
		delete_option( 'rank_math_registration_skip' );

		$this->assertStringNotContainsString( '<meta name="description"', $head, 'Rank Math prints its own once set up.' );
	}

	public function test_no_fallback_output_when_a_seo_plugin_is_active(): void {
		$this->writer()->set_detector( static fn(): string => 'eo' );
		$post_id = $this->save_with_seo();
		GateGuard::allow( $post_id, static fn() => wp_publish_post( $post_id ) );

		$this->writer()->set_detector( static fn(): string => 'yoast' );
		wp_set_current_user( 0 );
		$this->go_to( (string) get_permalink( $post_id ) );

		ob_start();
		wp_head();
		$head = (string) ob_get_clean();

		$this->assertStringNotContainsString( '<meta name="description"', $head );
		$this->assertStringNotContainsString( 'https://lumen.example/pricing', $head );
	}

	public function test_canonical_parameters_not_allowed_are_removed_and_named(): void {
		update_option( SettingsRegistry::option_name( 'general' ), array( 'canonical_allowed_params' => array( 'utm_campaign' ) ) );
		$this->sign_in( 'editor' );
		$id = $this->make_task();

		$response = $this->call(
			'PUT',
			'/tasks/' . $id . '/content',
			array(
				'doc'              => ContentControllerTest::fixture( 'paragraph' ),
				'seo'              => array( 'canonical' => 'https://lumen.com/p?utm_campaign=x&ref=y' ),
				'expected_version' => 1,
			)
		);

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( 'ref' ), $response->get_data()['removed_canonical_params'] );
		$this->assertSame( 'https://lumen.com/p?utm_campaign=x', $this->call( 'GET', '/tasks/' . $id . '/content' )->get_data()['seo']->canonical );

		$clean = $this->call(
			'PUT',
			'/tasks/' . $id . '/content',
			array(
				'doc'              => ContentControllerTest::fixture( 'paragraph' ),
				'seo'              => array( 'canonical' => 'https://lumen.com/p' ),
				'expected_version' => 2,
			)
		);
		$this->assertArrayNotHasKey( 'removed_canonical_params', $clean->get_data() );
	}

	public function test_emptied_fields_clear_only_what_editorialorbit_wrote(): void {
		$this->writer()->set_detector( static fn(): string => 'yoast' );
		$post_id = $this->save_with_seo();
		update_post_meta( $post_id, '_yoast_wpseo_metakeywords', 'set by hand' );

		$id       = (int) $this->task_of_post( $post_id );
		$response = $this->call(
			'PUT',
			'/tasks/' . $id . '/content',
			array(
				'doc'              => ContentControllerTest::fixture( 'paragraph' ),
				'seo'              => array( 'title' => 'Only a title' ),
				'expected_version' => 2,
			)
		);
		$this->assertSame( 200, $response->get_status() );

		$this->assertSame( 'Only a title', get_post_meta( $post_id, '_yoast_wpseo_title', true ) );
		$this->assertSame( '', get_post_meta( $post_id, '_yoast_wpseo_metadesc', true ) );
		$this->assertSame( 'set by hand', get_post_meta( $post_id, '_yoast_wpseo_metakeywords', true ) );
	}

	/**
	 * Make a task and save its content with every SEO field; returns the linked post.
	 */
	private function save_with_seo(): int {
		$this->sign_in( 'editor' );
		$id = $this->make_task();

		$response = $this->call(
			'PUT',
			'/tasks/' . $id . '/content',
			array(
				'doc'              => ContentControllerTest::fixture( 'paragraph' ),
				'seo'              => self::SEO,
				'expected_version' => 1,
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'ok', $response->get_data()['sync_state'] );

		$this->last_task = $id;

		return (int) $this->task( $id )->post_id;
	}

	/**
	 * The task of a post saved by save_with_seo().
	 *
	 * @param int $post_id Post.
	 */
	private function task_of_post( int $post_id ): int {
		$this->assertSame( $post_id, (int) $this->task( $this->last_task )->post_id );

		return $this->last_task;
	}

	/**
	 * The SEO meta writer in use.
	 */
	private function writer(): SeoMetaWriter {
		return Plugin::instance()->container()->get( SeoMetaWriter::class );
	}
}
