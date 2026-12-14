<?php
/**
 * JSON Schemas of protocol v1 and the validator (M2-T25).
 *
 * @package EditorialOrbit\ConnectorCore\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Tests\Unit;

use EditorialOrbit\ConnectorCore\Schema\Documents;
use EditorialOrbit\ConnectorCore\Schema\Schemas;

/**
 * The §6 example validates; missing required fields, wrong enums and bad formats don't; unknown
 * fields are allowed (additive changes). The generated Documents class matches schemas/v1.
 *
 * @covers TC-HUB-002h
 */
final class SchemaTest extends TestCase {

	/**
	 * The connector-protocol.md §6 example payload.
	 *
	 * @return array<string, mixed>
	 */
	public static function publication(): array {
		return array(
			'remote_id'      => 'pt_01HZX',
			'master_task_id' => 'task_42',
			'post_type'      => 'post',
			'title'          => 'Q4 pricing explainer',
			'slug'           => 'q4-pricing-explainer',
			'content_html'   => '<!-- wp:paragraph --><p>Tiers</p><!-- /wp:paragraph -->',
			'excerpt'        => 'How the new tiers work.',
			'author'         => array( 'remote_user_id' => 7 ),
			'terms'          => array(
				'category' => array( 4 ),
				'post_tag' => array( 'tiers' ),
			),
			'featured_image' => array(
				'mode'                 => 'sideload',
				'master_attachment_id' => 812,
				'url'                  => 'https://cdn.lumen.test/pricing.jpg',
				'sha256'               => str_repeat( 'b', 64 ),
				'mime'                 => 'image/jpeg',
				'width'                => 2400,
				'height'               => 1500,
				'alt'                  => 'Pricing tiers chart',
				'caption'              => 'The three new tiers',
				'overridden'           => false,
				'sources'              => array(
					array(
						'mime' => 'image/webp',
						'url'  => 'https://cdn.lumen.test/pricing.webp',
					),
				),
			),
			'media_mode'     => 'sideload',
			'seo'            => array(
				'title'         => 'Pricing',
				'description'   => 'How the tiers work',
				'focus_keyword' => 'pricing',
				'canonical'     => 'https://emea.lumen.com/q4-pricing/',
				'noindex'       => false,
				'og'            => array(
					'title'        => 'Pricing',
					'description'  => 'Tiers',
					'image'        => 'https://cdn.lumen.test/pricing-1200x630.jpg',
					'image_width'  => 1200,
					'image_height' => 630,
					'image_alt'    => 'Pricing tiers chart',
					'image_sha256' => str_repeat( 'c', 64 ),
				),
			),
			'fields'         => array(
				'acf'  => array( 'field_abc123' => 'EMEA' ),
				'meta' => array( 'subtitle' => 'Sub' ),
			),
			'status'         => 'publish',
			'schedule'       => '2026-11-12T09:00:00Z',
			'approval'       => array(
				'approved_by' => 'Sam (master)',
				'approved_at' => '2026-11-10T15:02:00Z',
			),
			'content_hash'   => str_repeat( 'd', 64 ),
		);
	}

	public function test_protocol_example_validates_and_unknown_fields_are_ignored(): void {
		$this->assertSame( array(), Schemas::validate( 'publication', self::publication() ) );
		$this->assertSame( array(), Schemas::validate( 'publication', self::publication() + array( 'added_in_a_later_version' => array( 1, 2 ) ) ) );
	}

	public function test_missing_title_and_bad_values_are_reported_by_path(): void {
		$payload = self::publication();
		unset( $payload['title'] );
		$payload['status']       = 'scheduled';
		$payload['post_type']    = 'Not A Type';
		$payload['content_hash'] = 'short';
		$payload['schedule']     = 'tomorrow';

		$paths = array_column( Schemas::validate( 'publication', $payload ), 'path' );
		sort( $paths );

		$this->assertSame( array( '/content_hash', '/post_type', '/schedule', '/status', '/title' ), $paths );
	}

	public function test_featured_image_may_be_null_but_not_a_string(): void {
		$payload                   = self::publication();
		$payload['featured_image'] = null;
		$this->assertSame( array(), Schemas::validate( 'publication', $payload ) );

		$payload['featured_image'] = 'https://cdn.lumen.test/x.jpg';
		$this->assertNotSame( array(), Schemas::validate( 'publication', $payload ) );
	}

	public function test_empty_object_counts_as_an_object(): void {
		$this->assertSame( array(), Schemas::validate( 'revoke', array() ) );
		$this->assertSame( array( '/winner' ), array_column( Schemas::validate( 'resolve', array() ), 'path' ) );
	}

	public function test_generated_documents_match_the_json_files(): void {
		$files = glob( dirname( __DIR__, 3 ) . '/schemas/v1/*.json' );
		$this->assertNotEmpty( $files );

		$documents = Documents::all();
		$this->assertCount( count( (array) $files ), $documents );
		foreach ( (array) $files as $file ) {
			$name = basename( $file, '.json' );
			$this->assertArrayHasKey( $name, $documents, 'Run php bin/build-schemas.php' );
			$this->assertSame( json_decode( (string) file_get_contents( $file ), true ), json_decode( $documents[ $name ], true ), $name . ' is stale: run php bin/build-schemas.php' );
		}
	}
}
