<?php
/**
 * Confirmation, logging and emails for Agents settings changes (EO-AGT-008, EO-AGT-011).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Notifications\Notifier;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * `PUT /settings/agents` that switches Approve tasks or Schedule and publish on needs
 * `confirm: true` (`409 eorb_confirm_required`); `enabled` can't be turned on while
 * `EORB_AGENTS_DISABLE` is set (`409 eorb_locked_by_constant`). Every change of the kill switch
 * or an ability switch is in the Activity log (`agent.access_off|on`,
 * `agent.ability_enabled|disabled`); turning access off or on, or switching on approve or
 * publish, notifies administrators (`agent_access_changed`).
 */
final class SettingsWatcher {

	/**
	 * Build the watcher.
	 *
	 * @param AgentsSettings      $settings Settings.
	 * @param ActivityLogger|null $activity Activity log.
	 * @param Notifier|null       $notifier Notifications.
	 */
	public function __construct( private AgentsSettings $settings, private ?ActivityLogger $activity, private ?Notifier $notifier ) {
	}

	/**
	 * `rest_dispatch_request`: refuse unconfirmed or locked changes before they are saved.
	 *
	 * @param mixed $result  Result so far.
	 * @param mixed $request Request.
	 * @param mixed $route   Route.
	 * @return mixed
	 */
	public function check_save( $result, $request, $route ) {
		if ( null !== $result || ! $request instanceof WP_REST_Request || 'PUT' !== $request->get_method() || '/editorialorbit/v1/settings/(?P<tab>[a-z0-9_-]{1,40})' !== $route || 'agents' !== $request->get_param( 'tab' ) ) {
			return $result;
		}
		$values = $request->get_param( 'values' );
		if ( ! is_array( $values ) ) {
			return $result;
		}
		if ( $this->settings->disabled_by_constant() && true === ( $values['enabled'] ?? null ) ) {
			return new WP_Error(
				'eorb_locked_by_constant',
				__( 'Agent access is turned off in wp-config.php.', 'editorialorbit' ),
				array(
					'status' => 409,
					'keys'   => array( 'enabled' ),
				)
			);
		}
		$asked = is_array( $values['abilities'] ?? null ) ? $values['abilities'] : array();
		foreach ( AgentsSettings::CONFIRMED as $ability ) {
			if ( true === ( $asked[ $ability ] ?? null ) && ! $this->settings->ability_on( $ability ) && true !== $request->get_param( 'confirm' ) ) {
				return new WP_Error(
					'eorb_confirm_required',
					__( 'Agents will be able to approve (or publish) for people who can. The approval check still applies and every action is logged.', 'editorialorbit' ),
					array(
						'status'    => 409,
						'abilities' => array_values( array_filter( AgentsSettings::CONFIRMED, static fn( string $a ): bool => true === ( $asked[ $a ] ?? null ) ) ),
					)
				);
			}
		}

		return $result;
	}

	/**
	 * `add_option_{option}`.
	 *
	 * @param mixed $option Option name.
	 * @param mixed $value  Value.
	 */
	public function added( $option, $value ): void {
		unset( $option );
		$this->changed( array(), $value );
	}

	/**
	 * `update_option_{option}`: log and notify what changed.
	 *
	 * @param mixed $before Before.
	 * @param mixed $after  After.
	 */
	public function changed( $before, $after ): void {
		$old = is_array( $before ) ? $before : array();
		$new = is_array( $after ) ? $after : array();

		$was_on = false !== ( $old['enabled'] ?? true );
		$is_on  = false !== ( $new['enabled'] ?? true );
		if ( $was_on !== $is_on ) {
			$this->log( $is_on ? 'agent.access_on' : 'agent.access_off', array() );
			$this->notify( $is_on ? __( 'turned agent access back on', 'editorialorbit' ) : __( 'turned off agent access', 'editorialorbit' ) );
		}

		$was = AgentsSettings::ABILITY_DEFAULTS;
		$now = AgentsSettings::ABILITY_DEFAULTS;
		try {
			$was = isset( $old['abilities'] ) ? AgentsSettings::valid_abilities( $old['abilities'] ) : $was;
			$now = isset( $new['abilities'] ) ? AgentsSettings::valid_abilities( $new['abilities'] ) : $now;
		} catch ( \InvalidArgumentException $error ) {
			return;
		}
		foreach ( $now as $ability => $on ) {
			if ( ( $was[ $ability ] ?? false ) === $on ) {
				continue;
			}
			$this->log( $on ? 'agent.ability_enabled' : 'agent.ability_disabled', array( 'ability' => $ability ) );
			if ( $on && in_array( $ability, AgentsSettings::CONFIRMED, true ) ) {
				$this->notify(
					'approve-task' === $ability
						? __( 'let agents approve tasks for people who can', 'editorialorbit' )
						: __( 'let agents schedule and publish for people who can', 'editorialorbit' )
				);
			}
		}
	}

	/**
	 * One activity entry.
	 *
	 * @param string               $action Action.
	 * @param array<string, mixed> $meta   Meta.
	 */
	private function log( string $action, array $meta ): void {
		$this->activity?->log( $action, 'agent', 0, array() === $meta ? array() : array( 'meta' => $meta ) );
	}

	/**
	 * `agent_access_changed` to administrators.
	 *
	 * @param string $change What changed, after the actor's name.
	 */
	private function notify( string $change ): void {
		if ( null === $this->notifier ) {
			return;
		}
		$this->notifier->notify(
			'agent_access_changed',
			$this->notifier->users_with_capability( 'manage_options' ),
			array(
				'object_type' => 'agent',
				'object_id'   => 0,
				'capability'  => 'eorb_manage_integrations',
				'link'        => 'admin.php?page=eorb-settings&tab=agents',
				'vars'        => array( 'change' => $change ),
			)
		);
	}
}
