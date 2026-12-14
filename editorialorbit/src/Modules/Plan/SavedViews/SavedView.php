<?php
/**
 * One saved view (`eorb_saved_views`, data-model.md §3.12).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\SavedViews;

use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable value; the repository builds it. `state` is the Plan state the view reopens
 * (filters, search, sort, zoom, mode, lanes, columns; SavedViewState). A view is shared when
 * it names at least one role or user.
 */
final class SavedView {

	/**
	 * Longest name (EO-PLAN-015).
	 */
	public const NAME_MAX = 80;

	/**
	 * Namespaces (rest-api.md: analytics keeps its own saved reports).
	 *
	 * @var list<string>
	 */
	public const NAMESPACES = array( 'plan', 'library' );

	/**
	 * Layouts a Plan view can open in (R43).
	 *
	 * @var list<string>
	 */
	public const VIEW_TYPES = array( 'calendar', 'board', 'list', 'timeline' );

	/**
	 * Build the value.
	 *
	 * @param int                  $id           ID.
	 * @param int                  $owner_id     Owner.
	 * @param string               $namespace    `plan` or `library`.
	 * @param string               $name         Name, up to 80 characters.
	 * @param string               $view_type    Layout.
	 * @param array<string, mixed> $state        Plan state.
	 * @param string[]             $shared_roles Roles it is shared with.
	 * @param int[]                $shared_users Users it is shared with.
	 * @param string               $created_at   UTC.
	 * @param string               $updated_at   UTC.
	 * @phpstan-param list<string> $shared_roles
	 * @phpstan-param list<int> $shared_users
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $owner_id,
		public readonly string $namespace, // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.namespaceFound -- the column name (data-model.md §3.12).
		public readonly string $name,
		public readonly string $view_type,
		public readonly array $state,
		public readonly array $shared_roles,
		public readonly array $shared_users,
		public readonly string $created_at,
		public readonly string $updated_at
	) {}

	/**
	 * Build from a database row.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	public static function from_row( array $row ): self {
		$state = Json::decode_or( isset( $row['state'] ) ? (string) $row['state'] : null, array() );
		$roles = Json::decode_or( isset( $row['shared_roles'] ) ? (string) $row['shared_roles'] : null, array() );
		$users = Json::decode_or( isset( $row['shared_users'] ) ? (string) $row['shared_users'] : null, array() );

		return new self(
			(int) ( $row['id'] ?? 0 ),
			(int) ( $row['owner_id'] ?? 0 ),
			(string) ( $row['namespace'] ?? 'plan' ),
			(string) ( $row['name'] ?? '' ),
			(string) ( $row['view_type'] ?? 'list' ),
			is_array( $state ) ? self::string_keys( $state ) : array(),
			is_array( $roles ) ? array_values( array_filter( array_map( 'strval', $roles ), static fn( string $role ): bool => '' !== $role ) ) : array(),
			is_array( $users ) ? array_values( array_filter( array_map( 'intval', $users ), static fn( int $user ): bool => $user > 0 ) ) : array(),
			(string) ( $row['created_at'] ?? '' ),
			(string) ( $row['updated_at'] ?? '' )
		);
	}

	/**
	 * Whether anyone but the owner sees it.
	 */
	public function is_shared(): bool {
		return array() !== $this->shared_roles || array() !== $this->shared_users;
	}

	/**
	 * Whether a user owns it.
	 *
	 * @param int $user_id User ID.
	 */
	public function is_owned_by( int $user_id ): bool {
		return $user_id > 0 && $this->owner_id === $user_id;
	}

	/**
	 * Whether a user may open it: the owner, or someone it is shared with by user or role.
	 *
	 * @param int      $user_id User ID.
	 * @param string[] $roles   The user's roles.
	 * @phpstan-param list<string> $roles
	 */
	public function is_visible_to( int $user_id, array $roles ): bool {
		if ( $this->is_owned_by( $user_id ) ) {
			return true;
		}

		return in_array( $user_id, $this->shared_users, true ) || array() !== array_intersect( $roles, $this->shared_roles );
	}

	/**
	 * Keep string keys only (JSON objects decode to arrays).
	 *
	 * @param array<mixed> $value Decoded object.
	 * @return array<string, mixed>
	 */
	private static function string_keys( array $value ): array {
		$out = array();
		foreach ( $value as $key => $item ) {
			if ( is_string( $key ) ) {
				$out[ $key ] = $item;
			}
		}

		return $out;
	}
}
