<?php
/**
 * SEO fields to Yoast, Rank Math or EditorialOrbit meta (M1-T88, EO-WF-029, R37).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Seo;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use EditorialOrbit\Core\Seo\SeoMetaWriter;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * The meta keys of each plugin, the fallback's JSON Open Graph value, and clearing only keys
 * EditorialOrbit wrote.
 *
 * @covers TC-WF-029b
 * @covers TC-WF-029c
 * @covers TC-WF-029d
 */
final class SeoMetaWriterTest extends TestCase {

	/**
	 * Post meta of post 5.
	 *
	 * @var array<string, mixed>
	 */
	private array $meta = array();

	/**
	 * Every SEO field.
	 *
	 * @var array<string, mixed>
	 */
	private const SEO = array(
		'title'         => 'Pricing explained',
		'description'   => 'All about pricing.',
		'focus_keyword' => 'pricing',
		'canonical'     => 'https://example.com/pricing',
		'og'            => array(
			'title'       => 'OG title',
			'description' => 'OG description',
			'image_id'    => 12,
		),
	);

	protected function set_up(): void {
		parent::set_up();
		Functions\when( 'wp_slash' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( static fn( $value, int $flags = 0 ) => json_encode( $value, $flags ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- test stand-in.
		Functions\when( 'wp_get_attachment_image_url' )->justReturn( 'https://example.com/og.jpg' );
		Functions\when( 'get_post_meta' )->alias( fn( int $id, string $key ) => $this->meta[ $key ] ?? '' );
		Functions\when( 'update_post_meta' )->alias(
			function ( int $id, string $key, $value ): bool {
				$this->meta[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_post_meta' )->alias(
			function ( int $id, string $key ): bool {
				unset( $this->meta[ $key ] );
				return true;
			}
		);
	}

	public function test_yoast_keys(): void {
		$result = ( new SeoMetaWriter( static fn(): string => 'yoast' ) )->write( 5, self::SEO );

		$this->assertSame( 'yoast', $result['plugin'] );
		$this->assertSame( 'Pricing explained', $this->meta['_yoast_wpseo_title'] );
		$this->assertSame( 'All about pricing.', $this->meta['_yoast_wpseo_metadesc'] );
		$this->assertSame( 'pricing', $this->meta['_yoast_wpseo_focuskw'] );
		$this->assertSame( 'https://example.com/pricing', $this->meta['_yoast_wpseo_canonical'] );
		$this->assertSame( 'OG title', $this->meta['_yoast_wpseo_opengraph-title'] );
		$this->assertSame( 'OG description', $this->meta['_yoast_wpseo_opengraph-description'] );
		$this->assertSame( 'https://example.com/og.jpg', $this->meta['_yoast_wpseo_opengraph-image'] );
		$this->assertSame( '12', $this->meta['_yoast_wpseo_opengraph-image-id'] );
		$this->assertArrayNotHasKey( '_eorb_seo_title', $this->meta );
		$this->assertCount( 8, $this->meta[ SeoMetaWriter::WRITTEN_META ] );
	}

	public function test_rank_math_keys(): void {
		( new SeoMetaWriter( static fn(): string => 'rank_math' ) )->write( 5, self::SEO );

		$this->assertSame( 'Pricing explained', $this->meta['rank_math_title'] );
		$this->assertSame( 'All about pricing.', $this->meta['rank_math_description'] );
		$this->assertSame( 'pricing', $this->meta['rank_math_focus_keyword'] );
		$this->assertSame( 'https://example.com/pricing', $this->meta['rank_math_canonical_url'] );
		$this->assertSame( 'OG title', $this->meta['rank_math_facebook_title'] );
		$this->assertSame( '12', $this->meta['rank_math_facebook_image_id'] );
		$this->assertArrayNotHasKey( '_yoast_wpseo_title', $this->meta );
	}

	public function test_neither_plugin_writes_editorialorbit_meta(): void {
		( new SeoMetaWriter( static fn(): string => 'eo' ) )->write( 5, self::SEO );

		$this->assertSame( 'Pricing explained', $this->meta['_eorb_seo_title'] );
		$this->assertSame( 'All about pricing.', $this->meta['_eorb_seo_description'] );
		$this->assertSame( 'pricing', $this->meta['_eorb_seo_focus_keyword'] );
		$this->assertSame( 'https://example.com/pricing', $this->meta['_eorb_canonical'] );
		$this->assertSame(
			array(
				'title'       => 'OG title',
				'description' => 'OG description',
				'image_id'    => 12,
			),
			json_decode( (string) $this->meta['_eorb_og'], true )
		);
	}

	public function test_emptied_field_clears_only_keys_editorialorbit_wrote(): void {
		$writer = new SeoMetaWriter( static fn(): string => 'yoast' );
		$writer->write( 5, array( 'title' => 'Ours' ) );
		$this->meta['_yoast_wpseo_metadesc'] = 'Set by hand in Yoast';

		$writer->write( 5, array( 'focus_keyword' => 'kw' ) );

		$this->assertArrayNotHasKey( '_yoast_wpseo_title', $this->meta, 'Ours, emptied: removed.' );
		$this->assertSame( 'Set by hand in Yoast', $this->meta['_yoast_wpseo_metadesc'], 'Not ours: kept.' );
		$this->assertSame( array( '_yoast_wpseo_focuskw' ), $this->meta[ SeoMetaWriter::WRITTEN_META ] );

		$writer->write( 5, array() );
		$this->assertArrayNotHasKey( SeoMetaWriter::WRITTEN_META, $this->meta );
		$this->assertArrayNotHasKey( '_yoast_wpseo_focuskw', $this->meta );
	}

	public function test_meta_map_filter(): void {
		Filters\expectApplied( 'eorb_seo_meta_map' )->once()->with( \Mockery::type( 'array' ), 'eo' )->andReturnUsing(
			static fn( array $map ): array => array( 'title' => '_custom_title' ) + $map
		);

		( new SeoMetaWriter( static fn(): string => 'eo' ) )->write( 5, array( 'title' => 'T' ) );

		$this->assertSame( 'T', $this->meta['_custom_title'] );
	}

	public function test_detection_defaults_to_editorialorbit_meta(): void {
		$this->assertSame( 'eo', ( new SeoMetaWriter( static fn(): string => 'unknown' ) )->plugin() );
		if ( ! defined( 'WPSEO_VERSION' ) && ! defined( 'RANK_MATH_VERSION' ) ) {
			$this->assertSame( 'eo', SeoMetaWriter::detect() );
		}
	}
}
