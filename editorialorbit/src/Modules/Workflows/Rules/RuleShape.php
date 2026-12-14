<?php
/**
 * The stored shape of an "Only when…" rule on a step or a reviewer row (EO-WF-037).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Rules;

defined( 'ABSPATH' ) || exit;

/**
 * `{match: all|any, rules: [{field, key, op, value}]}` (data-model §3.6 `run_condition`; a
 * reviewer row's `condition` uses the same shape). Fields: `label` (key = label type slug,
 * value = label slug), `category` (term ID), `campaign` (campaign ID, sub-campaigns match too),
 * `post_type` (slug), `field` (key = custom field key, value as stored) and `site` (site ID,
 * "Where to publish" includes it). Operators: `is`, `is_not`, `in` (a list, "is any of") and
 * `set` (no value).
 *
 * The check only guards the stored shape; M1-T117 adds the builder's friendly messages and
 * the "at least one approval step without a rule" check.
 */
final class RuleShape {

	public const MATCH_ALL = 'all';
	public const MATCH_ANY = 'any';

	public const LABEL     = 'label';
	public const CATEGORY  = 'category';
	public const CAMPAIGN  = 'campaign';
	public const POST_TYPE = 'post_type';
	public const FIELD     = 'field';
	public const SITE      = 'site';

	public const IS     = 'is';
	public const IS_NOT = 'is_not';
	public const IN     = 'in';
	public const SET    = 'set';

	/**
	 * Every field a condition can test, in the builder's order.
	 *
	 * @var list<string>
	 */
	public const FIELDS = array( self::LABEL, self::CATEGORY, self::CAMPAIGN, self::POST_TYPE, self::FIELD, self::SITE );

	/**
	 * Every operator.
	 *
	 * @var list<string>
	 */
	public const OPS = array( self::IS, self::IS_NOT, self::IN, self::SET );

	/**
	 * Fields whose condition names a key (a label type or a custom field).
	 *
	 * @var list<string>
	 */
	public const KEYED = array( self::LABEL, self::FIELD );

	/**
	 * Fields whose values are IDs.
	 *
	 * @var list<string>
	 */
	public const NUMERIC = array( self::CATEGORY, self::CAMPAIGN, self::SITE );

	/**
	 * Most conditions in one rule (EO-WF-037).
	 */
	public const MAX_CONDITIONS = 5;

	/**
	 * Most values in one "is any of" condition.
	 */
	public const MAX_VALUES = 50;

	/**
	 * Longest text value.
	 */
	public const MAX_VALUE_LENGTH = 200;

	/**
	 * Check a rule: its stored shape (null for "always": no rule, an empty object or no
	 * conditions) and the error in plain words when its shape is wrong.
	 *
	 * @param mixed $value Submitted or stored rule.
	 * @return array{0: array{match: string, rules: list<array{field: string, key: string|null, op: string, value: mixed}>}|null, 1: string|null}
	 */
	public static function check( $value ): array {
		try {
			return array( self::normalize( $value ), null );
		} catch ( \InvalidArgumentException $error ) {
			return array( null, self::message( $error->getMessage() ) );
		}
	}

	/**
	 * A rule as stored, or null when there is none or its shape is wrong (reading stored data
	 * never throws).
	 *
	 * @param mixed $value Stored rule.
	 * @return array{match: string, rules: list<array{field: string, key: string|null, op: string, value: mixed}>}|null
	 */
	public static function read( $value ): ?array {
		return self::check( $value )[0];
	}

	/**
	 * Whether a stored rule exists but can't be read (it is then treated as "can't be
	 * checked": the step or reviewer applies, fail closed).
	 *
	 * @param mixed $value Stored rule.
	 */
	public static function is_broken( $value ): bool {
		return null !== self::check( $value )[1];
	}

	/**
	 * The rule, normalised.
	 *
	 * @param mixed $value Submitted or stored rule.
	 * @return array{match: string, rules: list<array{field: string, key: string|null, op: string, value: mixed}>}|null
	 * @throws \InvalidArgumentException With an error key (message()) when the shape is wrong.
	 */
	private static function normalize( $value ): ?array {
		if ( null === $value || array() === $value || '' === $value ) {
			return null;
		}
		if ( ! is_array( $value ) ) {
			throw new \InvalidArgumentException( 'shape' );
		}

		$match = $value['match'] ?? self::MATCH_ALL;
		if ( ! in_array( $match, array( self::MATCH_ALL, self::MATCH_ANY ), true ) ) {
			throw new \InvalidArgumentException( 'match' );
		}

		$rules = $value['rules'] ?? array();
		if ( ! is_array( $rules ) || ! array_is_list( $rules ) ) {
			throw new \InvalidArgumentException( 'rules' );
		}
		if ( array() === $rules ) {
			return null;
		}
		if ( count( $rules ) > self::MAX_CONDITIONS ) {
			throw new \InvalidArgumentException( 'too_many' );
		}

		$clean = array();
		foreach ( $rules as $rule ) {
			$clean[] = self::condition( $rule );
		}

		return array(
			'match' => (string) $match,
			'rules' => $clean,
		);
	}

	/**
	 * An error key in plain words.
	 *
	 * @param string $key Error key.
	 */
	private static function message( string $key ): string {
		switch ( $key ) {
			case 'shape':
				return __( 'Send the rule as an object with match and rules.', 'editorialorbit' );
			case 'match':
				return __( 'Choose whether all or any of the conditions must match.', 'editorialorbit' );
			case 'rules':
				return __( 'Send the conditions as a list.', 'editorialorbit' );
			case 'too_many':
				/* translators: %d: most conditions in one rule. */
				return sprintf( __( 'A rule can have up to %d conditions.', 'editorialorbit' ), self::MAX_CONDITIONS );
			case 'condition':
				return __( 'Each condition needs a field, an operator and a value.', 'editorialorbit' );
			case 'field':
				return __( 'Choose what each condition checks.', 'editorialorbit' );
			case 'op':
				return __( 'Choose how each condition compares.', 'editorialorbit' );
			case 'label_key':
				return __( 'Choose which label the condition checks.', 'editorialorbit' );
			case 'field_key':
				return __( 'Choose which field the condition checks.', 'editorialorbit' );
			case 'values':
				/* translators: %d: most values in one condition. */
				return sprintf( __( 'Choose between 1 and %d values.', 'editorialorbit' ), self::MAX_VALUES );
		}

		return __( 'Choose a value for each condition.', 'editorialorbit' );
	}

	/**
	 * One condition.
	 *
	 * @param mixed $rule Submitted condition.
	 * @return array{field: string, key: string|null, op: string, value: mixed}
	 * @throws \InvalidArgumentException When it's wrong.
	 */
	private static function condition( $rule ): array {
		if ( ! is_array( $rule ) ) {
			throw new \InvalidArgumentException( 'condition' );
		}

		$field = $rule['field'] ?? null;
		if ( ! is_string( $field ) || ! in_array( $field, self::FIELDS, true ) ) {
			throw new \InvalidArgumentException( 'field' );
		}

		$op = $rule['op'] ?? null;
		if ( ! is_string( $op ) || ! in_array( $op, self::OPS, true ) ) {
			throw new \InvalidArgumentException( 'op' );
		}

		$key = null;
		if ( in_array( $field, self::KEYED, true ) ) {
			$key = is_string( $rule['key'] ?? null ) ? sanitize_key( $rule['key'] ) : '';
			if ( '' === $key ) {
				throw new \InvalidArgumentException( self::LABEL === $field ? 'label_key' : 'field_key' );
			}
		}

		$value = null;
		if ( self::IN === $op ) {
			$list = $rule['value'] ?? null;
			if ( ! is_array( $list ) || ! array_is_list( $list ) || array() === $list || count( $list ) > self::MAX_VALUES ) {
				throw new \InvalidArgumentException( 'values' );
			}
			$value = array_values( array_unique( array_map( static fn( $item ) => self::value( $field, $item ), $list ), SORT_REGULAR ) );
		} elseif ( self::SET !== $op ) {
			$value = self::value( $field, $rule['value'] ?? null );
		}

		return array(
			'field' => $field,
			'key'   => $key,
			'op'    => $op,
			'value' => $value,
		);
	}

	/**
	 * One value: an ID for categories, campaigns and sites, a slug for labels and content
	 * types, a short scalar for custom fields.
	 *
	 * @param string $field Field.
	 * @param mixed  $value Submitted value.
	 * @return int|string|float|bool
	 * @throws \InvalidArgumentException When it's empty or the wrong type.
	 */
	private static function value( string $field, $value ) {
		if ( in_array( $field, self::NUMERIC, true ) ) {
			if ( ! is_numeric( $value ) || (int) $value <= 0 || (string) (int) $value !== (string) $value ) {
				throw new \InvalidArgumentException( 'value' );
			}
			return (int) $value;
		}

		if ( self::FIELD === $field ) {
			if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) ) {
				return $value;
			}
			if ( ! is_string( $value ) || '' === trim( $value ) || mb_strlen( $value ) > self::MAX_VALUE_LENGTH ) {
				throw new \InvalidArgumentException( 'value' );
			}
			return sanitize_text_field( $value );
		}

		$slug = is_string( $value ) ? ( self::POST_TYPE === $field ? sanitize_key( $value ) : sanitize_title( $value ) ) : '';
		if ( '' === $slug ) {
			throw new \InvalidArgumentException( 'value' );
		}

		return $slug;
	}
}
