<?php
/**
 * The built-in checklist rules (M1-T45).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\Workflows;

use Brain\Monkey\Functions;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistOutcome;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistRegistry;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistSubject;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistFeature;
use EditorialOrbit\Modules\Workflows\Checklist\Rules\ExcerptRule;
use EditorialOrbit\Modules\Workflows\Checklist\Rules\FeaturedImageAltRule;
use EditorialOrbit\Modules\Workflows\Checklist\Rules\FeaturedImageRule;
use EditorialOrbit\Modules\Workflows\Checklist\Rules\FocusKeywordRule;
use EditorialOrbit\Modules\Workflows\Checklist\Rules\ImageAltRule;
use EditorialOrbit\Modules\Workflows\Checklist\Rules\WordCountRule;
use EditorialOrbit\Tests\Unit\TestCase;
use InvalidArgumentException;

/**
 * Each rule passes or fails on the editor's doc and on post HTML.
 *
 * @covers \EditorialOrbit\Modules\Workflows\Checklist\Rules\WordCountRule
 * @covers \EditorialOrbit\Modules\Workflows\Checklist\Rules\ImageAltRule
 * @covers \EditorialOrbit\Modules\Workflows\Checklist\ChecklistRegistry
 * @covers TC-WF-015
 * @covers TC-WF-015f
 */
final class ChecklistRulesTest extends TestCase {

	protected function set_up(): void {
		parent::set_up();
		Functions\stubTranslationFunctions();
		Functions\when( 'number_format_i18n' )->alias( static fn( $n ): string => number_format( (float) $n ) );
		Functions\when( '_n' )->alias( static fn( string $one, string $many, int $n ): string => 1 === $n ? $one : $many );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( string $html ): string => trim( strip_tags( $html ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- the fake of wp_strip_all_tags().
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
	}

	public function test_word_count_arguments_are_checked(): void {
		$rule = new WordCountRule();

		$this->assertSame(
			array(
				'min' => 600,
				'max' => 2000,
			),
			$rule->clean_args(
				array(
					'min' => '600',
					'max' => 2000,
				)
			)
		);
		$this->assertSame(
			array( 'min' => 300 ),
			$rule->clean_args(
				array(
					'min' => 300,
					'max' => '',
				)
			)
		);
		$this->assertSame(
			'Between 600 and 2,000 words',
			$rule->label(
				array(
					'min' => 600,
					'max' => 2000,
				)
			)
		);
		$this->assertSame( 'At least 300 words', $rule->label( array( 'min' => 300 ) ) );

		foreach ( array(
			array(),
			array(
				'min' => 10,
				'max' => 5,
			),
			array( 'min' => -1 ),
			array( 'max' => 1.5 ),
			array( 'min' => 'many' ),
		) as $bad ) {
			try {
				$rule->clean_args( $bad );
				$this->fail( 'Accepted ' . wp_json_encode( $bad ) );
			} catch ( InvalidArgumentException $error ) {
				$this->assertNotSame( '', $error->getMessage() );
			}
		}
	}

	public function test_word_count_reads_the_doc_and_html(): void {
		$rule = new WordCountRule();
		$doc  = self::subject( self::doc( array( self::paragraph( 'one two three four' ) ) ) );

		$this->assertSame( ChecklistOutcome::FAIL, $rule->evaluate( $doc, array( 'min' => 5 ) )->status );
		$this->assertSame( '4 words. Add 1 more.', $rule->evaluate( $doc, array( 'min' => 5 ) )->detail );
		$this->assertSame(
			ChecklistOutcome::PASS,
			$rule->evaluate(
				$doc,
				array(
					'min' => 4,
					'max' => 4,
				)
			)->status
		);
		$this->assertSame( '4 words. Remove 1.', $rule->evaluate( $doc, array( 'max' => 3 ) )->detail );

		$html = new ChecklistSubject( null, null, '<p>one <b>two</b></p><p>three</p>' );
		$this->assertTrue( $rule->evaluate( $html, array( 'min' => 3 ) )->passed() );
	}

	public function test_every_image_needs_alt_text(): void {
		$rule = new ImageAltRule();
		$with = self::subject( self::doc( array( self::image( 'a.jpg', 'A chart' ), self::image( 'b.jpg', ' ' ) ) ) );

		$outcome = $rule->evaluate( $with, array() );
		$this->assertFalse( $outcome->passed() );
		$this->assertStringStartsWith( '1 image has no description.', $outcome->detail );

		$this->assertTrue( $rule->evaluate( self::subject( self::doc( array( self::image( 'a.jpg', 'A chart' ) ) ) ), array() )->passed() );
		$this->assertFalse( $rule->evaluate( new ChecklistSubject( null, null, '<img src="x.jpg"><img src="y.jpg" alt="Y">' ), array() )->passed() );
		$this->assertTrue( $rule->evaluate( new ChecklistSubject( null, null, '<img src="y.jpg" alt=\'Y\'>' ), array() )->passed() );
	}

	public function test_featured_image_rules(): void {
		$none    = self::subject( self::doc( array() ) );
		$no_alt  = new ChecklistSubject( null, self::doc( array() ), null, '', '', '', '', 12, '' );
		$with_it = new ChecklistSubject( null, self::doc( array() ), null, '', '', '', '', 12, 'Team photo' );

		$this->assertFalse( ( new FeaturedImageRule() )->evaluate( $none, array() )->passed() );
		$this->assertTrue( ( new FeaturedImageRule() )->evaluate( $no_alt, array() )->passed() );
		// No image passes "has alt text": combine both rules to require an image with alt text.
		$this->assertTrue( ( new FeaturedImageAltRule() )->evaluate( $none, array() )->passed() );
		$this->assertFalse( ( new FeaturedImageAltRule() )->evaluate( $no_alt, array() )->passed() );
		$this->assertTrue( ( new FeaturedImageAltRule() )->evaluate( $with_it, array() )->passed() );
	}

	public function test_excerpt_or_description(): void {
		$rule = new ExcerptRule();

		$this->assertFalse( $rule->evaluate( self::subject( self::doc( array() ) ), array() )->passed() );
		$this->assertTrue( $rule->evaluate( new ChecklistSubject( null, null, '', '', 'Short summary' ), array() )->passed() );
		$this->assertTrue( $rule->evaluate( new ChecklistSubject( null, null, '', '', '', 'Meta description' ), array() )->passed() );
	}

	/**
	 * Without Yoast SEO or Rank Math the focus keyword rule is skipped and never blocks.
	 */
	public function test_focus_keyword_is_skipped_without_an_seo_plugin(): void {
		Functions\when( 'apply_filters' )->alias( static fn( string $hook, $value ) => 'eorb_checklist_rules' === $hook ? ChecklistFeature::RULES : $value );
		$registry = new ChecklistRegistry();
		$config   = array(
			array(
				'rule' => 'focus_keyword',
				'mode' => 'blocking',
				'when' => 'before_publish',
				'args' => array(),
			),
		);

		$this->assertFalse( ( new FocusKeywordRule() )->available() );
		$results = $registry->evaluate( $config, self::subject( self::doc( array() ) ) );
		$this->assertCount( 1, $results );
		$this->assertSame( 'skipped', $results[0]['status'] );
		$this->assertTrue( $results[0]['passed'] );
		$this->assertSame( array(), ChecklistRegistry::failing( $results, 'blocking' ) );
	}

	public function test_registry_cleans_a_checklist(): void {
		Functions\when( 'apply_filters' )->alias( static fn( string $hook, $value ) => 'eorb_checklist_rules' === $hook ? ChecklistFeature::RULES : $value );
		$registry = new ChecklistRegistry();

		$this->assertSame(
			array(
				array(
					'rule' => 'featured_image',
					'mode' => 'blocking',
					'when' => 'before_publish',
					'args' => array(),
				),
				array(
					'rule' => 'word_count',
					'mode' => 'advisory',
					'when' => 'before_approval',
					'args' => array( 'min' => 600 ),
				),
			),
			$registry->clean(
				array(
					array(
						'rule' => 'featured_image',
						'mode' => 'blocking',
						'when' => 'before_publish',
						'args' => array( 'ignored' => true ),
					),
					array(
						'rule' => 'word_count',
						'mode' => 'advisory',
						'args' => array( 'min' => 600 ),
					),
				)
			)
		);

		$bad = array(
			array( array( 'rule' => 'nope' ) ),
			array(
				array(
					'rule' => 'excerpt',
					'mode' => 'sometimes',
				),
			),
			array(
				array(
					'rule' => 'excerpt',
					'when' => 'later',
				),
			),
			array( array( 'rule' => 'excerpt' ), array( 'rule' => 'excerpt' ) ),
			array( 'rule' => 'excerpt' ),
		);
		foreach ( $bad as $sent ) {
			try {
				$registry->clean( $sent );
				$this->fail( 'Accepted ' . wp_json_encode( $sent ) );
			} catch ( InvalidArgumentException $error ) {
				$this->assertNotSame( '', $error->getMessage() );
			}
		}
	}

	/**
	 * A subject on a doc.
	 *
	 * @param array<string, mixed> $doc Doc.
	 */
	private static function subject( array $doc ): ChecklistSubject {
		return new ChecklistSubject( null, $doc, null );
	}

	/**
	 * A doc.
	 *
	 * @param list<array<string, mixed>> $content Blocks.
	 * @return array<string, mixed>
	 */
	private static function doc( array $content ): array {
		return array(
			'type'    => 'doc',
			'content' => $content,
		);
	}

	/**
	 * A paragraph.
	 *
	 * @param string $text Text.
	 * @return array<string, mixed>
	 */
	private static function paragraph( string $text ): array {
		return array(
			'type'    => 'paragraph',
			'content' => array(
				array(
					'type' => 'text',
					'text' => $text,
				),
			),
		);
	}

	/**
	 * An image block.
	 *
	 * @param string $src Source.
	 * @param string $alt Alt text.
	 * @return array<string, mixed>
	 */
	private static function image( string $src, string $alt ): array {
		return array(
			'type'  => 'image',
			'attrs' => array(
				'src' => $src,
				'alt' => $alt,
			),
		);
	}
}
