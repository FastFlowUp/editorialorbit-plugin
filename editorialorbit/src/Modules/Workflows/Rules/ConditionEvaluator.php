<?php
/**
 * Checks an "Only when…" rule against a task (EO-WF-037, M1-T116).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Rules;

defined( 'ABSPATH' ) || exit;

/**
 * Pure: the task's facts come in as TaskFacts and names through RuleCatalog.
 *
 * Each condition is true, false or "can't be checked" (it names a label type, label,
 * category, campaign, content type, custom field or site that no longer exists, or a source
 * that isn't available). "All of": every condition true applies; any condition that can't be
 * checked makes the rule `unknown`, which applies (fail closed, WF rule 17); else `skipped`.
 * "Any of": one true condition applies; else `unknown` when one can't be checked; else
 * `skipped`. A skipped rule's reason names the condition that failed ("all of") or every
 * condition ("any of"): "Rule didn't match: Content type isn't Product claims".
 */
final class ConditionEvaluator {

	/**
	 * Build the evaluator.
	 *
	 * @param RuleCatalog $catalog Names, and whether what a rule names still exists.
	 */
	public function __construct( private RuleCatalog $catalog ) {}

	/**
	 * Check a rule.
	 *
	 * @param mixed     $rule  Stored rule (RuleShape), null for none.
	 * @param TaskFacts $facts The task now.
	 */
	public function evaluate( $rule, TaskFacts $facts ): RuleOutcome {
		if ( RuleShape::is_broken( $rule ) ) {
			return new RuleOutcome( RuleOutcome::UNKNOWN, '', array( 'rule' ) );
		}

		$shape = RuleShape::read( $rule );
		if ( null === $shape ) {
			return RuleOutcome::applies();
		}

		$failed  = array();
		$missing = array();
		$any     = RuleShape::MATCH_ANY === $shape['match'];
		foreach ( $shape['rules'] as $condition ) {
			$state = $this->check( $condition, $facts );
			if ( null === $state ) {
				$missing[] = $this->what( $condition );
				continue;
			}
			if ( $state && $any ) {
				return RuleOutcome::applies();
			}
			if ( ! $state ) {
				$failed[] = $condition;
			}
		}

		if ( array() !== $missing ) {
			return new RuleOutcome( RuleOutcome::UNKNOWN, '', $missing );
		}
		if ( array() === $failed ) {
			return RuleOutcome::applies();
		}

		$parts = array_map( fn( array $condition ): string => $this->describe( $condition ), $any ? $failed : array( $failed[0] ) );

		return new RuleOutcome(
			RuleOutcome::SKIPPED,
			/* translators: %s: what didn't match, e.g. "Content type isn't Product claims". */
			sprintf( __( 'Rule didn\'t match: %s', 'editorialorbit' ), implode( __( ' and ', 'editorialorbit' ), $parts ) )
		);
	}

	/**
	 * Every condition of a rule that names something that no longer exists, in words, for
	 * the Settings › Steps warning. Empty when the rule is fine (or there is none).
	 *
	 * @param mixed $rule Stored rule.
	 * @return list<string>
	 */
	public function problems( $rule ): array {
		if ( RuleShape::is_broken( $rule ) ) {
			return array( 'rule' );
		}

		$out = array();
		foreach ( RuleShape::read( $rule )['rules'] ?? array() as $condition ) {
			if ( ! $this->exists( $condition ) ) {
				$out[] = $this->what( $condition );
			}
		}

		return $out;
	}

	/**
	 * One condition: true, false, or null when it can't be checked.
	 *
	 * @param array{field: string, key: string|null, op: string, value: mixed} $condition Condition.
	 * @param TaskFacts                                                        $facts     Facts.
	 */
	public function check( array $condition, TaskFacts $facts ): ?bool {
		if ( null === $this->catalog->key_name( $condition['field'], $condition['key'] ) ) {
			return null;
		}

		$have = $this->have( $condition, $facts );
		if ( null === $have ) {
			return null;
		}

		switch ( $condition['op'] ) {
			case RuleShape::SET:
				return array() !== $have;

			case RuleShape::IN:
				$unknown = false;
				foreach ( (array) $condition['value'] as $value ) {
					if ( null === $this->catalog->value_name( $condition['field'], $condition['key'], $value ) ) {
						$unknown = true;
						continue;
					}
					if ( in_array( self::text( $value ), $have, true ) ) {
						return true;
					}
				}
				return $unknown ? null : false;

			case RuleShape::IS_NOT:
			case RuleShape::IS:
				if ( null === $this->catalog->value_name( $condition['field'], $condition['key'], $condition['value'] ) ) {
					return null;
				}
				$found = in_array( self::text( $condition['value'] ), $have, true );
				return RuleShape::IS === $condition['op'] ? $found : ! $found;
		}

		return null;
	}

	/**
	 * What the task has for a condition's field, as strings; null when the source isn't
	 * available.
	 *
	 * @param array{field: string, key: string|null, op: string, value: mixed} $condition Condition.
	 * @param TaskFacts                                                        $facts     Facts.
	 * @return list<string>|null
	 */
	private function have( array $condition, TaskFacts $facts ): ?array {
		switch ( $condition['field'] ) {
			case RuleShape::LABEL:
				return self::texts( $facts->labels[ (string) $condition['key'] ] ?? array() );
			case RuleShape::CATEGORY:
				return self::texts( $facts->categories );
			case RuleShape::CAMPAIGN:
				return null === $facts->campaigns ? null : self::texts( $facts->campaigns );
			case RuleShape::POST_TYPE:
				return array( $facts->post_type );
			case RuleShape::FIELD:
				return null === $facts->fields ? null : self::texts( $facts->fields[ (string) $condition['key'] ] ?? null );
			case RuleShape::SITE:
				return null === $facts->sites ? null : self::texts( $facts->sites );
		}

		return null;
	}

	/**
	 * Whether everything a condition names still exists.
	 *
	 * @param array{field: string, key: string|null, op: string, value: mixed} $condition Condition.
	 */
	private function exists( array $condition ): bool {
		if ( null === $this->catalog->key_name( $condition['field'], $condition['key'] ) ) {
			return false;
		}
		if ( RuleShape::SET === $condition['op'] ) {
			return true;
		}
		foreach ( RuleShape::IN === $condition['op'] ? (array) $condition['value'] : array( $condition['value'] ) as $value ) {
			if ( null === $this->catalog->value_name( $condition['field'], $condition['key'], $value ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * A condition that didn't match, in words: "Content type isn't Product claims".
	 *
	 * @param array{field: string, key: string|null, op: string, value: mixed} $condition Condition.
	 */
	private function describe( array $condition ): string {
		$name   = (string) $this->catalog->key_name( $condition['field'], $condition['key'] );
		$values = array_map(
			fn( $value ): string => $this->catalog->value_name( $condition['field'], $condition['key'], $value ) ?? self::text( $value ),
			RuleShape::IN === $condition['op'] ? (array) $condition['value'] : array( $condition['value'] )
		);

		switch ( $condition['op'] ) {
			case RuleShape::SET:
				/* translators: %s: what the condition checks, e.g. "Content type". */
				return sprintf( __( '%s isn\'t set', 'editorialorbit' ), $name );
			case RuleShape::IN:
				/* translators: 1: what the condition checks, 2: the values, e.g. "Product claims, Sponsored". */
				return sprintf( __( '%1$s isn\'t any of %2$s', 'editorialorbit' ), $name, implode( ', ', $values ) );
			case RuleShape::IS_NOT:
				/* translators: 1: what the condition checks, 2: the value. */
				return sprintf( __( '%1$s is %2$s', 'editorialorbit' ), $name, $values[0] );
		}

		/* translators: 1: what the condition checks, 2: the value. */
		return sprintf( __( '%1$s isn\'t %2$s', 'editorialorbit' ), $name, $values[0] );
	}

	/**
	 * What a condition names, for warnings: "label content_type", "category 12".
	 *
	 * @param array{field: string, key: string|null, op: string, value: mixed} $condition Condition.
	 */
	private function what( array $condition ): string {
		$value = RuleShape::IN === $condition['op'] ? implode( ',', array_map( array( self::class, 'text' ), (array) $condition['value'] ) ) : self::text( $condition['value'] );

		return implode( ' ', array_filter( array( $condition['field'], (string) $condition['key'], $value ), static fn( string $part ): bool => '' !== $part ) );
	}

	/**
	 * Values as strings: nothing, false and '' are no value; a checked box is '1'.
	 *
	 * @param mixed $value Value or list.
	 * @return list<string>
	 */
	private static function texts( $value ): array {
		$out = array();
		foreach ( is_array( $value ) ? $value : array( $value ) as $item ) {
			$text = self::text( $item );
			if ( '' !== $text ) {
				$out[] = $text;
			}
		}

		return $out;
	}

	/**
	 * One value as a string.
	 *
	 * @param mixed $value Value.
	 */
	private static function text( $value ): string {
		if ( true === $value ) {
			return '1';
		}
		if ( null === $value || false === $value || is_array( $value ) || is_object( $value ) ) {
			return '';
		}

		return (string) $value;
	}
}
