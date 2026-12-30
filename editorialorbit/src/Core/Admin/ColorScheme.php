<?php
/**
 * The light "EditorialOrbit" admin colour scheme (EO-CORE-014, R27, R29, M1-T63).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Admin;

use EditorialOrbit\Core\Capabilities\Capabilities;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the scheme for every user's profile. Only when an administrator turns on
 * `eorb_settings_general.color_scheme_default` (off by default, R1002; settings-schema.md §2)
 * does it become the default for EditorialOrbit roles that never chose one. Administrators keep
 * their own choice.
 *
 * The stylesheet is build/admin-scheme.css, compiled from core's `_admin.scss` with the
 * variables generated from tokens.json (assets/src/admin-scheme/). The profile swatches and
 * the SVG menu icon colours come from build/orbit-tokens.php.
 *
 * "Never chose" means the stored `admin_color` is empty or the value WordPress writes itself
 * when nobody picks a scheme: `fresh` before WordPress 7.0, `modern` from 7.0 (users created
 * on an older WordPress still carry `fresh` there).
 */
final class ColorScheme {

	/**
	 * The scheme key, stored in the `admin_color` user meta.
	 */
	public const SLUG = 'editorialorbit';

	/**
	 * The option and key holding the "default for editorial roles" switch.
	 */
	public const SETTINGS_OPTION = 'eorb_settings_general';
	public const SETTING_KEY     = 'color_scheme_default';

	/**
	 * Absolute path of the build folder, with a trailing slash.
	 *
	 * @var string
	 */
	private string $build_dir;

	/**
	 * URL of the build folder, with a trailing slash.
	 *
	 * @var string
	 */
	private string $build_url;

	/**
	 * Plugin version, for cache busting.
	 *
	 * @var string
	 */
	private string $version;

	/**
	 * Build the scheme.
	 *
	 * @param string $build_dir Absolute path of build/, trailing slash.
	 * @param string $build_url URL of build/, trailing slash.
	 * @param string $version   Plugin version.
	 */
	public function __construct( string $build_dir, string $build_url, string $version ) {
		$this->build_dir = $build_dir;
		$this->build_url = $build_url;
		$this->version   = $version;
	}

	/**
	 * Add the hooks (hooks.md: `admin_init`, `get_user_option_admin_color`, `user_register`,
	 * `wp_login`). Sign-in and user creation also happen outside wp-admin, so these run everywhere.
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'register_scheme' ) );
		add_filter( 'get_user_option_admin_color', array( $this, 'filter_admin_color' ), 10, 3 );
		add_action( 'user_register', array( $this, 'user_registered' ), 10, 1 );
		add_action( 'wp_login', array( $this, 'logged_in' ), 10, 2 );
	}

	/**
	 * `admin_init`: offer the scheme in every profile. Skipped when the stylesheet hasn't been
	 * built, so a user can never pick a scheme without CSS.
	 */
	public function register_scheme(): void {
		if ( ! is_readable( $this->build_dir . 'admin-scheme.css' ) ) {
			return;
		}

		$tokens = $this->tokens();

		wp_admin_css_color(
			self::SLUG,
			__( 'EditorialOrbit', 'editorialorbit' ),
			add_query_arg( 'eorb', rawurlencode( $this->version ), $this->build_url . 'admin-scheme.css' ),
			$tokens['swatches'],
			$tokens['icons']
		);
	}

	/**
	 * `get_user_option_admin_color`: until an editorial user's first sign-in writes the
	 * default (a session started before the plugin was activated never fires `wp_login`),
	 * show them the scheme anyway.
	 *
	 * @param mixed $result Stored value (false when none).
	 * @param mixed $option Option name.
	 * @param mixed $user   The user.
	 * @return mixed
	 */
	public function filter_admin_color( $result, $option = 'admin_color', $user = null ) {
		if ( ! $user instanceof WP_User || ! $this->scheme_registered() ) {
			return $result;
		}

		if ( ! self::never_chose( is_string( $result ) ? $result : '' ) || ! $this->applies_to( $user ) ) {
			return $result;
		}

		return self::SLUG;
	}

	/**
	 * `user_register`: a new editorial user starts on the scheme.
	 *
	 * @param mixed $user_id New user's ID.
	 */
	public function user_registered( $user_id ): void {
		if ( ! is_numeric( $user_id ) ) {
			return;
		}

		$user = get_userdata( (int) $user_id );
		if ( $user instanceof WP_User ) {
			$this->apply_default( $user );
		}
	}

	/**
	 * `wp_login`: an editorial user who never chose a scheme gets it.
	 *
	 * @param mixed $user_login Login name.
	 * @param mixed $user       The user.
	 */
	public function logged_in( $user_login, $user = null ): void {
		if ( $user instanceof WP_User ) {
			$this->apply_default( $user );
		}
	}

	/**
	 * Write `admin_color = editorialorbit` when the default applies to this user.
	 *
	 * @param WP_User $user The user.
	 * @return bool Whether the meta was written.
	 */
	public function apply_default( WP_User $user ): bool {
		$stored = get_user_meta( $user->ID, 'admin_color', true );

		if ( ! self::never_chose( is_string( $stored ) ? $stored : '' ) || ! $this->applies_to( $user ) ) {
			return false;
		}

		return false !== update_user_meta( $user->ID, 'admin_color', self::SLUG );
	}

	/**
	 * Whether the default applies: the setting is on and the user has an editorial role.
	 *
	 * @param WP_User $user The user.
	 */
	public function applies_to( WP_User $user ): bool {
		return self::default_enabled() && self::is_editorial_user( $user );
	}

	/**
	 * `eorb_settings_general.color_scheme_default`, default `false` (settings-schema.md §2).
	 */
	public static function default_enabled(): bool {
		$settings = get_option( self::SETTINGS_OPTION, array() );

		if ( ! is_array( $settings ) || ! array_key_exists( self::SETTING_KEY, $settings ) ) {
			return false;
		}

		return (bool) $settings[ self::SETTING_KEY ];
	}

	/**
	 * An EditorialOrbit role (EO-CORE-014): Approver, or any role with `eorb_view_plan` other
	 * than Administrator. Administrators (and network super admins) keep their own choice.
	 *
	 * @param WP_User $user The user.
	 */
	public static function is_editorial_user( WP_User $user ): bool {
		$roles = array_map( 'strval', (array) $user->roles );

		if ( in_array( 'administrator', $roles, true ) || ( $user->ID > 0 && is_super_admin( $user->ID ) ) ) {
			return false;
		}

		if ( in_array( Capabilities::APPROVER_ROLE, $roles, true ) ) {
			return true;
		}

		foreach ( $roles as $role_name ) {
			$role = get_role( $role_name );
			if ( null !== $role && $role->has_cap( 'eorb_view_plan' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a stored `admin_color` means the user never chose a scheme.
	 *
	 * @param string $stored The stored value.
	 */
	public static function never_chose( string $stored ): bool {
		return in_array( $stored, self::core_defaults(), true );
	}

	/**
	 * The values WordPress stores when nobody chose a scheme (empty included).
	 *
	 * @return list<string>
	 */
	public static function core_defaults(): array {
		$defaults = array( '', 'fresh' );

		if ( version_compare( (string) get_bloginfo( 'version' ), '7.0-alpha', '>=' ) ) {
			$defaults[] = 'modern';
		}

		return $defaults;
	}

	/**
	 * Whether the scheme is registered (or will be, on admin screens, once `admin_init` runs).
	 */
	private function scheme_registered(): bool {
		global $_wp_admin_css_colors;

		if ( is_array( $_wp_admin_css_colors ) && isset( $_wp_admin_css_colors[ self::SLUG ] ) ) {
			return true;
		}

		return ! did_action( 'admin_init' ) && is_readable( $this->build_dir . 'admin-scheme.css' );
	}

	/**
	 * Profile swatches and SVG menu icon colours from the generated token file.
	 *
	 * @return array{swatches: list<string>, icons: array<string, string>}
	 */
	private function tokens(): array {
		$tokens = array(
			'swatches' => array(),
			'icons'    => array(),
		);

		$file = $this->build_dir . 'orbit-tokens.php';
		if ( ! is_readable( $file ) ) {
			return $tokens;
		}

		$data = require $file;
		if ( ! is_array( $data ) ) {
			return $tokens;
		}

		if ( isset( $data['admin_scheme_swatches'] ) && is_array( $data['admin_scheme_swatches'] ) ) {
			$tokens['swatches'] = array_values( array_map( 'strval', $data['admin_scheme_swatches'] ) );
		}

		if ( isset( $data['admin_scheme_icons'] ) && is_array( $data['admin_scheme_icons'] ) ) {
			foreach ( $data['admin_scheme_icons'] as $key => $colour ) {
				$tokens['icons'][ (string) $key ] = (string) $colour;
			}
		}

		return $tokens;
	}
}
