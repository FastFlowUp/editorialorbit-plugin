<?php
/**
 * Rules on steps and reviewers: the evaluator (M1-T116, EO-WF-037).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\Workflows;

use Brain\Monkey\Functions;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Workflows\Templates\Step;
use EditorialOrbit\Modules\Workflows\MultiStepEngine;
use EditorialOrbit\Modules\Workflows\Rules\ConditionEvaluator;
use EditorialOrbit\Modules\Workflows\Rules\RuleCatalog;
use EditorialOrbit\Modules\Workflows\Rules\RuleOutcome;
use EditorialOrbit\Modules\Workflows\Rules\RuleShape;
use EditorialOrbit\Modules\Workflows\Rules\StepRules;
use EditorialOrbit\Modules\Workflows\Rules\TaskFacts;
use EditorialOrbit\Modules\Workflows\Rules\TaskFactsReader;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * Fixture (wf.md): label type "Content type" (`content_type`) with "Product claims" and
 * "Opinion"; category 7 "Sponsored"; campaign 3 "Q4 Product Launch" with sub-campaign 8;
 * content types post and page; custom field `target_market` (text) and `is_paid` (checkbox);
 * site 2 "EMEA". Label "deleted-label", category 99, campaign 77 and field `old_field` were
 * deleted.
 *
 * @covers \EditorialOrbit\Modules\Workflows\Rules\ConditionEvaluator
 * @covers \EditorialOrbit\Modules\Workflows\Rules\RuleShape
 * @covers \EditorialOrbit\Modules\Workflows\Rules\RuleOutcome
 * @covers TC-WF-037i
 */
final class ConditionEvaluatorTest extends TestCase {

	protected function set_up(): void {
		parent::set_up();
		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		Functions\when( 'sanitize_key' )->alias( static fn( $key ): string => strtolower( (string) preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $key ) ) );
		Functions\when( 'sanitize_title' )->alias( static fn( $title ): string => strtolower( trim( (string) preg_replace( '/[^a-zA-Z0-9]+/', '-', (string) $title ), '-' ) ) );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $text ): string => trim( (string) $text ) );
	}

	/**
	 * Every operator on every field type: `[field, key, op, value, expected]` against the
	 * fixture task (true = matches, false = doesn't, null = can't be checked).
	 *
	 * @return array<string, array{0: string, 1: string|null, 2: string, 3: mixed, 4: bool|null}>
	 */
	public static function truth_table(): array {
		return array(
			'label is (has it)'             => array( 'label', 'content_type', 'is', 'product-claims', true ),
			'label is (has not)'            => array( 'label', 'content_type', 'is', 'opinion', false ),
			'label is_not (has it)'         => array( 'label', 'content_type', 'is_not', 'product-claims', false ),
			'label is_not (has not)'        => array( 'label', 'content_type', 'is_not', 'opinion', true ),
			'label in (one of them)'        => array( 'label', 'content_type', 'in', array( 'opinion', 'product-claims' ), true ),
			'label in (none)'               => array( 'label', 'content_type', 'in', array( 'opinion' ), false ),
			'label set'                     => array( 'label', 'content_type', 'set', null, true ),
			'label set (other type empty)'  => array( 'label', 'region', 'set', null, false ),
			'label deleted value'           => array( 'label', 'content_type', 'is', 'deleted-label', null ),
			'label deleted value, in'       => array( 'label', 'content_type', 'in', array( 'deleted-label', 'product-claims' ), true ),
			'label deleted value, in, miss' => array( 'label', 'content_type', 'in', array( 'deleted-label', 'opinion' ), null ),
			'label deleted type'            => array( 'label', 'gone_type', 'set', null, null ),
			'category is'                   => array( 'category', null, 'is', 7, true ),
			'category is_not'               => array( 'category', null, 'is_not', 7, false ),
			'category in'                   => array( 'category', null, 'in', array( 5, 7 ), true ),
			'category set'                  => array( 'category', null, 'set', null, true ),
			'category deleted'              => array( 'category', null, 'is', 99, null ),
			'campaign is (sub-campaign)'    => array( 'campaign', null, 'is', 3, true ),
			'campaign is (the sub itself)'  => array( 'campaign', null, 'is', 8, true ),
			'campaign is_not'               => array( 'campaign', null, 'is_not', 3, false ),
			'campaign in (other)'           => array( 'campaign', null, 'in', array( 4 ), false ),
			'campaign set'                  => array( 'campaign', null, 'set', null, true ),
			'campaign deleted'              => array( 'campaign', null, 'is', 77, null ),
			'post type is'                  => array( 'post_type', null, 'is', 'post', true ),
			'post type is_not'              => array( 'post_type', null, 'is_not', 'post', false ),
			'post type in'                  => array( 'post_type', null, 'in', array( 'page' ), false ),
			'post type set'                 => array( 'post_type', null, 'set', null, true ),
			'field is'                      => array( 'field', 'target_market', 'is', 'EMEA', true ),
			'field is_not'                  => array( 'field', 'target_market', 'is_not', 'EMEA', false ),
			'field in'                      => array( 'field', 'target_market', 'in', array( 'APAC', 'EMEA' ), true ),
			'field set'                     => array( 'field', 'target_market', 'set', null, true ),
			'checkbox is true'              => array( 'field', 'is_paid', 'is', true, true ),
			'checkbox set'                  => array( 'field', 'is_paid', 'set', null, true ),
			'field deleted'                 => array( 'field', 'old_field', 'set', null, null ),
			'site is'                       => array( 'site', null, 'is', 2, true ),
			'site is_not'                   => array( 'site', null, 'is_not', 2, false ),
			'site in'                       => array( 'site', null, 'in', array( 2 ), true ),
			'site set'                      => array( 'site', null, 'set', null, true ),
		);
	}

	/**
	 * Each condition alone.
	 *
	 * @dataProvider truth_table
	 *
	 * @param string      $field    Field.
	 * @param string|null $key      Key.
	 * @param string      $op       Operator.
	 * @param mixed       $value    Value.
	 * @param bool|null   $expected Expected.
	 */
	public function test_truth_table( string $field, ?string $key, string $op, $value, ?bool $expected ): void {
		$rule = self::rule( 'all', array( self::condition( $field, $key, $op, $value ) ) );
		$this->assertNotNull( RuleShape::read( $rule ), 'The fixture rule has a valid shape.' );

		$outcome = self::evaluator()->evaluate( $rule, self::facts() );
		$this->assertSame(
			null === $expected ? RuleOutcome::UNKNOWN : ( $expected ? RuleOutcome::APPLIES : RuleOutcome::SKIPPED ),
			$outcome->result
		);
		$this->assertSame( false !== $expected, $outcome->applies_to_task(), 'Only a rule that didn\'t match skips.' );
	}

	public function test_all_of_needs_every_condition_and_names_the_first_failure(): void {
		$label    = self::condition( 'label', 'content_type', 'is', 'product-claims' );
		$category = self::condition( 'category', null, 'is', 7 );
		$opinion  = self::condition( 'label', 'content_type', 'is', 'opinion' );
		$page     = self::condition( 'post_type', null, 'is', 'page' );

		$this->assertSame( RuleOutcome::APPLIES, self::evaluator()->evaluate( self::rule( 'all', array( $label, $category ) ), self::facts() )->result );

		$skipped = self::evaluator()->evaluate( self::rule( 'all', array( $label, $opinion, $page ) ), self::facts() );
		$this->assertSame( RuleOutcome::SKIPPED, $skipped->result );
		$this->assertSame( "Rule didn't match: Content type isn't Opinion", $skipped->reason );
		$this->assertFalse( $skipped->applies_to_task() );
	}

	public function test_any_of_needs_one_condition_and_names_every_failure(): void {
		$label   = self::condition( 'label', 'content_type', 'is', 'product-claims' );
		$opinion = self::condition( 'label', 'content_type', 'is', 'opinion' );
		$page    = self::condition( 'post_type', null, 'is', 'page' );

		$this->assertSame( RuleOutcome::APPLIES, self::evaluator()->evaluate( self::rule( 'any', array( $opinion, $label ) ), self::facts() )->result );

		$skipped = self::evaluator()->evaluate( self::rule( 'any', array( $opinion, $page ) ), self::facts() );
		$this->assertSame( RuleOutcome::SKIPPED, $skipped->result );
		$this->assertSame( "Rule didn't match: Content type isn't Opinion and Content type isn't Page", $skipped->reason );
	}

	/**
	 * A condition that can't be checked makes the rule apply (fail closed), unless "any of"
	 * already matched.
	 */
	public function test_unknown_fails_closed(): void {
		$deleted = self::condition( 'category', null, 'is', 99 );
		$opinion = self::condition( 'label', 'content_type', 'is', 'opinion' );
		$label   = self::condition( 'label', 'content_type', 'is', 'product-claims' );

		$all = self::evaluator()->evaluate( self::rule( 'all', array( $opinion, $deleted ) ), self::facts() );
		$this->assertSame( RuleOutcome::UNKNOWN, $all->result );
		$this->assertTrue( $all->applies_to_task() );
		$this->assertSame( array( 'category 99' ), $all->missing );

		$this->assertSame( RuleOutcome::APPLIES, self::evaluator()->evaluate( self::rule( 'any', array( $deleted, $label ) ), self::facts() )->result );
		$this->assertSame( RuleOutcome::UNKNOWN, self::evaluator()->evaluate( self::rule( 'any', array( $deleted, $opinion ) ), self::facts() )->result );

		// Sources that aren't available (no campaigns, fields or sites) can't be checked either.
		$bare = new TaskFacts( 'post' );
		$this->assertSame( RuleOutcome::UNKNOWN, self::evaluator()->evaluate( self::rule( 'all', array( self::condition( 'site', null, 'is', 2 ) ) ), $bare )->result );
		$this->assertSame( RuleOutcome::UNKNOWN, self::evaluator()->evaluate( self::rule( 'all', array( self::condition( 'campaign', null, 'set', null ) ) ), $bare )->result );

		// A stored rule that can't be read applies too.
		$this->assertSame( RuleOutcome::UNKNOWN, self::evaluator()->evaluate( array( 'match' => 'some' ), self::facts() )->result );

		$this->assertSame( array( 'category 99', 'label content_type deleted-label,opinion' ), self::evaluator()->problems( self::rule( 'all', array( $deleted, self::condition( 'label', 'content_type', 'in', array( 'deleted-label', 'opinion' ) ), $opinion ) ) ) );
		$this->assertSame( array(), self::evaluator()->problems( null ) );
	}

	public function test_no_rule_applies(): void {
		foreach ( array(
			null,
			array(),
			array(
				'match' => 'all',
				'rules' => array(),
			),
		) as $rule ) {
			$this->assertSame( RuleOutcome::APPLIES, self::evaluator()->evaluate( $rule, self::facts() )->result );
		}
	}

	public function test_reasons_for_each_operator(): void {
		$cases = array(
			"Rule didn't match: Category is Sponsored" => self::condition( 'category', null, 'is_not', 7 ),
			"Rule didn't match: Campaign isn't any of Q4 Product Launch" => self::condition( 'campaign', null, 'in', array( 3 ) ),
			"Rule didn't match: Region isn't set"      => self::condition( 'label', 'region', 'set', null ),
		);
		$facts = new TaskFacts( 'post', array(), array( 7 ), array(), array(), array() );
		foreach ( $cases as $reason => $condition ) {
			$this->assertSame( $reason, self::evaluator()->evaluate( self::rule( 'all', array( $condition ) ), $facts )->reason );
		}
	}

	public function test_shape_is_normalised_and_checked(): void {
		list( $rule, $error ) = RuleShape::check(
			array(
				'rules' => array(
					array(
						'field' => 'label',
						'key'   => 'Content_Type',
						'op'    => 'in',
						'value' => array( 'Product Claims', 'product-claims' ),
					),
					array(
						'field' => 'category',
						'op'    => 'is',
						'value' => '7',
					),
					array(
						'field' => 'post_type',
						'op'    => 'set',
						'value' => 'ignored',
					),
				),
			)
		);
		$this->assertNull( $error );
		$this->assertSame(
			array(
				'match' => 'all',
				'rules' => array(
					array(
						'field' => 'label',
						'key'   => 'content_type',
						'op'    => 'in',
						'value' => array( 'product-claims' ),
					),
					array(
						'field' => 'category',
						'key'   => null,
						'op'    => 'is',
						'value' => 7,
					),
					array(
						'field' => 'post_type',
						'key'   => null,
						'op'    => 'set',
						'value' => null,
					),
				),
			),
			$rule
		);

		$this->assertSame( array( null, null ), RuleShape::check( null ) );
		$this->assertSame( array( null, null ), RuleShape::check( array( 'rules' => array() ) ) );

		$six = array_fill( 0, RuleShape::MAX_CONDITIONS + 1, self::condition( 'post_type', null, 'is', 'post' ) );
		$bad = array(
			'not an object'  => 'label is x',
			'unknown match'  => array( 'match' => 'some' ),
			'six conditions' => array( 'rules' => $six ),
			'unknown field'  => array( 'rules' => array( self::condition( 'author', null, 'is', 'x' ) ) ),
			'unknown op'     => array( 'rules' => array( self::condition( 'post_type', null, 'contains', 'x' ) ) ),
			'label, no key'  => array( 'rules' => array( self::condition( 'label', null, 'is', 'x' ) ) ),
			'no value'       => array( 'rules' => array( self::condition( 'post_type', null, 'is', '' ) ) ),
			'bad id'         => array( 'rules' => array( self::condition( 'category', null, 'is', 'seven' ) ) ),
			'empty in'       => array( 'rules' => array( self::condition( 'category', null, 'in', array() ) ) ),
		);
		foreach ( $bad as $name => $value ) {
			list( $rule, $error ) = RuleShape::check( $value );
			$this->assertNull( $rule, $name );
			$this->assertIsString( $error, $name );
			$this->assertTrue( RuleShape::is_broken( $value ), $name );
		}
	}

	/**
	 * The engine passes over later steps whose rule doesn't match the task; without a task
	 * (or rules) every step counts. Snapshots: the rule comes from the Step of the run's own
	 * version (EO-WF-009).
	 *
	 * @covers \EditorialOrbit\Modules\Workflows\MultiStepEngine
	 * @covers \EditorialOrbit\Modules\Workflows\Rules\StepRules
	 * @covers TC-WF-037c
	 */
	public function test_engine_skips_steps_whose_rule_does_not_match(): void {
		$sponsored = self::rule( 'all', array( self::condition( 'category', null, 'is', 7 ) ) );
		$claims    = self::rule( 'all', array( self::condition( 'label', 'content_type', 'is', 'opinion' ) ) );
		$draft     = self::step( 1, 0, false, null );
		$legal     = self::step( 2, 1, true, $claims );
		$check     = self::step( 3, 2, false, $claims );
		$review    = self::step( 4, 3, true, $sponsored );
		$steps     = array( $draft, $legal, $check, $review );

		$reader = $this->createMock( TaskFactsReader::class );
		$reader->method( 'read' )->willReturn( self::facts() );
		$rules  = new StepRules( self::evaluator(), $reader );
		$engine = new MultiStepEngine( null, $rules );
		$task   = new Task( 1, 10, 'post', 'T', 'draft', null, null, 3, null, false, null, 9, false, false, false, 'ui', null, null, null, null, null, null, null, null, false, 0, 'auto', '2026-12-01 00:00:00', '2026-12-01 00:00:00' );

		$this->assertSame( $review, $engine->next_step( $steps, $draft, $task ) );
		$this->assertNull( $engine->next_step( $steps, $review, $task ) );
		$this->assertSame( $legal, $engine->next_step( $steps, $draft ), 'Without a task every step counts.' );
		$this->assertSame( $legal, ( new MultiStepEngine() )->next_step( $steps, $draft, $task ), 'Without rules every step counts.' );
		$this->assertTrue( $rules->step_applies( $draft, $task ) );
		$this->assertSame( "Rule didn't match: Content type isn't Opinion", $rules->step_outcome( $legal, $task )->reason );
	}

	/**
	 * The fixture task: Product claims, Sponsored, sub-campaign 8 of campaign 3, a post,
	 * target market EMEA, paid, published to EMEA.
	 */
	private static function facts(): TaskFacts {
		return new TaskFacts(
			'post',
			array( 'content_type' => array( 'product-claims' ) ),
			array( 7, 1 ),
			array( 3, 8 ),
			array(
				'target_market' => 'EMEA',
				'is_paid'       => true,
			),
			array( 2 )
		);
	}

	/**
	 * The evaluator on the fixture catalog.
	 */
	private static function evaluator(): ConditionEvaluator {
		return new ConditionEvaluator(
			new class() implements RuleCatalog {
				/**
				 * Name of what a condition tests.
				 *
				 * @param string      $field Field.
				 * @param string|null $key   Key.
				 */
				public function key_name( string $field, ?string $key ): ?string {
					$keyed = array(
						'label:content_type'  => 'Content type',
						'label:region'        => 'Region',
						'field:target_market' => 'Target market',
						'field:is_paid'       => 'Paid',
					);
					if ( null !== $key ) {
						return $keyed[ $field . ':' . $key ] ?? null;
					}

					return array(
						'category'  => 'Category',
						'campaign'  => 'Campaign',
						'post_type' => 'Content type',
						'site'      => 'Where to publish',
					)[ $field ] ?? null;
				}

				/**
				 * Name of one value.
				 *
				 * @param string                $field Field.
				 * @param string|null           $key   Key.
				 * @param int|string|float|bool $value Value.
				 */
				public function value_name( string $field, ?string $key, $value ): ?string {
					$names = array(
						'label:product-claims' => 'Product claims',
						'label:opinion'        => 'Opinion',
						'category:7'           => 'Sponsored',
						'category:5'           => 'News',
						'category:1'           => 'Uncategorized',
						'campaign:3'           => 'Q4 Product Launch',
						'campaign:8'           => 'Q4 Emails',
						'campaign:4'           => 'Spring',
						'post_type:post'       => 'Post',
						'post_type:page'       => 'Page',
						'site:2'               => 'EMEA',
					);
					if ( 'field' === $field ) {
						return true === $value ? '1' : (string) $value;
					}

					return $names[ $field . ':' . ( true === $value ? '1' : (string) $value ) ] ?? null;
				}
			}
		);
	}

	/**
	 * A rule.
	 *
	 * @param string                     $mode       `all` or `any`.
	 * @param list<array<string, mixed>> $conditions Conditions.
	 * @return array<string, mixed>
	 */
	private static function rule( string $mode, array $conditions ): array {
		return array(
			'match' => $mode,
			'rules' => $conditions,
		);
	}

	/**
	 * A condition.
	 *
	 * @param string      $field Field.
	 * @param string|null $key   Key.
	 * @param string      $op    Operator.
	 * @param mixed       $value Value.
	 * @return array<string, mixed>
	 */
	private static function condition( string $field, ?string $key, string $op, $value ): array {
		return array(
			'field' => $field,
			'key'   => $key,
			'op'    => $op,
			'value' => $value,
		);
	}

	/**
	 * A step with a rule.
	 *
	 * @param int                       $id          ID.
	 * @param int                       $position    Position.
	 * @param bool                      $is_approval Approval step.
	 * @param array<string, mixed>|null $condition   Rule.
	 */
	private static function step( int $id, int $position, bool $is_approval, ?array $condition ): Step {
		return new Step( $id, 1, $position, 'step_' . $id, 'Step ' . $id, '', array(), false, array(), array(), $is_approval, null, 'after_start', false, array(), null, 1, 'all', 1, $condition );
	}
}
