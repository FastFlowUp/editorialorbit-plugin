<?php
/**
 * Names of what rules point at, and whether it still exists (EO-WF-037).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Rules;

defined( 'ABSPATH' ) || exit;

/**
 * Null from either method means it was deleted (or never existed): the condition can't be
 * checked, so it applies (fail closed) and Settings › Steps shows a warning.
 */
interface RuleCatalog {

	/**
	 * The name of what a condition tests: the label type or custom field for keyed fields
	 * ("Content type"), else the field's own name ("Category").
	 *
	 * @param string      $field RuleShape field.
	 * @param string|null $key   Label type slug or custom field key.
	 */
	public function key_name( string $field, ?string $key ): ?string;

	/**
	 * The name of one value ("Product claims", "Sponsored", "Q4 Product Launch"); for custom
	 * fields the value itself (or its choice label).
	 *
	 * @param string                $field RuleShape field.
	 * @param string|null           $key   Label type slug or custom field key.
	 * @param int|string|float|bool $value The value.
	 */
	public function value_name( string $field, ?string $key, $value ): ?string;
}
