<?php
/**
 * Saved view rules: validation, who sees what, pins and filter values that no longer exist.
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\SavedViews;

use EditorialOrbit\Core\Labels\LabelTypeRegistry;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

/**
 * EO-PLAN-015. The owner changes and deletes a view; everyone it is shared with (by role or by
 * user) sees it read-only and may duplicate it. Pins are per person (user meta
 * `eorb_saved_view_pins`), so anyone may pin a view they can see.
 *
 * `state` (data-model.md §3.12) holds the Plan filters by their filter ID (the `f[…]` URL keys,
 * FilterBar values), the search, and the layout's own choices: `sort {orderby, order}`, `zoom`,
 * `mode`, `lanes`, `per_page`, `columns`, `colour_by`.
 *
 * @phpstan-type Dropped array{filter: string, value: string}
 */
class SavedViewService {

	/**
	 * User meta with the IDs of the views a person pinned.
	 */
	public const PINS_META = 'eorb_saved_view_pins';

	/**
	 * Largest stored state, in bytes of JSON.
	 */
	public const STATE_MAX_BYTES = 16384;

	/**
	 * Most roles or users a view can be shared with.
	 */
	public const SHARE_MAX = 200;

	/**
	 * Sort columns (rest-api.md §3, `GET /tasks` `orderby`).
	 *
	 * @var list<string>
	 */
	public const ORDERBY = array( 'title', 'status', 'post_type', 'assignee', 'step', 'planned_at', 'due_at', 'campaign', 'updated_at' );

	/**
	 * Storage.
	 *
	 * @var SavedViewRepository
	 */
	private SavedViewRepository $views;

	/**
	 * Campaigns, to drop deleted ones from filters.
	 *
	 * @var CampaignRepository|null
	 */
	private ?CampaignRepository $campaigns;

	/**
	 * Statuses, to drop deleted ones from filters.
	 *
	 * @var StatusRegistry|null
	 */
	private ?StatusRegistry $statuses;

	/**
	 * Label types, to drop deleted ones from filters.
	 *
	 * @var LabelTypeRegistry|null
	 */
	private ?LabelTypeRegistry $label_types;

	/**
	 * Build the service.
	 *
	 * @param SavedViewRepository     $views       Storage.
	 * @param CampaignRepository|null $campaigns   Campaigns.
	 * @param StatusRegistry|null     $statuses    Statuses.
	 * @param LabelTypeRegistry|null  $label_types Label types.
	 */
	public function __construct( SavedViewRepository $views, ?CampaignRepository $campaigns = null, ?StatusRegistry $statuses = null, ?LabelTypeRegistry $label_types = null ) {
		$this->views       = $views;
		$this->campaigns   = $campaigns;
		$this->statuses    = $statuses;
		$this->label_types = $label_types;
	}

	/**
	 * The views a user sees in a namespace: their own and those shared with them.
	 *
	 * @param int    $user_id    User ID.
	 * @param string $view_space Namespace (`plan`, `library`).
	 * @return list<SavedView>
	 */
	public function visible_to( int $user_id, string $view_space ): array {
		$roles = self::roles_of( $user_id );

		return array_values(
			array_filter(
				$this->views->own_and_shared( $user_id, $view_space ),
				static fn( SavedView $view ): bool => $view->is_visible_to( $user_id, $roles )
			)
		);
	}

	/**
	 * One view, when it exists.
	 *
	 * @param int $id View ID.
	 */
	public function get( int $id ): ?SavedView {
		return $this->views->get( $id );
	}

	/**
	 * Whether a user may open a view.
	 *
	 * @param SavedView $view    View.
	 * @param int       $user_id User ID.
	 */
	public function can_view( SavedView $view, int $user_id ): bool {
		return $view->is_visible_to( $user_id, self::roles_of( $user_id ) );
	}

	/**
	 * Create a view owned by a user.
	 *
	 * @param int                  $user_id Owner.
	 * @param array<string, mixed> $input   Request fields.
	 * @throws RestError `400 rest_invalid_param`.
	 */
	public function create( int $user_id, array $input ): SavedView {
		$fields = self::with_both_share_lists( $this->clean( $input, true ), array(), array() );
		$id     = $this->views->insert( $user_id, $fields );
		$view   = $this->views->get( $id );
		if ( null === $view ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that.', 'editorialorbit' ), 404 );
		}

		return $view;
	}

	/**
	 * Change a view (the owner only; checked by the route).
	 *
	 * @param SavedView            $view  View.
	 * @param array<string, mixed> $input Request fields; those absent stay.
	 * @throws RestError `400 rest_invalid_param`.
	 */
	public function update( SavedView $view, array $input ): SavedView {
		$fields = self::with_both_share_lists( $this->clean( $input, false ), $view->shared_roles, $view->shared_users );
		$this->views->update( $view->id, $fields );

		return $this->views->get( $view->id ) ?? $view;
	}

	/**
	 * Delete a view for everyone, and drop it from the deleter's pins.
	 *
	 * @param SavedView $view    View.
	 * @param int       $user_id Who deletes it.
	 */
	public function delete( SavedView $view, int $user_id ): void {
		$this->views->delete( $view->id );
		$this->set_pinned( $user_id, $view->id, false );
	}

	/**
	 * Copy a view for a user (an editable copy of a shared one): not shared, "{name} (copy)".
	 *
	 * @param SavedView   $view    View.
	 * @param int         $user_id New owner.
	 * @param string|null $name    Name of the copy.
	 * @throws RestError `400 rest_invalid_param`.
	 */
	public function duplicate( SavedView $view, int $user_id, ?string $name ): SavedView {
		if ( null === $name || '' === trim( $name ) ) {
			/* translators: %s: name of the saved view that was copied. */
			$name = sprintf( __( '%s (copy)', 'editorialorbit' ), $view->name );
			$name = mb_substr( $name, 0, SavedView::NAME_MAX );
		}

		return $this->create(
			$user_id,
			array(
				'name'      => $name,
				'namespace' => $view->namespace,
				'view_type' => $view->view_type,
				'state'     => $view->state,
			)
		);
	}

	/**
	 * The IDs a user pinned.
	 *
	 * @param int $user_id User ID.
	 * @return list<int>
	 */
	public function pins( int $user_id ): array {
		$stored = get_user_meta( $user_id, self::PINS_META, true );
		$list   = is_string( $stored ) && '' !== $stored ? Json::decode_or( $stored, array() ) : $stored;
		if ( ! is_array( $list ) ) {
			return array();
		}

		return array_values( array_unique( array_filter( array_map( 'intval', $list ), static fn( int $id ): bool => $id > 0 ) ) );
	}

	/**
	 * Pin or unpin a view for a user.
	 *
	 * @param int  $user_id User ID.
	 * @param int  $view_id View ID.
	 * @param bool $pinned  Pinned.
	 */
	public function set_pinned( int $user_id, int $view_id, bool $pinned ): void {
		$pins = array_values( array_filter( $this->pins( $user_id ), static fn( int $id ): bool => $id !== $view_id ) );
		if ( $pinned ) {
			$pins[] = $view_id;
		}
		if ( $pins === $this->pins( $user_id ) ) {
			return;
		}
		update_user_meta( $user_id, self::PINS_META, Json::encode( $pins ) );
	}

	/**
	 * The view's state with filter values that no longer exist taken out (EO-PLAN-015 AC4):
	 * deleted campaigns, statuses, label types and people.
	 *
	 * @param array<string, mixed> $state State.
	 * @return array{state: array<string, mixed>, dropped: list<Dropped>}
	 */
	public function without_missing_values( array $state ): array {
		$dropped = array();
		$filters = isset( $state['filters'] ) && is_array( $state['filters'] ) ? $state['filters'] : array();

		foreach ( $filters as $filter => $value ) {
			$filter = (string) $filter;
			if ( str_starts_with( $filter, 'label:' ) ) {
				if ( null !== $this->label_types && ! $this->label_type_exists( substr( $filter, 6 ) ) ) {
					foreach ( self::as_list( $value ) as $item ) {
						$dropped[] = array(
							'filter' => $filter,
							'value'  => $item,
						);
					}
					unset( $filters[ $filter ] );
				}
				continue;
			}

			$exists = $this->exists_check( $filter );
			if ( null === $exists ) {
				continue;
			}

			if ( is_array( $value ) ) {
				$kept = array();
				foreach ( self::as_list( $value ) as $item ) {
					if ( $exists( $item ) ) {
						$kept[] = $item;
					} else {
						$dropped[] = array(
							'filter' => $filter,
							'value'  => $item,
						);
					}
				}
				if ( array() === $kept ) {
					unset( $filters[ $filter ] );
				} else {
					$filters[ $filter ] = $kept;
				}
			} elseif ( is_scalar( $value ) && ! $exists( (string) $value ) ) {
				$dropped[] = array(
					'filter' => $filter,
					'value'  => (string) $value,
				);
				unset( $filters[ $filter ] );
			}
		}

		if ( array() !== $dropped ) {
			$state['filters'] = $filters;
		}

		return array(
			'state'   => $state,
			'dropped' => $dropped,
		);
	}

	/**
	 * Check and normalise request fields.
	 *
	 * @param array<string, mixed> $input    Request fields.
	 * @param bool                 $creating `name` is required on create.
	 * @return array<string, mixed>
	 * @throws RestError `400 rest_invalid_param` with every problem in `data.params`.
	 */
	public function clean( array $input, bool $creating ): array {
		$fields = array();
		$errors = array();

		if ( $creating || array_key_exists( 'name', $input ) ) {
			$name = isset( $input['name'] ) && is_string( $input['name'] ) ? trim( sanitize_text_field( $input['name'] ) ) : '';
			if ( '' === $name ) {
				$errors['name'] = __( 'Give the view a name.', 'editorialorbit' );
			} elseif ( mb_strlen( $name ) > SavedView::NAME_MAX ) {
				/* translators: %d: maximum number of characters. */
				$errors['name'] = sprintf( __( 'Use %d characters or fewer.', 'editorialorbit' ), SavedView::NAME_MAX );
			} else {
				$fields['name'] = $name;
			}
		}

		if ( $creating || array_key_exists( 'namespace', $input ) ) {
			$namespace = isset( $input['namespace'] ) && is_string( $input['namespace'] ) ? $input['namespace'] : 'plan';
			if ( in_array( $namespace, SavedView::NAMESPACES, true ) ) {
				$fields['namespace'] = $namespace;
			} else {
				$errors['namespace'] = __( 'Unknown namespace.', 'editorialorbit' );
			}
		}

		if ( $creating || array_key_exists( 'view_type', $input ) ) {
			$type = isset( $input['view_type'] ) && is_string( $input['view_type'] ) ? $input['view_type'] : 'list';
			if ( in_array( $type, SavedView::VIEW_TYPES, true ) ) {
				$fields['view_type'] = $type;
			} else {
				$errors['view_type'] = __( 'Choose Calendar, Board, List or Timeline.', 'editorialorbit' );
			}
		}

		if ( $creating || array_key_exists( 'state', $input ) ) {
			$state = $input['state'] ?? array();
			$clean = is_array( $state ) ? self::clean_state( $state ) : null;
			if ( null === $clean ) {
				$errors['state'] = __( 'The view\'s settings couldn\'t be read.', 'editorialorbit' );
			} elseif ( strlen( Json::encode( (object) $clean ) ) > self::STATE_MAX_BYTES ) {
				$errors['state'] = __( 'This view has too many filters to save.', 'editorialorbit' );
			} else {
				$fields['state'] = $clean;
			}
		}

		if ( array_key_exists( 'shared_roles', $input ) ) {
			$roles = self::clean_roles( $input['shared_roles'] );
			if ( null === $roles ) {
				$errors['shared_roles'] = __( 'Choose roles from the list.', 'editorialorbit' );
			} else {
				$fields['shared_roles'] = $roles;
			}
		}

		if ( array_key_exists( 'shared_users', $input ) ) {
			$users = self::clean_users( $input['shared_users'] );
			if ( null === $users ) {
				$errors['shared_users'] = __( 'Choose people from the list.', 'editorialorbit' );
			} else {
				$fields['shared_users'] = $users;
			}
		}

		if ( array() !== $errors ) {
			throw new RestError(
				'rest_invalid_param',
				/* translators: %s: comma-separated field names. */
				sprintf( __( 'Invalid parameter(s): %s', 'editorialorbit' ), implode( ', ', array_keys( $errors ) ) ),
				400,
				array( 'params' => $errors )
			);
		}

		return $fields;
	}

	/**
	 * The share lists are written together (`is_shared` follows both): fill the one not sent.
	 *
	 * @param array<string, mixed> $fields Clean fields.
	 * @param string[]             $roles  Current roles.
	 * @param int[]                $users  Current users.
	 * @phpstan-param list<string> $roles
	 * @phpstan-param list<int> $users
	 * @return array<string, mixed>
	 */
	private static function with_both_share_lists( array $fields, array $roles, array $users ): array {
		if ( ! isset( $fields['shared_roles'] ) && ! isset( $fields['shared_users'] ) ) {
			return $fields;
		}

		return $fields + array(
			'shared_roles' => $roles,
			'shared_users' => $users,
		);
	}

	/**
	 * Keep the known parts of a state; null when a part has the wrong shape.
	 *
	 * @param array<mixed> $state State from the request.
	 * @return array<string, mixed>|null
	 */
	public static function clean_state( array $state ): ?array {
		$out = array();

		if ( isset( $state['filters'] ) ) {
			if ( ! is_array( $state['filters'] ) ) {
				return null;
			}
			$filters = array();
			foreach ( $state['filters'] as $id => $value ) {
				if ( ! is_string( $id ) || 1 !== preg_match( '/^[a-z0-9_:-]{1,64}$/i', $id ) ) {
					return null;
				}
				$clean = self::clean_filter_value( $value );
				if ( null === $clean ) {
					return null;
				}
				$filters[ $id ] = $clean;
			}
			$out['filters'] = $filters;
		}

		if ( isset( $state['search'] ) ) {
			if ( ! is_string( $state['search'] ) ) {
				return null;
			}
			$search = mb_substr( trim( sanitize_text_field( $state['search'] ) ), 0, 200 );
			if ( '' !== $search ) {
				$out['search'] = $search;
			}
		}

		if ( isset( $state['sort'] ) ) {
			$sort = $state['sort'];
			if ( ! is_array( $sort ) || ! isset( $sort['orderby'] ) || ! in_array( $sort['orderby'], self::ORDERBY, true ) ) {
				return null;
			}
			$out['sort'] = array(
				'orderby' => (string) $sort['orderby'],
				'order'   => isset( $sort['order'] ) && 'desc' === $sort['order'] ? 'desc' : 'asc',
			);
		}

		$enums = array(
			'zoom'      => array( 'day', 'week', 'month', 'quarter' ),
			'mode'      => array( 'planning', 'scheduled' ),
			'colour_by' => array( 'campaign', 'label', 'status' ),
		);
		foreach ( $enums as $key => $allowed ) {
			if ( isset( $state[ $key ] ) ) {
				if ( ! in_array( $state[ $key ], $allowed, true ) ) {
					return null;
				}
				$out[ $key ] = (string) $state[ $key ];
			}
		}

		if ( isset( $state['lanes'] ) ) {
			if ( ! is_string( $state['lanes'] ) || 1 !== preg_match( '/^[a-z0-9_:-]{1,40}$/i', $state['lanes'] ) ) {
				return null;
			}
			$out['lanes'] = $state['lanes'];
		}

		if ( isset( $state['per_page'] ) ) {
			if ( ! in_array( (int) $state['per_page'], array( 25, 50, 100 ), true ) ) {
				return null;
			}
			$out['per_page'] = (int) $state['per_page'];
		}

		if ( isset( $state['columns'] ) ) {
			if ( ! is_array( $state['columns'] ) || count( $state['columns'] ) > 50 ) {
				return null;
			}
			$columns = array();
			foreach ( $state['columns'] as $column ) {
				if ( ! is_string( $column ) || 1 !== preg_match( '/^[a-z0-9_:-]{1,64}$/i', $column ) ) {
					return null;
				}
				$columns[] = $column;
			}
			$out['columns'] = array_values( array_unique( $columns ) );
		}

		return $out;
	}

	/**
	 * One filter value: `true`, a string, a list of strings, or a date range `{from, to}`.
	 *
	 * @param mixed $value Value.
	 * @return bool|string|list<string>|array{from?: string, to?: string}|null Null when invalid.
	 */
	private static function clean_filter_value( $value ) {
		if ( true === $value ) {
			return true;
		}
		if ( is_int( $value ) || ( is_string( $value ) && strlen( $value ) <= 200 ) ) {
			return sanitize_text_field( (string) $value );
		}
		if ( ! is_array( $value ) ) {
			return null;
		}
		if ( array_key_exists( 'from', $value ) || array_key_exists( 'to', $value ) ) {
			$range = array();
			foreach ( array( 'from', 'to' ) as $end ) {
				if ( isset( $value[ $end ] ) && '' !== $value[ $end ] ) {
					if ( ! is_string( $value[ $end ] ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value[ $end ] ) ) {
						return null;
					}
					$range[ $end ] = $value[ $end ];
				}
			}

			return $range;
		}
		if ( count( $value ) > 200 ) {
			return null;
		}
		$list = array();
		foreach ( $value as $item ) {
			if ( ! is_string( $item ) && ! is_int( $item ) ) {
				return null;
			}
			$list[] = sanitize_text_field( (string) $item );
		}

		return array_values( array_filter( $list, static fn( string $item ): bool => '' !== $item ) );
	}

	/**
	 * Role slugs that exist; null when the value isn't a list of them.
	 *
	 * @param mixed $value Value.
	 * @return list<string>|null
	 */
	private static function clean_roles( $value ): ?array {
		if ( null === $value ) {
			return array();
		}
		if ( ! is_array( $value ) || count( $value ) > self::SHARE_MAX ) {
			return null;
		}
		$names = wp_roles()->get_names();
		$out   = array();
		foreach ( $value as $role ) {
			if ( ! is_string( $role ) || ! isset( $names[ $role ] ) ) {
				return null;
			}
			$out[] = $role;
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * User IDs that exist; null when the value isn't a list of them.
	 *
	 * @param mixed $value Value.
	 * @return list<int>|null
	 */
	private static function clean_users( $value ): ?array {
		if ( null === $value ) {
			return array();
		}
		if ( ! is_array( $value ) || count( $value ) > self::SHARE_MAX ) {
			return null;
		}
		$out = array();
		foreach ( $value as $user ) {
			if ( ! is_numeric( $user ) || (int) $user <= 0 || false === get_userdata( (int) $user ) ) {
				return null;
			}
			$out[] = (int) $user;
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * A check that a filter value still exists, or null for filters that are never dropped.
	 *
	 * @param string $filter Filter ID.
	 * @return (callable(string): bool)|null
	 */
	private function exists_check( string $filter ): ?callable {
		switch ( $filter ) {
			case 'campaign':
				$campaigns = $this->campaigns;
				return null === $campaigns ? null : static fn( string $id ): bool => null !== $campaigns->get( (int) $id );
			case 'status':
				$statuses = $this->statuses;
				return null === $statuses ? null : static fn( string $slug ): bool => $statuses->exists( $slug );
			case 'assignee':
			case 'author':
				return static fn( string $id ): bool => ! is_numeric( $id ) || false !== get_userdata( (int) $id );
			default:
				return null;
		}
	}

	/**
	 * Whether a label type slug is still in use.
	 *
	 * @param string $slug Slug.
	 */
	private function label_type_exists( string $slug ): bool {
		if ( null === $this->label_types ) {
			return true;
		}
		foreach ( $this->label_types->all() as $type ) {
			if ( $type->slug === $slug ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A filter value as a list of strings.
	 *
	 * @param mixed $value Value.
	 * @return list<string>
	 */
	private static function as_list( $value ): array {
		if ( is_array( $value ) ) {
			return array_values( array_map( 'strval', array_filter( $value, 'is_scalar' ) ) );
		}

		return is_scalar( $value ) ? array( (string) $value ) : array();
	}

	/**
	 * A user's roles.
	 *
	 * @param int $user_id User ID.
	 * @return list<string>
	 */
	private static function roles_of( int $user_id ): array {
		$user = get_userdata( $user_id );

		return false === $user ? array() : array_values( array_map( 'strval', $user->roles ) );
	}
}
