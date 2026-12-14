<?php
/**
 * Reads `eorb_settings_branding` with the defaults of settings-schema.md §11.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\FocusedAdmin;

use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only view of the Branding settings, shared by every Focused admin part. Saving belongs to
 * `PUT /settings/branding` (BrandingTab); here every stored value is cleaned again, so a
 * hand-edited option can't hide an Administrator's menus or the account menu.
 *
 * Who a rule applies to (EO-ADM-002…004, business rule 3):
 * - Administrators (and network super admins) are never trimmed, whatever other roles they hold.
 * - Someone with several roles sees the most: a menu or admin bar item is hidden only when every
 *   one of their roles hides it, and a dashboard widget shows when any of their roles allows it.
 */
final class BrandingSettings {

	/**
	 * The option.
	 */
	public const OPTION = 'eorb_settings_branding';

	/**
	 * Menus hidden for every role but Administrator until changed.
	 *
	 * @var list<string>
	 */
	public const DEFAULT_HIDDEN_MENUS = array( 'edit-comments.php', 'tools.php', 'themes.php', 'plugins.php' );

	/**
	 * Admin bar items hidden for every role but Administrator until changed.
	 *
	 * @var list<string>
	 */
	public const DEFAULT_HIDDEN_ADMIN_BAR = array( 'wp-logo', 'updates', 'comments', 'new-content' );

	/**
	 * Admin bar nodes that always stay: the EditorialOrbit notifications item and the account menu
	 * with what it holds (EO-ADM-004).
	 *
	 * @var list<string>
	 */
	public const LOCKED_ADMIN_BAR = array( 'eo-notifications', 'my-account', 'top-secondary', 'user-actions', 'user-info', 'edit-profile', 'logout', 'menu-toggle' );

	/**
	 * Landing screens (settings-schema.md §11 `landing`).
	 *
	 * @var list<string>
	 */
	public const SCREENS = array( 'home', 'calendar', 'board', 'my_tasks', 'dashboard' );

	/**
	 * The stored option.
	 *
	 * @return array<string, mixed>
	 */
	public function raw(): array {
		$stored = get_option( self::OPTION, array() );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Whether Focused admin is switched on (off by default, wordpress.org rule; EO-ADM-001).
	 */
	public function enabled(): bool {
		return true === ( $this->raw()['enabled'] ?? false );
	}

	/**
	 * Roles the grid lists: every role but Administrator, in WordPress's order.
	 *
	 * @return array<string, string> role => name
	 */
	public static function roles(): array {
		$roles = array();
		foreach ( wp_roles()->get_names() as $role => $name ) {
			if ( 'administrator' !== $role ) {
				$roles[ (string) $role ] = translate_user_role( (string) $name );
			}
		}

		return $roles;
	}

	/**
	 * Whether a user keeps the full wp-admin (business rule 3).
	 *
	 * @param WP_User $user The user.
	 */
	public static function is_admin_user( WP_User $user ): bool {
		return in_array( 'administrator', (array) $user->roles, true ) || is_super_admin( $user->ID );
	}

	/**
	 * Menus hidden per role.
	 *
	 * @return array<string, list<string>>
	 */
	public function hidden_menus(): array {
		$raw = $this->raw();

		return array_key_exists( 'hidden_menus', $raw ) ? self::role_lists( $raw['hidden_menus'] ) : self::default_role_lists( self::DEFAULT_HIDDEN_MENUS );
	}

	/**
	 * Dashboard widgets allowed per role (EditorialOrbit's own are always kept).
	 *
	 * @return array<string, list<string>>
	 */
	public function allowed_widgets(): array {
		$raw = $this->raw();

		return array_key_exists( 'allowed_widgets', $raw ) ? self::role_lists( $raw['allowed_widgets'] ) : self::default_role_lists( array() );
	}

	/**
	 * Whether other plugins' notices are hidden for everyone but administrators.
	 */
	public function hide_foreign_notices(): bool {
		$raw = $this->raw();

		return ! array_key_exists( 'hide_foreign_notices', $raw ) || true === $raw['hide_foreign_notices'];
	}

	/**
	 * Admin bar items hidden per role (the locked ones never).
	 *
	 * @return array<string, list<string>>
	 */
	public function hidden_admin_bar(): array {
		$raw   = $this->raw();
		$lists = array_key_exists( 'hidden_admin_bar', $raw ) ? self::role_lists( $raw['hidden_admin_bar'] ) : self::default_role_lists( self::DEFAULT_HIDDEN_ADMIN_BAR );

		foreach ( $lists as $role => $ids ) {
			$lists[ $role ] = array_values( array_diff( $ids, self::LOCKED_ADMIN_BAR ) );
		}

		return $lists;
	}

	/**
	 * Landing screens in order: first matching role wins.
	 *
	 * @return list<array{role: string, screen: string}>
	 */
	public function landing(): array {
		$raw = $this->raw();
		if ( ! array_key_exists( 'landing', $raw ) ) {
			return self::default_landing();
		}

		return self::clean_landing( $raw['landing'] );
	}

	/**
	 * A string value.
	 *
	 * @param string $key Key.
	 */
	public function text( string $key ): string {
		$value = $this->raw()[ $key ] ?? '';

		return is_string( $value ) ? $value : '';
	}

	/**
	 * A whole-number value (attachment IDs).
	 *
	 * @param string $key Key.
	 */
	public function id( string $key ): int {
		$value = $this->raw()[ $key ] ?? 0;

		return is_numeric( $value ) ? max( 0, (int) $value ) : 0;
	}

	/**
	 * A `#rrggbb` colour, or '' for WordPress's own.
	 *
	 * @param string $key Key.
	 */
	public function color( string $key ): string {
		$value = $this->text( $key );

		return 1 === preg_match( '/^#[0-9a-fA-F]{6}$/', $value ) ? strtoupper( $value ) : '';
	}

	/**
	 * Roles forced to the EditorialOrbit colour scheme.
	 *
	 * @return list<string>
	 */
	public function color_scheme_roles(): array {
		$value = $this->raw()['color_scheme_roles'] ?? array();

		return is_array( $value ) ? array_values( array_unique( array_filter( array_map( static fn( $role ): string => is_string( $role ) ? sanitize_key( $role ) : '', $value ) ) ) ) : array();
	}

	/**
	 * What the user's roles hide from a per-role list: only what every one of their roles hides.
	 *
	 * @param WP_User                     $user  The user.
	 * @param array<string, list<string>> $lists Hidden items per role.
	 * @return list<string>
	 */
	public static function hidden_for( WP_User $user, array $lists ): array {
		if ( self::is_admin_user( $user ) ) {
			return array();
		}

		$hidden = null;
		foreach ( (array) $user->roles as $role ) {
			$items  = $lists[ $role ] ?? array();
			$hidden = null === $hidden ? $items : array_values( array_intersect( $hidden, $items ) );
		}

		return array_values( array_unique( $hidden ?? array() ) );
	}

	/**
	 * What the user's roles allow from a per-role list: anything one of their roles allows.
	 *
	 * @param WP_User                     $user  The user.
	 * @param array<string, list<string>> $lists Allowed items per role.
	 * @return list<string>
	 */
	public static function allowed_for( WP_User $user, array $lists ): array {
		$allowed = array();
		foreach ( (array) $user->roles as $role ) {
			$allowed = array_merge( $allowed, $lists[ $role ] ?? array() );
		}

		return array_values( array_unique( $allowed ) );
	}

	/**
	 * The default per-role lists: the same items for every role but Administrator.
	 *
	 * @param string[] $items Items.
	 * @return array<string, list<string>>
	 */
	public static function default_role_lists( array $items ): array {
		$lists = array();
		foreach ( array_keys( self::roles() ) as $role ) {
			$lists[ $role ] = $items;
		}

		return $lists;
	}

	/**
	 * Landing defaults (R48): every editorial role lands on Home.
	 *
	 * @return list<array{role: string, screen: string}>
	 */
	public static function default_landing(): array {
		$landing = array();
		foreach ( array( 'editor', 'eorb_approver', 'author', 'contributor' ) as $role ) {
			if ( null !== wp_roles()->get_role( $role ) ) {
				$landing[] = array(
					'role'   => $role,
					'screen' => 'home',
				);
			}
		}

		return $landing;
	}

	/**
	 * Clean per-role lists: known roles only (never Administrator), string items only.
	 *
	 * @param mixed $value Stored value.
	 * @return array<string, list<string>>
	 */
	public static function role_lists( $value ): array {
		$lists = array();
		if ( ! is_array( $value ) ) {
			return $lists;
		}

		$roles = self::roles();
		foreach ( $value as $role => $items ) {
			if ( ! is_string( $role ) || ! isset( $roles[ $role ] ) || ! is_array( $items ) ) {
				continue;
			}
			$clean = array();
			foreach ( $items as $item ) {
				if ( is_string( $item ) && '' !== $item && strlen( $item ) <= 200 ) {
					$clean[] = $item;
				}
			}
			$lists[ $role ] = array_values( array_unique( $clean ) );
		}

		return $lists;
	}

	/**
	 * Clean landing rows: known non-admin roles, once each, a known screen or a safe admin path.
	 *
	 * @param mixed $value Stored value.
	 * @return list<array{role: string, screen: string}>
	 */
	public static function clean_landing( $value ): array {
		$rows = array();
		if ( ! is_array( $value ) ) {
			return $rows;
		}

		$roles = self::roles();
		$seen  = array();
		foreach ( $value as $row ) {
			if ( ! is_array( $row ) || ! is_string( $row['role'] ?? null ) || ! is_string( $row['screen'] ?? null ) ) {
				continue;
			}
			$role   = $row['role'];
			$screen = $row['screen'];
			if ( ! isset( $roles[ $role ] ) || isset( $seen[ $role ] ) || ( ! in_array( $screen, self::SCREENS, true ) && ! self::is_admin_path( $screen ) ) ) {
				continue;
			}
			$seen[ $role ] = true;
			$rows[]        = array(
				'role'   => $role,
				'screen' => $screen,
			);
		}

		return $rows;
	}

	/**
	 * Whether a value is a wp-admin path such as `edit.php?post_type=page` (never a full or
	 * protocol-relative URL, so a landing screen can't send anyone off the site; TC-ADM-005e).
	 *
	 * @param string $path Value.
	 */
	public static function is_admin_path( string $path ): bool {
		return strlen( $path ) <= 200 && 1 === preg_match( '#^[a-z0-9_-]+\.php(\?[A-Za-z0-9_\-=&%.\[\]]*)?$#', $path );
	}
}
