<?php
/**
 * Settings › Intelligence › Agents as a stored tab: `GET|PUT /settings/agents` (SCR-AGT-01).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents;

use EditorialOrbit\Core\Settings\Tabs\TabSchema;

defined( 'ABSPATH' ) || exit;

/**
 * Fields of `eorb_settings_agents` (settings-schema.md §12b). `EORB_AGENTS_DISABLE` isn't a
 * field constant: it turns `enabled` off (the opposite value), so AgentsSettings reads it and the
 * Agents screen shows the switch read-only (R512).
 */
final class AgentsTab implements TabSchema {

	/**
	 * Tab key.
	 */
	public function key(): string {
		return 'agents';
	}

	/**
	 * Who may open and save it.
	 */
	public function capability(): string {
		return 'eorb_manage_integrations';
	}

	/**
	 * Listed only while Agent access is on.
	 */
	public function module(): ?string {
		return 'agents';
	}

	/**
	 * Field specs.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function fields(): array {
		return array(
			'enabled'         => array(
				'type'    => 'bool',
				'default' => true,
			),
			'abilities'       => array(
				'type'     => 'custom',
				'default'  => static fn(): array => AgentsSettings::ABILITY_DEFAULTS,
				'validate' => array( AgentsSettings::class, 'valid_abilities' ),
			),
			'auth'            => array(
				'type'     => 'custom',
				'default'  => static fn(): array => AgentsSettings::default_auth(),
				'validate' => array( AgentsSettings::class, 'valid_auth' ),
			),
			'limits'          => array(
				'type'     => 'custom',
				'default'  => static fn(): array => AgentsSettings::default_limits(),
				'validate' => array( AgentsSettings::class, 'valid_limits' ),
			),
			'allowed_origins' => array(
				'type'      => 'string_list',
				'default'   => array(),
				'max_items' => 10,
				'pattern'   => AgentsSettings::ORIGIN_PATTERN,
			),
		);
	}
}
