<?php
/**
 * What Settings › Sign-in needs beyond its stored values, and its Activity log entry.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Auth\Settings;

use Closure;
use EditorialOrbit\Core\Auth\AuthEvents;
use EditorialOrbit\Core\Auth\AuthServiceProvider;
use EditorialOrbit\Core\Auth\Conflicts\ConflictDetector;

defined( 'ABSPATH' ) || exit;

/**
 * SCR-AUTH-07 (EO-AUTH-006, EO-AUTH-020; M1-T141):
 * - on the Settings screen, `window.eorbSignInSettings` tells the section whether the Sign-in page
 *   module is on, whether `EORB_AUTH_DISABLE` is set, which plugins took over a part of sign-in
 *   and which tiers are active (no secrets, nothing per person);
 * - a saved `eorb_settings_auth` logs `auth.settings_changed` with the changed keys.
 */
final class SignInSettingsScreen {

	/**
	 * The Settings screen's script handle (Core/Admin/AssetLoader: `editorialorbit-{entry}`).
	 */
	public const SCRIPT_HANDLE = 'editorialorbit-settings';

	/**
	 * Conflict detection.
	 *
	 * @var ConflictDetector
	 */
	private ConflictDetector $conflicts;

	/**
	 * Activity log events.
	 *
	 * @var AuthEvents
	 */
	private AuthEvents $events;

	/**
	 * Whether module `sign_in` is on.
	 *
	 * @var Closure(): bool
	 */
	private Closure $module_on;

	/**
	 * Whether module `sso` is on.
	 *
	 * @var (Closure(): bool)|null
	 */
	private ?Closure $sso_on;

	/**
	 * Build the screen helper.
	 *
	 * @param ConflictDetector $conflicts Conflict detection.
	 * @param AuthEvents       $events    Activity log events.
	 * @param Closure          $module_on Whether module `sign_in` is on.
	 * @param Closure|null     $sso_on    Whether module `sso` is on.
	 * @phpstan-param Closure(): bool $module_on
	 * @phpstan-param (Closure(): bool)|null $sso_on
	 */
	public function __construct( ConflictDetector $conflicts, AuthEvents $events, Closure $module_on, ?Closure $sso_on = null ) {
		$this->conflicts = $conflicts;
		$this->events    = $events;
		$this->module_on = $module_on;
		$this->sso_on    = $sso_on;
	}

	/**
	 * Hook the Settings screen and saves.
	 */
	public function register(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'add_context' ), 20 );
		add_action( 'eorb_settings_saved', array( $this, 'on_saved' ), 10, 3 );
	}

	/**
	 * `admin_enqueue_scripts`: print the context before the Settings script, for people who may
	 * open the tab.
	 */
	public function add_context(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- routing value compared with a fixed slug.
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		if ( 'eorb-settings' !== $page || ! current_user_can( 'eorb_manage_sign_in' ) || ! wp_script_is( self::SCRIPT_HANDLE, 'registered' ) ) {
			return;
		}

		wp_add_inline_script(
			self::SCRIPT_HANDLE,
			'window.eorbSignInSettings = ' . wp_json_encode( $this->context() ) . ';',
			'before'
		);
	}

	/**
	 * The section's context.
	 *
	 * @return array<string, mixed>
	 */
	public function context(): array {
		$base = array(
			'moduleOn'           => (bool) ( $this->module_on )(),
			'disabledByConstant' => AuthServiceProvider::disabled_by_constant(),
			// Single sign-on is a feature switch like the others; its own tab sets it up.
			'ssoOn'              => null !== $this->sso_on && (bool) ( $this->sso_on )(),
			'notices'            => $this->conflicts->notices(),
			'lockoutHandledBy'   => $this->conflicts->handled_by( 'lockout' ),
			'siteName'           => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			'trustedProxies'     => defined( 'EORB_TRUSTED_PROXIES' ) && '' !== trim( (string) EORB_TRUSTED_PROXIES ),
		);

		/**
		 * The Sign-in settings screen's context. Module `sign_in` adds the M5 parts (redirect
		 * address, roles, administrators, two-step counts, providers; auth.md §1.1).
		 *
		 * @param array<string, mixed> $context Context.
		 */
		$context = apply_filters( 'eorb_sign_in_settings_context', $base );

		return array_merge( $base, (array) $context );
	}

	/**
	 * `eorb_settings_saved`: log `auth.settings_changed` with the changed keys (no values).
	 *
	 * @param mixed $tab     Tab key.
	 * @param mixed $changed Changed keys.
	 * @param mixed $user_id Who saved.
	 */
	public function on_saved( $tab, $changed = array(), $user_id = 0 ): void {
		if ( AuthTab::KEY !== $tab || ! is_array( $changed ) || array() === $changed ) {
			return;
		}

		$user_id = is_numeric( $user_id ) ? (int) $user_id : 0;

		$this->events->log(
			'auth.settings_changed',
			array( 'changed_keys' => array_values( array_map( 'strval', $changed ) ) ),
			$user_id
		);
	}
}
