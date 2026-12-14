<?php
/**
 * Other plugins' notices (EO-ADM-003).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\FocusedAdmin;

use Closure;
use ReflectionFunction;
use ReflectionMethod;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * `in_admin_header` (just before the notice hooks run): for everyone but administrators, takes
 * other plugins' and themes' callbacks off `admin_notices`, `all_admin_notices`,
 * `network_admin_notices` and `user_admin_notices`. WordPress's own notices (errors about the
 * person's own action) and EditorialOrbit's own stay. A callback is placed by the file it's
 * defined in; `eorb_focused_admin_allowed_notices` keeps more by callback ID
 * (`Class::method` or a function name).
 */
final class NoticeFilter {

	/**
	 * The notice hooks.
	 *
	 * @var list<string>
	 */
	public const HOOKS = array( 'admin_notices', 'all_admin_notices', 'network_admin_notices', 'user_admin_notices' );

	/**
	 * Branding settings.
	 *
	 * @var BrandingSettings
	 */
	private BrandingSettings $settings;

	/**
	 * Build the filter.
	 *
	 * @param BrandingSettings $settings Branding settings.
	 */
	public function __construct( BrandingSettings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Hook the admin header.
	 */
	public function register(): void {
		add_action( 'in_admin_header', array( $this, 'filter' ), PHP_INT_MAX );
	}

	/**
	 * `in_admin_header`: remove foreign notice callbacks.
	 */
	public function filter(): void {
		global $wp_filter;

		$user = wp_get_current_user();
		if ( ! $this->settings->enabled() || ! $this->settings->hide_foreign_notices() || ! $user->exists() || BrandingSettings::is_admin_user( $user ) ) {
			return;
		}

		/**
		 * Filters the notice callbacks Focused admin keeps for everyone (EO-ADM-003).
		 *
		 * @param string[] $callback_ids `Class::method` or function names.
		 */
		$allowed = self::strings( apply_filters( 'eorb_focused_admin_allowed_notices', array() ) );

		foreach ( self::HOOKS as $hook ) {
			$hooked = $wp_filter[ $hook ] ?? null;
			if ( ! $hooked instanceof \WP_Hook ) {
				continue;
			}
			foreach ( $hooked->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $entry ) {
					$callback = $entry['function'] ?? null;
					if ( null === $callback || $this->keeps( $callback, $allowed ) ) {
						continue;
					}
					remove_action( $hook, $callback, (int) $priority );
				}
			}
		}
	}

	/**
	 * Whether a notice callback stays.
	 *
	 * @param mixed    $callback The callback.
	 * @param string[] $allowed  Callback IDs that stay.
	 */
	public function keeps( $callback, array $allowed = array() ): bool {
		$id = self::callback_id( $callback );
		if ( '' !== $id && in_array( $id, $allowed, true ) ) {
			return true;
		}

		$file = self::file_of( $callback );
		if ( null === $file ) {
			return true; // Can't tell where it comes from: leave it.
		}

		$file = wp_normalize_path( $file );
		$keep = array(
			wp_normalize_path( EORB_PATH ),
			wp_normalize_path( ABSPATH . 'wp-admin/' ),
			wp_normalize_path( ABSPATH . 'wp-includes/' ),
		);

		foreach ( $keep as $prefix ) {
			if ( str_starts_with( $file, $prefix ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The strings of a filtered list.
	 *
	 * @param mixed $values Filtered value.
	 * @return list<string>
	 */
	private static function strings( $values ): array {
		return is_array( $values ) ? array_values( array_filter( $values, 'is_string' ) ) : array();
	}

	/**
	 * `Class::method` or a function name.
	 *
	 * @param mixed $callback The callback.
	 */
	public static function callback_id( $callback ): string {
		if ( is_string( $callback ) ) {
			return $callback;
		}
		if ( is_array( $callback ) && 2 === count( $callback ) && is_string( $callback[1] ) ) {
			$class = is_object( $callback[0] ) ? get_class( $callback[0] ) : ( is_string( $callback[0] ) ? $callback[0] : '' );

			return '' === $class ? '' : $class . '::' . $callback[1];
		}

		return '';
	}

	/**
	 * The file a callback is defined in.
	 *
	 * @param mixed $callback The callback.
	 */
	public static function file_of( $callback ): ?string {
		try {
			if ( $callback instanceof Closure || ( is_string( $callback ) && ! str_contains( $callback, '::' ) && function_exists( $callback ) ) ) {
				$file = ( new ReflectionFunction( $callback ) )->getFileName();
			} elseif ( is_array( $callback ) && 2 === count( $callback ) && ( is_object( $callback[0] ) || is_string( $callback[0] ) ) && is_string( $callback[1] ) ) {
				$file = ( new ReflectionMethod( $callback[0], $callback[1] ) )->getFileName();
			} elseif ( is_string( $callback ) && str_contains( $callback, '::' ) ) {
				// Two arguments: PHP 8.4 deprecates `new ReflectionMethod( 'Class::method' )`.
				$parts = explode( '::', $callback, 2 );
				$file  = ( new ReflectionMethod( $parts[0], $parts[1] ?? '' ) )->getFileName();
			} elseif ( is_object( $callback ) && method_exists( $callback, '__invoke' ) ) {
				$file = ( new ReflectionMethod( $callback, '__invoke' ) )->getFileName();
			} else {
				return null;
			}
		} catch ( Throwable $error ) {
			return null;
		}

		return is_string( $file ) ? $file : null;
	}
}
