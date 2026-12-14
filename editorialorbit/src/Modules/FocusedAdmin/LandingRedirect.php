<?php
/**
 * Landing screen per role (EO-ADM-005).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\FocusedAdmin;

use Closure;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * `login_redirect` (30, after the Sign-in page's Home at 20): the first landing row whose role the
 * person has wins. A `redirect_to` asking for a specific page wins over it; administrators keep
 * the redirect they already had (TC-ADM-005f). A screen whose module is off, or a wp-admin page
 * the person can't open, sends them to the Dashboard instead of a "not allowed" page; external
 * addresses are never used (TC-ADM-005d, 005e).
 */
final class LandingRedirect {

	/**
	 * Branding settings.
	 *
	 * @var BrandingSettings
	 */
	private BrandingSettings $settings;

	/**
	 * Admin items snapshot (capabilities of wp-admin pages).
	 *
	 * @var AdminItemsSnapshot
	 */
	private AdminItemsSnapshot $snapshot;

	/**
	 * Whether the Plan module (Home, Calendar, Board) is on.
	 *
	 * @var Closure(): bool
	 */
	private Closure $plan_on;

	/**
	 * Build the redirect.
	 *
	 * @param BrandingSettings   $settings Branding settings.
	 * @param AdminItemsSnapshot $snapshot Admin items snapshot.
	 * @param Closure|null       $plan_on  Whether the Plan module is on.
	 * @phpstan-param (Closure(): bool)|null $plan_on
	 */
	public function __construct( BrandingSettings $settings, AdminItemsSnapshot $snapshot, ?Closure $plan_on = null ) {
		$this->settings = $settings;
		$this->snapshot = $snapshot;
		$this->plan_on  = $plan_on ?? static fn(): bool => true;
	}

	/**
	 * Hook sign-in.
	 */
	public function register(): void {
		add_filter( 'login_redirect', array( $this, 'redirect' ), 30, 3 );
	}

	/**
	 * `login_redirect`.
	 *
	 * @param mixed $redirect_to Target so far.
	 * @param mixed $requested   What the request asked for.
	 * @param mixed $user        The result of signing in.
	 * @return mixed
	 */
	public function redirect( $redirect_to, $requested = '', $user = null ) {
		if ( ! $this->settings->enabled() || ! $user instanceof WP_User || ! $user->exists() || BrandingSettings::is_admin_user( $user ) ) {
			return $redirect_to;
		}

		$requested = is_string( $requested ) ? trim( $requested ) : '';
		if ( '' !== $requested && ! self::is_default_target( $requested ) && '' !== wp_validate_redirect( $requested, '' ) ) {
			return $redirect_to;
		}

		$url = $this->landing_url( $user );
		if ( null === $url ) {
			return $redirect_to;
		}

		/**
		 * Filters where someone lands after signing in (EO-ADM-005).
		 *
		 * @param string  $url  Landing address.
		 * @param WP_User $user The user.
		 */
		$filtered = apply_filters( 'eorb_landing_url', $url, $user );

		return is_string( $filtered ) && '' !== wp_validate_redirect( $filtered, '' ) ? $filtered : $url;
	}

	/**
	 * The landing address of a user, or null when no row matches their roles.
	 *
	 * @param WP_User $user The user.
	 */
	public function landing_url( WP_User $user ): ?string {
		$roles = (array) $user->roles;
		foreach ( $this->settings->landing() as $row ) {
			if ( in_array( $row['role'], $roles, true ) ) {
				return $this->url( $row['screen'], $user );
			}
		}

		return null;
	}

	/**
	 * The address of a landing screen for a user; the Dashboard when they can't open it.
	 *
	 * @param string  $screen Screen key or wp-admin path.
	 * @param WP_User $user   The user.
	 */
	public function url( string $screen, WP_User $user ): string {
		$dashboard = admin_url( 'index.php' );
		$plan      = ( $this->plan_on )() && user_can( $user, 'eorb_view_plan' );

		switch ( $screen ) {
			case 'dashboard':
				return $dashboard;
			case 'home':
			case 'my_tasks': // My tasks is part of Home now (R43, R48).
				return $plan ? admin_url( 'admin.php?page=eorb-home' ) : $dashboard;
			case 'calendar':
			case 'board':
				return $plan ? admin_url( 'admin.php?page=eorb-plan&view=' . $screen ) : $dashboard;
		}

		if ( ! BrandingSettings::is_admin_path( $screen ) ) {
			return $dashboard;
		}

		return $this->can_open( $screen, $user ) ? admin_url( $screen ) : $dashboard;
	}

	/**
	 * Whether a user can open a wp-admin page, by the capability its menu asks for.
	 *
	 * @param string  $path wp-admin path.
	 * @param WP_User $user The user.
	 */
	private function can_open( string $path, WP_User $user ): bool {
		$pages = $this->snapshot->get()['pages'];
		$key   = $path;
		$query = (string) wp_parse_url( 'https://x/' . $path, PHP_URL_QUERY );
		parse_str( $query, $args );
		$file = strtok( $path, '?' );

		if ( ! isset( $pages[ $key ] ) && is_string( $args['page'] ?? null ) ) {
			foreach ( array( $file . '?page=' . $args['page'], 'admin.php?page=' . $args['page'] ) as $candidate ) {
				if ( isset( $pages[ $candidate ] ) ) {
					$key = $candidate;
					break;
				}
			}
		}
		if ( ! isset( $pages[ $key ] ) && is_string( $file ) && isset( $pages[ $file ] ) ) {
			$key = $file;
		}

		return isset( $pages[ $key ] ) && '' !== $pages[ $key ] && user_can( $user, $pages[ $key ] );
	}

	/**
	 * Whether a requested target is core's default (the form posts `admin_url()` when nothing was
	 * asked for).
	 *
	 * @param string $requested Requested target.
	 */
	private static function is_default_target( string $requested ): bool {
		$admin = admin_url();

		return in_array( $requested, array( $admin, untrailingslashit( $admin ), 'wp-admin/', 'wp-admin', admin_url( 'index.php' ) ), true );
	}
}
