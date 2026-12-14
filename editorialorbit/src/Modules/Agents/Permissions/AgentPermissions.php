<?php
/**
 * Site switch ∩ the agent's own subset ∩ the person's capabilities (agents.md §5, EO-AGT-008).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents\Permissions;

use EditorialOrbit\Modules\Agents\Abilities\Ability;
use EditorialOrbit\Modules\Agents\AgentClient;
use EditorialOrbit\Modules\Agents\AgentsSettings;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Checked in this order; the first that fails names the refusal. The ability's object checks
 * (one task, the gate) run in its route afterwards.
 */
class AgentPermissions {

	/**
	 * Build the checks.
	 *
	 * @param AgentsSettings $settings Settings.
	 */
	public function __construct( private AgentsSettings $settings ) {
	}

	/**
	 * Why an ability may not run, or null when it may.
	 *
	 * @param Ability          $ability         Ability.
	 * @param AgentClient|null $client          Connection (null: WordPress abilities without one).
	 * @param WP_User          $user            Person.
	 * @param string[]|null    $token_abilities Abilities the token allows.
	 * @return array{code: string, message: string}|null
	 */
	public function refusal( Ability $ability, ?AgentClient $client, WP_User $user, ?array $token_abilities = null ): ?array {
		if ( $this->settings->is_off() ) {
			return array(
				'code'    => 'eorb_agents_off',
				'message' => __( 'Agent access is turned off on this site.', 'editorialorbit' ),
			);
		}

		$name = $ability->name();
		if ( ! $this->settings->ability_on( $name ) || ( null !== $client && ! $client->allows( $name ) ) || ( null !== $token_abilities && ! in_array( $name, $token_abilities, true ) ) ) {
			return array(
				'code'    => 'eorb_agent_ability_off',
				/* translators: %s: what the ability does, e.g. "approve tasks". */
				'message' => sprintf( __( 'This site doesn\'t let agents %s.', 'editorialorbit' ), $ability->refusal_phrase() ),
			);
		}

		if ( ! user_can( $user, 'eorb_use_agents' ) ) {
			return array(
				'code'    => 'eorb_agents_paused',
				'message' => __( 'This person can\'t use agents on this site.', 'editorialorbit' ),
			);
		}

		if ( ! $ability->available_to( $user ) ) {
			return array(
				'code'    => 'eorb_forbidden',
				/* translators: %s: what the ability does, e.g. "approve tasks". */
				'message' => sprintf( __( 'You can\'t %s with an agent on this site.', 'editorialorbit' ), $ability->refusal_phrase() ),
			);
		}

		return null;
	}

	/**
	 * Whether the tool is listed for this agent and person.
	 *
	 * @param Ability          $ability         Ability.
	 * @param AgentClient|null $client          Connection.
	 * @param WP_User          $user            Person.
	 * @param string[]|null    $token_abilities Token abilities.
	 */
	public function listed( Ability $ability, ?AgentClient $client, WP_User $user, ?array $token_abilities = null ): bool {
		return null === $this->refusal( $ability, $client, $user, $token_abilities );
	}
}
