<?php
/**
 * General tab: `eorb_settings_general` (settings-schema.md §2).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Settings\Tabs;

use EditorialOrbit\Core\Activity\ActivityRetention;
use EditorialOrbit\Core\Instance\InstanceList;
use EditorialOrbit\Core\Notifications\EventTypes;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON (REST inline errors); the screens escape them where they show them.

/**
 * Notifications, email sender, planning and publishing options (EO-SET-004, M1-T19).
 * The screen shows them in two cards (R140): Planning (`require_campaign`) and Publishing
 * (`canonical_allowed_params`, EO-WF-029); the rest sit in the Notifications and Advanced
 * folds. Statuses and roles shown on this tab save elsewhere (`/statuses`, `/roles`).
 *
 * @phpstan-import-type FieldSpec from TabSchema
 * @phpstan-type Toggle array{in_app: bool, email: bool}
 */
final class GeneralTab implements TabSchema {

	public const KEY = 'general';

	/**
	 * Admin alerts (notifications.md §4) and the module they need on this site: a module key,
	 * null for always, or false for not offered yet (`license_changed` returns with cloud plans,
	 * M8). Alerts not listed here (added through `eorb_notification_event_types`) always show.
	 *
	 * @var array<string, string|false|null>
	 */
	public const ADMIN_ALERT_NEEDS = array(
		'asset_expiring'           => 'library',
		'storage_errors'           => 'storage',
		'storage_paused'           => 'storage',
		'bulk_offload_done'        => 'storage',
		'ai_cap_80'                => 'ai',
		'google_reconnect'         => 'analytics',
		'sync_failing'             => 'analytics',
		'publishing_paused'        => 'sites',
		'sso_certificate_expiring' => 'sso',
		'sso_metadata_failed'      => 'sso',
		'sso_emergency_login'      => 'sso',
		'sso_sign_in_failures'     => 'sso',
		'sso_work_unassigned'      => 'sso',
		'scim_errors'              => 'sso',
		'sso_off_plan_changed'     => 'sso',
		'agent_connected'          => 'agents',
		'agent_rate_limited'       => 'agents',
		'agent_access_changed'     => 'agents',
		'license_changed'          => false,
		'import_finished'          => null,
		'instance_changed'         => null,
	);

	/**
	 * The REST tab key.
	 */
	public function key(): string {
		return self::KEY;
	}

	/**
	 * `eorb_manage_settings`.
	 */
	public function capability(): string {
		return 'eorb_manage_settings';
	}

	/**
	 * Always there.
	 */
	public function module(): ?string {
		return null;
	}

	/**
	 * Field specs.
	 *
	 * @return array<string, FieldSpec>
	 */
	public function fields(): array {
		return array(
			'notifications'                   => array(
				'type'      => 'custom',
				'default'   => static fn(): array => self::notification_defaults(),
				'validate'  => array( self::class, 'validate_notifications' ),
				'normalize' => array( self::class, 'normalize_notifications' ),
			),
			'email_sender_name'               => array(
				'type'    => 'string',
				'default' => static fn(): string => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
				'min'     => 1,
				'max'     => 100,
			),
			'email_reply_to'                  => array(
				'type'    => 'email',
				'default' => '',
			),
			'email_grouping_minutes'          => array(
				'type'    => 'int',
				'default' => 5,
				'min'     => 1,
				'max'     => 60,
			),
			'delete_data_on_uninstall'        => array(
				'type'     => 'bool',
				'default'  => false,
				'constant' => 'EORB_DELETE_DATA_ON_UNINSTALL',
			),
			'require_campaign'                => array(
				'type'    => 'bool',
				'default' => false,
			),
			'canonical_allowed_params'        => array(
				'type'      => 'string_list',
				'default'   => array(),
				'pattern'   => '/^[a-z0-9_\-]{1,40}$/',
				'max_items' => 30,
			),
			'color_scheme_default'            => array(
				'type'    => 'bool',
				'default' => true,
			),
			'editor_version_interval_minutes' => array(
				'type'    => 'int',
				'default' => 10,
				'min'     => 1,
				'max'     => 60,
			),
			// The starting Instances list everyone sees in the account menu (EO-CORE-020).
			'instances'                       => array(
				'type'     => 'custom',
				'default'  => array(),
				'validate' => array( InstanceList::class, 'validate_starting' ),
			),
			// Shown only on a copy (EO-CORE-019): "Send emails from this copy".
			'copy_email'                      => array(
				'type'    => 'bool',
				'default' => false,
			),
			ActivityRetention::KEY            => array(
				'type'      => 'custom',
				'default'   => ActivityRetention::FOREVER,
				'validate'  => array( ActivityRetention::class, 'validate' ),
				'normalize' => array( ActivityRetention::class, 'normalize' ),
			),
			// Brand rules: when blocked terms are checked (EO-SET-015, M3-T35).
			'brand_rules'                     => array(
				'type'     => 'custom',
				'default'  => array(
					'check_on_submit'  => true,
					'check_on_approve' => true,
				),
				'validate' => array( self::class, 'validate_brand_rules' ),
			),
		);
	}

	/**
	 * `brand_rules`: `{check_on_submit: bool, check_on_approve: bool}`.
	 *
	 * @param mixed $value   Value.
	 * @param mixed $current Current value.
	 * @return array{check_on_submit: bool, check_on_approve: bool}
	 * @throws \InvalidArgumentException With the inline message.
	 */
	public static function validate_brand_rules( $value, $current = null ): array {
		$out = is_array( $current ) ? $current : array(
			'check_on_submit'  => true,
			'check_on_approve' => true,
		);
		if ( ! is_array( $value ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Choose on or off.', 'editorialorbit' ) );
		}
		foreach ( array( 'check_on_submit', 'check_on_approve' ) as $key ) {
			if ( array_key_exists( $key, $value ) ) {
				if ( ! is_bool( $value[ $key ] ) ) {
					throw new \InvalidArgumentException( esc_html__( 'Choose on or off.', 'editorialorbit' ) );
				}
				$out[ $key ] = $value[ $key ];
			}
		}

		return array(
			'check_on_submit'  => (bool) ( $out['check_on_submit'] ?? true ),
			'check_on_approve' => (bool) ( $out['check_on_approve'] ?? true ),
		);
	}

	/**
	 * In-app on for every user event; email as notifications.md §3.
	 *
	 * @return array<string, Toggle>
	 */
	public static function notification_defaults(): array {
		$defaults = array();
		foreach ( EventTypes::email_defaults() as $event => $email ) {
			$defaults[ $event ] = array(
				'in_app' => true,
				'email'  => $email,
			);
		}

		return $defaults;
	}

	/**
	 * Admin alerts that apply on this site, for the "always sent" list under General ›
	 * Notifications (EO-SET-004: listed as always on, not toggled).
	 *
	 * @param callable $module_on `fn( string $module ): bool`.
	 * @return list<array{key: string, label: string}>
	 */
	public static function admin_alerts( callable $module_on ): array {
		$alerts = array();
		foreach ( EventTypes::all() as $key => $type ) {
			if ( EventTypes::GROUP_ADMIN !== $type['group'] ) {
				continue;
			}
			$needs = self::ADMIN_ALERT_NEEDS[ $key ] ?? null;
			if ( false === $needs || ( null !== $needs && ! $module_on( $needs ) ) ) {
				continue;
			}
			$alerts[] = array(
				'key'   => $key,
				'label' => $type['label'],
			);
		}

		return $alerts;
	}

	/**
	 * Validate a (partial) notifications object and merge it onto the current values.
	 * Unknown keys (admin alerts, parked events) and turning off `gate_overridden` email are refused.
	 *
	 * @param mixed $value   Submitted value.
	 * @param mixed $current Current effective value.
	 * @return array<string, Toggle>
	 * @throws InvalidArgumentException With the inline error message.
	 */
	public static function validate_notifications( $value, $current ): array {
		if ( ! is_array( $value ) ) {
			throw new InvalidArgumentException( __( 'Send an object of events with in-app and email switches.', 'editorialorbit' ) );
		}

		$merged = self::normalize_notifications( $current );

		foreach ( $value as $event => $toggle ) {
			// `sent_back` shares the `changes_requested` row (R94).
			$event = EventTypes::preference_key( (string) $event );
			if ( ! isset( $merged[ $event ] ) ) {
				/* translators: %s: notification key. */
				throw new InvalidArgumentException( sprintf( __( '"%s" can\'t be switched on or off here.', 'editorialorbit' ), $event ) );
			}
			if ( ! is_array( $toggle ) ) {
				throw new InvalidArgumentException( __( 'Each event needs in-app and email switches.', 'editorialorbit' ) );
			}
			foreach ( $toggle as $channel => $on ) {
				if ( ! in_array( $channel, array( 'in_app', 'email' ), true ) || ! is_bool( $on ) ) {
					throw new InvalidArgumentException( __( 'Each event needs in-app and email switches.', 'editorialorbit' ) );
				}
				if ( 'email' === $channel && false === $on && in_array( $event, EventTypes::email_locked_events(), true ) ) {
					/* translators: %s: notification key. */
					throw new InvalidArgumentException( sprintf( __( 'Email for "%s" can\'t be turned off.', 'editorialorbit' ), $event ) );
				}
				$merged[ $event ][ $channel ] = $on;
			}
		}

		return $merged;
	}

	/**
	 * A stored notifications value with every current event filled in and the always-on email kept on.
	 * Stored values for events that share another's row (`sent_back`, R94) are ignored.
	 *
	 * @param mixed $stored Stored value.
	 * @return array<string, Toggle>
	 */
	public static function normalize_notifications( $stored ): array {
		$clean = self::notification_defaults();

		if ( is_array( $stored ) ) {
			foreach ( $stored as $event => $toggle ) {
				if ( ! isset( $clean[ $event ] ) || ! is_array( $toggle ) ) {
					continue;
				}
				foreach ( array( 'in_app', 'email' ) as $channel ) {
					if ( isset( $toggle[ $channel ] ) && is_bool( $toggle[ $channel ] ) ) {
						$clean[ $event ][ $channel ] = $toggle[ $channel ];
					}
				}
			}
		}

		foreach ( EventTypes::email_locked_events() as $event ) {
			if ( isset( $clean[ $event ] ) ) {
				$clean[ $event ]['email'] = true;
			}
		}

		return $clean;
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
