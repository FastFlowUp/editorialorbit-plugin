<?php
/**
 * Server-side validation of editor docs (M1-T78, EO-WF-024).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\Workflows\Editor;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Workflows\Editor\DocSchema;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * Unknown nodes, marks and attributes, broken shapes and docs over 2 MB are refused with
 * `400 eorb_invalid_doc`.
 *
 * @covers TC-WF-024h
 */
final class DocSchemaTest extends TestCase {

	protected function set_up(): void {
		parent::set_up();
		Functions\stubTranslationFunctions();
	}

	/**
	 * Every fixture of the core schema validates (the custom-node one doesn't).
	 */
	public function test_fixtures_of_supported_nodes_validate(): void {
		$schema = new DocSchema();
		foreach ( (array) glob( dirname( __DIR__, 5 ) . '/fixtures/content/*.json' ) as $file ) {
			if ( str_contains( (string) $file, 'custom-node' ) ) {
				continue;
			}
			$doc = json_decode( (string) file_get_contents( (string) $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local fixture.
			$this->assertIsArray( $schema->validate( $doc ), (string) $file );
		}
	}

	public function test_unknown_node_is_refused_with_its_path(): void {
		$error = $this->refusal(
			array(
				'type'    => 'doc',
				'content' => array(
					array( 'type' => 'paragraph' ),
					array( 'type' => 'callout' ),
				),
			)
		);

		$this->assertSame( 'eorb_invalid_doc', $error->error_code() );
		$this->assertSame( 400, $error->status() );
		$data = self::data( $error );
		$this->assertSame( 'schema', $data['reason'] );
		$this->assertSame( 'doc.content[1]', $data['path'] );
	}

	public function test_doc_over_two_megabytes_is_refused(): void {
		$text  = str_repeat( 'a', 1024 * 1024 );
		$error = $this->refusal(
			array(
				'type'    => 'doc',
				'content' => array(
					array(
						'type'    => 'paragraph',
						'content' => array(
							array(
								'type' => 'text',
								'text' => $text,
							),
							array(
								'type' => 'text',
								'text' => $text . 'b',
							),
						),
					),
				),
			)
		);

		$this->assertSame( 'too_large', self::data( $error )['reason'] );
	}

	/**
	 * Shapes the schema refuses.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public static function bad_docs(): array {
		$text = array(
			'type' => 'text',
			'text' => 'x',
		);

		return array(
			'not a doc root'         => array( array( 'type' => 'paragraph' ) ),
			'unknown mark'           => array( self::para( array( $text + array( 'marks' => array( array( 'type' => 'blink' ) ) ) ) ) ),
			'unknown attribute'      => array(
				self::wrap(
					array(
						'type'  => 'heading',
						'attrs' => array( 'colour' => 'red' ),
					)
				),
			),
			'wrong attribute type'   => array(
				self::wrap(
					array(
						'type'  => 'heading',
						'attrs' => array( 'level' => 'two' ),
					)
				),
			),
			'text at block level'    => array( self::wrap( $text ) ),
			'block inside inline'    => array( self::para( array( array( 'type' => 'paragraph' ) ) ) ),
			'empty text'             => array(
				self::para(
					array(
						array(
							'type' => 'text',
							'text' => '',
						),
					)
				),
			),
			'marks on a paragraph'   => array(
				self::wrap(
					array(
						'type'  => 'paragraph',
						'marks' => array( array( 'type' => 'bold' ) ),
					)
				),
			),
			'unknown key'            => array(
				self::wrap(
					array(
						'type' => 'paragraph',
						'html' => '<p>',
					)
				),
			),
			'content not a list'     => array(
				self::wrap(
					array(
						'type'    => 'paragraph',
						'content' => array( 'a' => $text ),
					)
				),
			),
			'list item outside list' => array( self::wrap( array( 'type' => 'listItem' ) ) ),
			'children of an image'   => array(
				self::wrap(
					array(
						'type'    => 'image',
						'content' => array( $text ),
					)
				),
			),
			'marks in a code block'  => array(
				self::wrap(
					array(
						'type'    => 'codeBlock',
						'content' => array( $text + array( 'marks' => array( array( 'type' => 'bold' ) ) ) ),
					)
				),
			),
			'not json'               => array( '{"type":"doc",' ),
		);
	}

	/**
	 * Bad shapes are refused.
	 *
	 * @dataProvider bad_docs
	 * @param mixed $doc Doc.
	 */
	public function test_bad_shapes_are_refused( $doc ): void {
		$this->assertSame( 'eorb_invalid_doc', $this->refusal( $doc )->error_code() );
	}

	public function test_valid_doc_is_normalised(): void {
		$doc = ( new DocSchema() )->validate(
			'{"type":"doc","attrs":{},"content":[{"type":"paragraph","attrs":{},"content":[{"type":"text","marks":[],"text":"Hi"}]}]}'
		);

		$this->assertSame(
			array(
				'type'    => 'doc',
				'content' => array(
					array(
						'type'    => 'paragraph',
						'content' => array(
							array(
								'type' => 'text',
								'text' => 'Hi',
							),
						),
					),
				),
			),
			$doc
		);
	}

	public function test_filter_can_add_a_node(): void {
		Filters\expectApplied( 'eorb_editor_schema' )->once()->andReturnUsing(
			static function ( array $schema ): array {
				$schema['nodes']['callout'] = array(
					'group'   => 'block',
					'content' => 'block',
					'attrs'   => array(),
				);
				return $schema;
			}
		);

		$doc = ( new DocSchema() )->validate( self::wrap( array( 'type' => 'callout' ) ) );

		$this->assertSame( 'callout', $doc['content'][0]['type'] );
	}

	public function test_canonical_json_sorts_keys_and_counts(): void {
		$doc = array(
			'type'    => 'doc',
			'content' => array(
				array(
					'content' => array(
						array(
							'type'  => 'text',
							'text'  => 'Two words',
							'marks' => array(
								array(
									'type'  => 'eoInsertion',
									'attrs' => array( 'mark_id' => 's1' ),
								),
							),
						),
					),
					'type'    => 'paragraph',
				),
			),
		);

		$this->assertSame( '{"content":[{"content":[{"marks":[{"attrs":{"mark_id":"s1"},"type":"eoInsertion"}],"text":"Two words","type":"text"}],"type":"paragraph"}],"type":"doc"}', DocSchema::canonical( $doc ) );
		$this->assertSame( 2, DocSchema::word_count( $doc ) );
		$this->assertSame( 1, DocSchema::open_suggestions( $doc ) );
	}

	/**
	 * Validate and return the refusal.
	 *
	 * @param mixed $doc Doc.
	 */
	private function refusal( $doc ): RestError {
		try {
			( new DocSchema() )->validate( $doc );
		} catch ( RestError $error ) {
			return $error;
		}

		$this->fail( 'The doc was accepted.' );
	}

	/**
	 * The extra data of an error.
	 *
	 * @param RestError $error Error.
	 * @return array<string, mixed>
	 */
	private static function data( RestError $error ): array {
		$property = new \ReflectionProperty( RestError::class, 'data' );
		$data     = $property->getValue( $error );

		return is_array( $data ) ? $data : array();
	}

	/**
	 * A doc with one block.
	 *
	 * @param array<string, mixed> $block Block.
	 * @return array<string, mixed>
	 */
	private static function wrap( array $block ): array {
		return array(
			'type'    => 'doc',
			'content' => array( $block ),
		);
	}

	/**
	 * A doc with one paragraph holding inline nodes.
	 *
	 * @param list<array<string, mixed>> $inline Inline nodes.
	 * @return array<string, mixed>
	 */
	private static function para( array $inline ): array {
		return self::wrap(
			array(
				'type'    => 'paragraph',
				'content' => $inline,
			)
		);
	}
}
