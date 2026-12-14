<?php
/**
 * One settings tab that saves through `GET|PUT /settings/{tab}` into `eorb_settings_<tab>`.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Settings\Tabs;

defined( 'ABSPATH' ) || exit;

/**
 * A stored settings tab (settings-schema.md). Free registers General; later tasks and Pro
 * add theirs through SettingsRegistry::add_schema().
 *
 * Field spec keys:
 * - `type`: `bool`, `int`, `string`, `email`, `string_list`, `custom` or `secret` (write-only,
 *   encrypted with Crypto, read back only through SettingsRepository::secret(), REST shows
 *   `{set, last4}`).
 * - `default`: the value, or a Closure that returns it (read at request time).
 * - `min` / `max`: int range, or string length.
 * - `pattern`: regex every `string_list` item must match; `max_items`: list length.
 * - `constant`: wp-config constant that overrides the field and makes it read-only.
 * - `pro`: true when the field is ignored (and reads as its default) without Pro.
 * - `validate`: for `custom`, `fn( mixed $value, mixed $current ): mixed` that returns the
 *   clean value or throws InvalidArgumentException with the inline error message.
 * - `normalize`: `fn( mixed $stored ): mixed`, applied when a stored value is read.
 *
 * @phpstan-type FieldSpec array{type: string, default?: mixed, min?: int, max?: int, pattern?: string, max_items?: int, constant?: string, validate?: callable, normalize?: callable}
 */
interface TabSchema {

	/**
	 * The REST tab key (`general`, `workflows`, `brand-rules`, …).
	 */
	public function key(): string;

	/**
	 * Capability needed to read and save the tab.
	 */
	public function capability(): string;

	/**
	 * Module that must be on, or null when the tab is always there.
	 */
	public function module(): ?string;

	/**
	 * Field specs by key.
	 *
	 * @return array<string, FieldSpec>
	 */
	public function fields(): array;
}
