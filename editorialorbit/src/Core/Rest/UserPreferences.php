<?php
/**
 * Per-user notification, Plan and task page preferences (user meta `eorb_notification_prefs`,
 * `eorb_plan_prefs`, `eorb_task_page_prefs`).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Rest;

use EditorialOrbit\Core\Notifications\EventTypes;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * Reads, validates and saves the preferences behind `GET|PATCH /me/preferences`
 * (EO-CORE-010, EO-PLAN-005, EO-PLAN-014; data-model.md §7). Stored per site with
 * update_user_option() as JSON. Event types and their defaults come from EventTypes (R25, R73).
 *
 * @phpstan-type Toggle array{in_app: bool, email: bool}
 * @phpstan-type PlanPrefs array{list_columns: list<string>, timeline_zoom: string, timeline_collapsed: list<int>, calendar_view: string, last_view: string, board_folded: list<string>, board_fields: array<string, bool>, calendar_mode: string, calendar_tray: bool, list_hierarchy: bool, list_expanded: list<int>, list_density: string}
 * @phpstan-type TaskPagePrefs array{rail_collapsed: bool, brief_panel_open: bool, field_order: array<string, list<string>>}
 */
final class UserPreferences {

	public const NOTIFICATIONS_KEY = 'eorb_notification_prefs';
	public const PLAN_KEY          = 'eorb_plan_prefs';
	public const TASK_PAGE_KEY     = 'eorb_task_page_prefs';

	/**
	 * Task page switches (data-model.md §7, EO-PLAN-033). The Details tab's personal
	 * `field_order` (M1-T71) is kept beside them.
	 *
	 * @var list<string>
	 */
	public const TASK_PAGE_FLAGS = array( 'rail_collapsed', 'brief_panel_open' );

	/**
	 * A Details tab row key: `label:{label type slug}` or `field:{custom field key}` (M1-T71).
	 */
	public const FIELD_ORDER_KEY = '/^(label|field):[a-z0-9_]{1,64}$/';

	/**
	 * Most rows in one post type's field order.
	 */
	public const MAX_FIELD_ORDER = 200;

	/**
	 * Timeline zoom levels (EO-PLAN-014).
	 *
	 * @var list<string>
	 */
	public const TIMELINE_ZOOMS = array( 'day', 'week', 'month', 'quarter' );

	/**
	 * Calendar ranges (SCR-PLAN-01).
	 *
	 * @var list<string>
	 */
	public const CALENDAR_VIEWS = array( 'month', 'week' );

	/**
	 * Calendar modes: by planned date or by publish date (EO-PLAN-040, R144).
	 *
	 * @var list<string>
	 */
	public const CALENDAR_MODES = array( 'planning', 'scheduled' );

	/**
	 * Row heights of the Plan List (R854).
	 *
	 * @var list<string>
	 */
	public const LIST_DENSITIES = array( 'comfortable', 'compact' );

	/**
	 * Plan page views, for the remembered last view (R43, M1-T66).
	 *
	 * @var list<string>
	 */
	public const PLAN_VIEWS = array( 'calendar', 'board', 'list', 'timeline' );

	/**
	 * Board "Card fields" and whether each shows by default (SCR-PLAN-02, R121: the reference
	 * ID is off by default). Mirrors `DEFAULT_CARD_FIELDS` in common/components/TaskCard.js.
	 *
	 * @var array<string, bool>
	 */
	public const BOARD_FIELDS = array(
		'ref'      => false,
		'campaign' => true,
		'step'     => true,
		'sites'    => true,
		'due'      => true,
	);

	private const MAX_COLUMNS   = 50;
	private const MAX_COLLAPSED = 500;

	/**
	 * Effective notification preferences: event defaults, then site defaults
	 * (`eorb_settings_general.notifications`), then the user's own overrides.
	 *
	 * @param int $user_id User ID.
	 * @return array<string, Toggle>
	 */
	public function notifications( int $user_id ): array {
		$effective = $this->site_notification_defaults();

		foreach ( $this->stored_notifications( $user_id ) as $event => $toggle ) {
			if ( isset( $effective[ $event ] ) ) {
				$effective[ $event ] = array_merge( $effective[ $event ], $toggle );
			}
		}

		foreach ( EventTypes::email_locked_events() as $event ) {
			if ( isset( $effective[ $event ] ) ) {
				$effective[ $event ]['email'] = true;
			}
		}

		return $effective;
	}

	/**
	 * Plan view preferences with defaults filled in. Empty `list_columns` means "the List defaults".
	 *
	 * @param int $user_id User ID.
	 * @return PlanPrefs
	 */
	public function plan( int $user_id ): array {
		$clean    = $this->clean_plan( $this->read_json( $user_id, self::PLAN_KEY ), $ignored );
		$defaults = self::plan_defaults();

		return array(
			'list_columns'       => $clean['list_columns'] ?? $defaults['list_columns'],
			'timeline_zoom'      => $clean['timeline_zoom'] ?? $defaults['timeline_zoom'],
			'timeline_collapsed' => $clean['timeline_collapsed'] ?? $defaults['timeline_collapsed'],
			'calendar_view'      => $clean['calendar_view'] ?? $defaults['calendar_view'],
			'last_view'          => $clean['last_view'] ?? $defaults['last_view'],
			'board_folded'       => $clean['board_folded'] ?? $defaults['board_folded'],
			'board_fields'       => array_merge( $defaults['board_fields'], $clean['board_fields'] ?? array() ),
			'calendar_mode'      => $clean['calendar_mode'] ?? $defaults['calendar_mode'],
			'calendar_tray'      => $clean['calendar_tray'] ?? $defaults['calendar_tray'],
			'list_hierarchy'     => $clean['list_hierarchy'] ?? $defaults['list_hierarchy'],
			'list_expanded'      => $clean['list_expanded'] ?? $defaults['list_expanded'],
			'list_density'       => $clean['list_density'] ?? $defaults['list_density'],
		);
	}

	/**
	 * Task page preferences with defaults filled in (M1-T70): the right panel starts open, and
	 * so does the Brief beside the draft when the task has a brief (M1-T49, EO-BRF-002).
	 *
	 * @param int $user_id User ID.
	 * @return TaskPagePrefs
	 */
	public function task_page( int $user_id ): array {
		$clean = $this->clean_task_page( $this->read_json( $user_id, self::TASK_PAGE_KEY ), $ignored );

		return array(
			'rail_collapsed'   => $clean['rail_collapsed'] ?? false,
			'brief_panel_open' => $clean['brief_panel_open'] ?? true,
			'field_order'      => $clean['field_order'] ?? array(),
		);
	}

	/**
	 * Every set, as `GET /me/preferences` returns them.
	 *
	 * @param int $user_id User ID.
	 * @return array{notifications: array<string, Toggle>, plan: PlanPrefs, task_page: TaskPagePrefs}
	 */
	public function all( int $user_id ): array {
		return array(
			'notifications' => $this->notifications( $user_id ),
			'plan'          => $this->plan( $user_id ),
			'task_page'     => $this->task_page( $user_id ),
		);
	}

	/**
	 * Validate a partial change. Returns field => message for every problem; empty when valid.
	 *
	 * @param mixed $notifications `notifications` from the request, or null.
	 * @param mixed $plan          `plan` from the request, or null.
	 * @param mixed $task_page     `task_page` from the request, or null.
	 * @return array<string, string>
	 */
	public function validate( $notifications, $plan, $task_page = null ): array {
		$errors = array();

		if ( null !== $notifications ) {
			$this->clean_notifications( $notifications, $errors );
		}
		if ( null !== $plan ) {
			$this->clean_plan( $plan, $errors );
		}
		if ( null !== $task_page ) {
			$this->clean_task_page( $task_page, $errors );
		}

		return $errors;
	}

	/**
	 * Merge a validated partial change into the stored overrides.
	 *
	 * @param int   $user_id        User ID.
	 * @param mixed $notifications `notifications` from the request, or null.
	 * @param mixed $plan          `plan` from the request, or null.
	 * @param mixed $task_page     `task_page` from the request, or null.
	 */
	public function update( int $user_id, $notifications, $plan, $task_page = null ): void {
		if ( null !== $notifications ) {
			$stored = $this->stored_notifications( $user_id );
			foreach ( $this->clean_notifications( $notifications, $errors ) as $event => $toggle ) {
				$stored[ $event ] = array_merge( $stored[ $event ] ?? array(), $toggle );
			}
			update_user_option( $user_id, self::NOTIFICATIONS_KEY, Json::encode( $stored ) );
		}

		if ( null !== $plan ) {
			$stored = $this->clean_plan( $this->read_json( $user_id, self::PLAN_KEY ), $ignored );
			foreach ( $this->clean_plan( $plan, $errors ) as $key => $value ) {
				$stored[ $key ] = $value;
			}
			update_user_option( $user_id, self::PLAN_KEY, Json::encode( $stored ) );
		}

		if ( null !== $task_page ) {
			$stored = $this->clean_task_page( $this->read_json( $user_id, self::TASK_PAGE_KEY ), $ignored );
			foreach ( $this->clean_task_page( $task_page, $errors ) as $key => $value ) {
				if ( 'field_order' === $key && is_array( $value ) ) {
					// One post type at a time: an empty list goes back to the shared order.
					$orders = is_array( $stored['field_order'] ?? null ) ? $stored['field_order'] : array();
					foreach ( $value as $post_type => $keys ) {
						if ( array() === $keys ) {
							unset( $orders[ $post_type ] );
						} else {
							$orders[ $post_type ] = $keys;
						}
					}
					$stored['field_order'] = $orders;
					continue;
				}
				$stored[ $key ] = $value;
			}
			update_user_option( $user_id, self::TASK_PAGE_KEY, Json::encode( $stored ) );
		}
	}

	/**
	 * Site defaults: event defaults overlaid with Settings › General › Notifications.
	 *
	 * @return array<string, Toggle>
	 */
	public function site_notification_defaults(): array {
		$defaults = array();
		foreach ( EventTypes::email_defaults() as $event => $email ) {
			$defaults[ $event ] = array(
				'in_app' => true,
				'email'  => $email,
			);
		}

		$general = get_option( 'eorb_settings_general', array() );
		$site    = is_array( $general ) && isset( $general['notifications'] ) && is_array( $general['notifications'] )
			? $general['notifications']
			: array();

		foreach ( $site as $event => $toggle ) {
			if ( ! isset( $defaults[ $event ] ) || ! is_array( $toggle ) ) {
				continue;
			}
			foreach ( array( 'in_app', 'email' ) as $channel ) {
				if ( isset( $toggle[ $channel ] ) && is_bool( $toggle[ $channel ] ) ) {
					$defaults[ $event ][ $channel ] = $toggle[ $channel ];
				}
			}
		}

		return $defaults;
	}

	/**
	 * Defaults for the Plan preferences.
	 *
	 * @return PlanPrefs
	 */
	public static function plan_defaults(): array {
		return array(
			'list_columns'       => array(),
			'timeline_zoom'      => 'month',
			'timeline_collapsed' => array(),
			'calendar_view'      => 'month',
			'last_view'          => 'calendar',
			'board_folded'       => array( 'published' ),
			'board_fields'       => self::BOARD_FIELDS,
			'calendar_mode'      => 'planning',
			'calendar_tray'      => true,
			'list_hierarchy'     => false,
			'list_expanded'      => array(),
			'list_density'       => 'comfortable',
		);
	}

	/**
	 * The user's stored notification overrides, cleaned.
	 *
	 * @param int $user_id User ID.
	 * @return array<string, array{in_app?: bool, email?: bool}>
	 */
	private function stored_notifications( int $user_id ): array {
		return $this->clean_notifications( $this->read_json( $user_id, self::NOTIFICATIONS_KEY ), $ignored, false );
	}

	/**
	 * Keep the valid part of a notifications object; collect messages for the rest.
	 * Turning off an always-on email is ignored, not refused (TC-CORE-010f). In input, an event
	 * that shares another's preference (`sent_back`, R94) writes that row; stored values of
	 * such events are ignored.
	 *
	 * @param mixed                      $value       Input.
	 * @param array<string, string>|null $errors      Collected errors (by reference).
	 * @param bool                       $map_aliases Map alias events onto their preference row.
	 * @param-out array<string, string> $errors
	 * @return array<string, array{in_app?: bool, email?: bool}>
	 */
	private function clean_notifications( $value, ?array &$errors, bool $map_aliases = true ): array {
		$errors   = $errors ?? array();
		$clean    = array();
		$defaults = EventTypes::email_defaults();
		$locked   = EventTypes::email_locked_events();

		if ( ! is_array( $value ) ) {
			$errors['notifications'] = __( 'Notifications must be an object.', 'editorialorbit' );
			return $clean;
		}

		foreach ( $value as $event => $toggle ) {
			$field = 'notifications.' . $event;
			if ( $map_aliases && is_string( $event ) ) {
				$event = EventTypes::preference_key( $event );
			}
			if ( ! is_string( $event ) || ! isset( $defaults[ $event ] ) ) {
				$errors[ $field ] = __( 'This isn\'t a notification you can change.', 'editorialorbit' );
				continue;
			}
			if ( ! is_array( $toggle ) ) {
				$errors[ $field ] = __( 'Each notification needs in_app and email on or off.', 'editorialorbit' );
				continue;
			}

			foreach ( $toggle as $channel => $on ) {
				if ( 'in_app' !== $channel && 'email' !== $channel ) {
					$errors[ $field . '.' . $channel ] = __( 'Use in_app or email.', 'editorialorbit' );
					continue;
				}
				if ( ! is_bool( $on ) ) {
					$errors[ $field . '.' . $channel ] = __( 'Use true or false.', 'editorialorbit' );
					continue;
				}
				if ( 'email' === $channel && in_array( $event, $locked, true ) ) {
					continue;
				}
				$clean[ $event ][ $channel ] = $on;
			}
		}

		return $clean;
	}

	/**
	 * Keep the valid part of a plan object; collect messages for the rest.
	 *
	 * @param mixed                      $value  Input.
	 * @param array<string, string>|null $errors Collected errors (by reference).
	 * @param-out array<string, string> $errors
	 * @return array{list_columns?: list<string>, timeline_zoom?: string, timeline_collapsed?: list<int>, calendar_view?: string, last_view?: string, board_folded?: list<string>, board_fields?: array<string, bool>, calendar_mode?: string, calendar_tray?: bool, list_hierarchy?: bool, list_expanded?: list<int>, list_density?: string}
	 */
	private function clean_plan( $value, ?array &$errors ): array {
		$errors = $errors ?? array();
		$clean  = array();

		if ( ! is_array( $value ) ) {
			$errors['plan'] = __( 'Plan preferences must be an object.', 'editorialorbit' );
			return $clean;
		}

		foreach ( $value as $key => $item ) {
			$field = 'plan.' . $key;
			switch ( $key ) {
				case 'list_columns':
					$columns = self::clean_columns( $item );
					if ( null === $columns ) {
						$errors[ $field ] = __( 'Choose up to 50 columns by their keys.', 'editorialorbit' );
						break;
					}
					$clean['list_columns'] = $columns;
					break;
				case 'timeline_zoom':
					if ( ! is_string( $item ) || ! in_array( $item, self::TIMELINE_ZOOMS, true ) ) {
						$errors[ $field ] = __( 'Use day, week, month or quarter.', 'editorialorbit' );
						break;
					}
					$clean['timeline_zoom'] = $item;
					break;
				case 'timeline_collapsed':
					$ids = self::clean_ids( $item );
					if ( null === $ids ) {
						$errors[ $field ] = __( 'Use a list of up to 500 IDs.', 'editorialorbit' );
						break;
					}
					$clean['timeline_collapsed'] = $ids;
					break;
				case 'calendar_view':
					if ( ! is_string( $item ) || ! in_array( $item, self::CALENDAR_VIEWS, true ) ) {
						$errors[ $field ] = __( 'Use month or week.', 'editorialorbit' );
						break;
					}
					$clean['calendar_view'] = $item;
					break;
				case 'last_view':
					if ( ! is_string( $item ) || ! in_array( $item, self::PLAN_VIEWS, true ) ) {
						$errors[ $field ] = __( 'Use calendar, board, list or timeline.', 'editorialorbit' );
						break;
					}
					$clean['last_view'] = $item;
					break;
				case 'board_folded':
					$slugs = self::clean_slugs( $item );
					if ( null === $slugs ) {
						$errors[ $field ] = __( 'Use a list of up to 50 status slugs.', 'editorialorbit' );
						break;
					}
					$clean['board_folded'] = $slugs;
					break;
				case 'board_fields':
					$fields = self::clean_board_fields( $item );
					if ( null === $fields ) {
						$errors[ $field ] = __( 'Use ref, campaign, step, sites or due, each true or false.', 'editorialorbit' );
						break;
					}
					$clean['board_fields'] = $fields;
					break;
				case 'calendar_mode':
					if ( ! is_string( $item ) || ! in_array( $item, self::CALENDAR_MODES, true ) ) {
						$errors[ $field ] = __( 'Use planning or scheduled.', 'editorialorbit' );
						break;
					}
					$clean['calendar_mode'] = $item;
					break;
				case 'calendar_tray':
					if ( ! is_bool( $item ) ) {
						$errors[ $field ] = __( 'Use true or false.', 'editorialorbit' );
						break;
					}
					$clean['calendar_tray'] = $item;
					break;
				case 'list_hierarchy':
					if ( ! is_bool( $item ) ) {
						$errors[ $field ] = __( 'Use true or false.', 'editorialorbit' );
						break;
					}
					$clean['list_hierarchy'] = $item;
					break;
				case 'list_expanded':
					$ids = self::clean_ids( $item );
					if ( null === $ids ) {
						$errors[ $field ] = __( 'Use a list of up to 500 IDs.', 'editorialorbit' );
						break;
					}
					$clean['list_expanded'] = $ids;
					break;
				case 'list_density':
					if ( ! is_string( $item ) || ! in_array( $item, self::LIST_DENSITIES, true ) ) {
						$errors[ $field ] = __( 'Use comfortable or compact.', 'editorialorbit' );
						break;
					}
					$clean['list_density'] = $item;
					break;
				default:
					$errors[ $field ] = __( 'This isn\'t a Plan preference.', 'editorialorbit' );
			}
		}

		return $clean;
	}

	/**
	 * Keep the valid part of a task page object; collect messages for the rest. Besides the
	 * switches it takes `field_order`: post type → row keys (M1-T71).
	 *
	 * @param mixed                      $value  Input.
	 * @param array<string, string>|null $errors Collected errors (by reference).
	 * @param-out array<string, string> $errors
	 * @return array{rail_collapsed?: bool, brief_panel_open?: bool, field_order?: array<string, list<string>>}
	 */
	private function clean_task_page( $value, ?array &$errors ): array {
		$errors = $errors ?? array();
		$clean  = array();

		if ( ! is_array( $value ) ) {
			$errors['task_page'] = __( 'Task page preferences must be an object.', 'editorialorbit' );
			return $clean;
		}

		foreach ( $value as $key => $item ) {
			$field = 'task_page.' . $key;
			if ( 'field_order' === $key ) {
				$orders = self::clean_field_orders( $item );
				if ( null === $orders ) {
					$errors[ $field ] = __( 'Use post types, each with a list of up to 200 field keys.', 'editorialorbit' );
					continue;
				}
				$clean['field_order'] = $orders;
				continue;
			}
			if ( ! in_array( $key, self::TASK_PAGE_FLAGS, true ) ) {
				$errors[ $field ] = __( 'This isn\'t a task page preference.', 'editorialorbit' );
				continue;
			}
			if ( ! is_bool( $item ) ) {
				$errors[ $field ] = __( 'Use true or false.', 'editorialorbit' );
				continue;
			}
			if ( 'rail_collapsed' === $key ) {
				$clean['rail_collapsed'] = $item;
			} else {
				$clean['brief_panel_open'] = $item;
			}
		}

		return $clean;
	}

	/**
	 * Field orders by post type: `{post_type: ["label:audience", "field:tagline"]}`. An empty
	 * list (or null) for a post type stays empty, meaning "clear it".
	 *
	 * @param mixed $value Input.
	 * @return array<string, list<string>>|null Null when invalid.
	 */
	private static function clean_field_orders( $value ): ?array {
		if ( ! is_array( $value ) || ( array() !== $value && array_is_list( $value ) ) ) {
			return null;
		}

		$orders = array();
		foreach ( $value as $post_type => $keys ) {
			if ( ! is_string( $post_type ) || 1 !== preg_match( '/^[a-z0-9_\-]{1,20}$/', $post_type ) ) {
				return null;
			}
			$list = self::clean_field_order( null === $keys ? array() : $keys );
			if ( null === $list ) {
				return null;
			}
			$orders[ $post_type ] = $list;
		}

		return $orders;
	}

	/**
	 * One field order: unique `label:…` / `field:…` keys, at most 200.
	 *
	 * @param mixed $value Input.
	 * @return list<string>|null Null when invalid.
	 */
	public static function clean_field_order( $value ): ?array {
		if ( ! is_array( $value ) || count( $value ) > self::MAX_FIELD_ORDER || ! array_is_list( $value ) ) {
			return null;
		}

		$keys = array();
		foreach ( $value as $key ) {
			if ( ! is_string( $key ) || 1 !== preg_match( self::FIELD_ORDER_KEY, $key ) ) {
				return null;
			}
			$keys[ $key ] = true;
		}

		return array_keys( $keys );
	}

	/**
	 * Column keys: unique, `^[a-z0-9_:.-]{1,64}$`, at most 50.
	 *
	 * @param mixed $value Input.
	 * @return list<string>|null Null when invalid.
	 */
	private static function clean_columns( $value ): ?array {
		if ( ! is_array( $value ) || count( $value ) > self::MAX_COLUMNS || ! array_is_list( $value ) ) {
			return null;
		}

		$columns = array();
		foreach ( $value as $column ) {
			if ( ! is_string( $column ) || 1 !== preg_match( '/^[a-z0-9_:.\-]{1,64}$/', $column ) ) {
				return null;
			}
			$columns[ $column ] = true;
		}

		return array_keys( $columns );
	}

	/**
	 * Status slugs for folded Board columns: unique, `^[a-z0-9_-]{1,64}$`, at most 50. Custom
	 * statuses count too, so slugs are checked by shape, not against the Settings list.
	 *
	 * @param mixed $value Input.
	 * @return list<string>|null Null when invalid.
	 */
	private static function clean_slugs( $value ): ?array {
		if ( ! is_array( $value ) || count( $value ) > self::MAX_COLUMNS || ! array_is_list( $value ) ) {
			return null;
		}

		$slugs = array();
		foreach ( $value as $slug ) {
			if ( ! is_string( $slug ) || 1 !== preg_match( '/^[a-z0-9_\-]{1,64}$/', $slug ) ) {
				return null;
			}
			$slugs[ $slug ] = true;
		}

		return array_keys( $slugs );
	}

	/**
	 * Board "Card fields": a map of BOARD_FIELDS keys to true or false. Fields left out keep
	 * their defaults when read.
	 *
	 * @param mixed $value Input.
	 * @return array<string, bool>|null Null when invalid.
	 */
	private static function clean_board_fields( $value ): ?array {
		if ( ! is_array( $value ) || ( array() !== $value && array_is_list( $value ) ) ) {
			return null;
		}

		$fields = array();
		foreach ( $value as $key => $on ) {
			if ( ! is_string( $key ) || ! array_key_exists( $key, self::BOARD_FIELDS ) || ! is_bool( $on ) ) {
				return null;
			}
			$fields[ $key ] = $on;
		}

		return $fields;
	}

	/**
	 * Positive integer IDs, unique, at most 500.
	 *
	 * @param mixed $value Input.
	 * @return list<int>|null Null when invalid.
	 */
	private static function clean_ids( $value ): ?array {
		if ( ! is_array( $value ) || count( $value ) > self::MAX_COLLAPSED || ! array_is_list( $value ) ) {
			return null;
		}

		$ids = array();
		foreach ( $value as $id ) {
			if ( ! is_int( $id ) || $id < 1 ) {
				return null;
			}
			$ids[ $id ] = true;
		}

		return array_keys( $ids );
	}

	/**
	 * A stored JSON preference as an array.
	 *
	 * @param int    $user_id User ID.
	 * @param string $key    Option name.
	 * @return array<mixed>
	 */
	private function read_json( int $user_id, string $key ): array {
		$raw = get_user_option( $key, $user_id );

		if ( is_array( $raw ) ) {
			return $raw;
		}

		$decoded = Json::decode_or( is_string( $raw ) ? $raw : null, array() );

		return is_array( $decoded ) ? $decoded : array();
	}
}
