<?php
/**
 * The Activity log's event types: which actions each one covers.
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\ActivityLog;

defined( 'ABSPATH' ) || exit;

/**
 * Event types of SCR-CORE-03 ("All event types"): task, campaign, steps, publishing,
 * template, settings, plus sign-in and accounts (IA EO-SSO-014). Each covers whole action
 * families (`task.*`) and single actions (`gate.overridden` is a publishing event, R48).
 */
final class ActivityLogTypes {

	/**
	 * Type key => `prefixes` (action families) and `actions` (single actions).
	 *
	 * @var array<string, array{prefixes: list<string>, actions: list<string>}>
	 */
	private const MAP = array(
		'task'       => array(
			'prefixes' => array( 'task', 'comment', 'brief', 'drafting', 'suggestion', 'preview' ),
			'actions'  => array( 'content.saved', 'content.restored' ),
		),
		'campaign'   => array(
			'prefixes' => array( 'campaign' ),
			'actions'  => array(),
		),
		'steps'      => array(
			'prefixes' => array( 'run', 'step', 'workflow', 'checklist', 'approval' ),
			'actions'  => array( 'gate.passed', 'gate.refused', 'gate.passed_imported' ),
		),
		'publishing' => array(
			'prefixes' => array( 'target', 'site', 'publishing' ),
			'actions'  => array( 'gate.overridden', 'scheduled.reverted', 'content.synced', 'content.sync_failed', 'content.detached', 'content.reattached' ),
		),
		'template'   => array(
			'prefixes' => array( 'template' ),
			'actions'  => array(),
		),
		'settings'   => array(
			'prefixes' => array( 'settings', 'module', 'roles', 'team', 'import', 'license', 'db' ),
			'actions'  => array(),
		),
		'sign_in'    => array(
			'prefixes' => array( 'auth', 'sso' ),
			'actions'  => array(),
		),
	);

	/**
	 * Type keys, in filter order.
	 *
	 * @return list<string>
	 */
	public static function keys(): array {
		return array_keys( self::MAP );
	}

	/**
	 * Type key => label, in filter order.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			'task'       => __( 'Task', 'editorialorbit' ),
			'campaign'   => __( 'Campaign', 'editorialorbit' ),
			'steps'      => __( 'Steps', 'editorialorbit' ),
			'publishing' => __( 'Publishing', 'editorialorbit' ),
			'template'   => __( 'Template', 'editorialorbit' ),
			'settings'   => __( 'Settings', 'editorialorbit' ),
			'sign_in'    => __( 'Sign-in and accounts', 'editorialorbit' ),
		);
	}

	/**
	 * The label of a type; "Other" for actions no type covers.
	 *
	 * @param string $type Type key.
	 */
	public static function label( string $type ): string {
		return self::labels()[ $type ] ?? __( 'Other', 'editorialorbit' );
	}

	/**
	 * The type of one action: single actions first, then families; `other` when none.
	 *
	 * @param string $action Action name.
	 */
	public static function of( string $action ): string {
		foreach ( self::MAP as $type => $rule ) {
			if ( in_array( $action, $rule['actions'], true ) ) {
				return $type;
			}
		}

		$family = strstr( $action, '.', true );
		foreach ( self::MAP as $type => $rule ) {
			if ( false !== $family && in_array( $family, $rule['prefixes'], true ) ) {
				return $type;
			}
		}

		return 'other';
	}

	/**
	 * The repository filters for chosen types.
	 *
	 * @param array<int, string> $types Type keys.
	 * @return array{type_actions: list<string>, type_prefixes: list<string>}
	 */
	public static function filters( array $types ): array {
		$actions  = array();
		$prefixes = array();
		foreach ( $types as $type ) {
			if ( ! isset( self::MAP[ $type ] ) ) {
				continue;
			}
			$actions  = array_merge( $actions, self::MAP[ $type ]['actions'] );
			$prefixes = array_merge( $prefixes, self::MAP[ $type ]['prefixes'] );
		}

		return array(
			'type_actions'  => array_values( array_unique( $actions ) ),
			'type_prefixes' => array_values( array_unique( $prefixes ) ),
		);
	}
}
