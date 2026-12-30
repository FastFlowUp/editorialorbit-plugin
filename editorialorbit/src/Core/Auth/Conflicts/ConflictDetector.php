<?php
/**
 * Finds plugins that already handle part of sign-in, so EditorialOrbit steps aside for that
 * part only (auth.md §8, EO-AUTH-020).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Auth\Conflicts;

use Closure;
use EditorialOrbit\Core\Auth\AuthEvents;

defined( 'ABSPATH' ) || exit;

/**
 * The result is computed once per request. A change against the stored result
 * (`eorb_auth_conflicts`) logs `auth.conflict_detected` or `auth.conflict_cleared` once, and
 * Site Health › Info lists what's deferred.
 */
final class ConflictDetector {

	/**
	 * Last result, for change logging: area => plugin names.
	 */
	public const OPTION = 'eorb_auth_conflicts';

	/**
	 * Activity log events.
	 *
	 * @var AuthEvents
	 */
	private AuthEvents $events;

	/**
	 * Returns the active plugin files (site and network).
	 *
	 * @var Closure(): list<string>
	 */
	private Closure $active_plugins;

	/**
	 * Result of this request: area => plugin names.
	 *
	 * @var array<string, list<string>>|null
	 */
	private ?array $result = null;

	/**
	 * Build the detector.
	 *
	 * @param AuthEvents   $events         Activity log events.
	 * @param Closure|null $active_plugins Returns the active plugin files (tests pass a list).
	 * @phpstan-param (Closure(): list<string>)|null $active_plugins
	 */
	public function __construct( AuthEvents $events, ?Closure $active_plugins = null ) {
		$this->events         = $events;
		$this->active_plugins = $active_plugins ?? static fn(): array => self::active_plugin_files();
	}

	/**
	 * Hook change logging and Site Health.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'record_changes' ), 20 );
		add_filter( 'debug_information', array( $this, 'site_health' ) );
	}

	/**
	 * Area => names of the plugins that handle it (only areas with at least one plugin).
	 *
	 * @return array<string, list<string>>
	 */
	public function detect(): array {
		if ( null !== $this->result ) {
			return $this->result;
		}

		/**
		 * Filters the plugins EditorialOrbit steps aside for (auth.md §14).
		 *
		 * Each check: `name`, `area` (`two_step`, `lockout`, `styles`, `social`) and any of
		 * `classes`, `constants`, `plugins` (plugin files), plus an optional `when` callable.
		 *
		 * @param array<int, array<string, mixed>> $plugins The checks.
		 */
		$checks = (array) apply_filters( 'eorb_auth_known_conflicts', KnownPlugins::all() );
		$active = ( $this->active_plugins )();
		$result = array();

		foreach ( $checks as $check ) {
			if ( ! is_array( $check ) || ! isset( $check['name'], $check['area'] ) || ! is_string( $check['name'] ) || ! in_array( $check['area'], KnownPlugins::AREAS, true ) ) {
				continue;
			}

			if ( ! self::matches( $check, $active ) ) {
				continue;
			}

			$area = (string) $check['area'];
			if ( ! in_array( $check['name'], $result[ $area ] ?? array(), true ) ) {
				$result[ $area ][] = $check['name'];
			}
		}

		ksort( $result );
		$this->result = $result;

		return $result;
	}

	/**
	 * The first plugin that handles an area, or null.
	 *
	 * @param string $area Area.
	 */
	public function handled_by( string $area ): ?string {
		$result = $this->detect();

		return $result[ $area ][0] ?? null;
	}

	/**
	 * Whether another plugin styles the login page (then no `eo-login` stylesheet).
	 */
	public function styles_login(): bool {
		return null !== $this->handled_by( 'styles' );
	}

	/**
	 * Whether another plugin locks out repeated failed sign-ins.
	 */
	public function handles_lockout(): bool {
		return null !== $this->handled_by( 'lockout' );
	}

	/**
	 * Whether another plugin handles two-step verification (a module reads this).
	 */
	public function handles_two_step(): bool {
		return null !== $this->handled_by( 'two_step' );
	}

	/**
	 * The notices Settings › Sign-in shows (SCR-AUTH-07), by area.
	 *
	 * @return array<string, string>
	 */
	public function notices(): array {
		$notices = array();

		$plugin = $this->handled_by( 'styles' );
		if ( null !== $plugin ) {
			/* translators: %s: plugin name. */
			$notices['styles'] = sprintf( __( '%s styles your login page, so EditorialOrbit leaves it alone.', 'editorialorbit' ), $plugin );
		}

		$plugin = $this->handled_by( 'lockout' );
		if ( null !== $plugin ) {
			/* translators: %s: plugin name. */
			$notices['lockout'] = sprintf( __( '%s limits sign-in attempts.', 'editorialorbit' ), $plugin );
		}

		$plugin = $this->handled_by( 'two_step' );
		if ( null !== $plugin ) {
			/* translators: %s: plugin name. */
			$notices['two_step'] = sprintf( __( 'Two-step verification is handled by %s.', 'editorialorbit' ), $plugin );
		}

		return $notices;
	}

	/**
	 * Log what changed since the stored result, once, and store the new result.
	 */
	public function record_changes(): void {
		$current = $this->detect();
		$stored  = get_option( self::OPTION, null );

		if ( is_array( $stored ) && self::normalise( $stored ) === $current ) {
			return;
		}

		$before = is_array( $stored ) ? self::normalise( $stored ) : array();

		foreach ( KnownPlugins::AREAS as $area ) {
			$now  = $current[ $area ] ?? array();
			$then = $before[ $area ] ?? array();

			foreach ( array_diff( $now, $then ) as $plugin ) {
				$this->events->log(
					'auth.conflict_detected',
					array(
						'area'   => $area,
						'plugin' => $plugin,
					)
				);
			}

			foreach ( array_diff( $then, $now ) as $plugin ) {
				$this->events->log(
					'auth.conflict_cleared',
					array(
						'area'   => $area,
						'plugin' => $plugin,
					)
				);
			}
		}

		update_option( self::OPTION, $current, true );
	}

	/**
	 * Site Health › Info › EditorialOrbit: what sign-in defers to other plugins.
	 *
	 * @param mixed $info Site Health sections.
	 * @return mixed
	 */
	public function site_health( $info ) {
		if ( ! is_array( $info ) ) {
			return $info;
		}

		if ( ! isset( $info['editorialorbit'] ) || ! is_array( $info['editorialorbit'] ) ) {
			$info['editorialorbit'] = array(
				'label'  => 'EditorialOrbit',
				'fields' => array(),
			);
		}

		$labels = array(
			'two_step' => __( 'Sign-in: two-step verification handled by', 'editorialorbit' ),
			'lockout'  => __( 'Sign-in: lockout handled by', 'editorialorbit' ),
			'styles'   => __( 'Sign-in: login page styled by', 'editorialorbit' ),
			'social'   => __( 'Sign-in: Google or Microsoft buttons also shown by', 'editorialorbit' ),
		);

		$result = $this->detect();
		foreach ( $labels as $area => $label ) {
			$info['editorialorbit']['fields'][ 'sign_in_' . $area ] = array(
				'label' => $label,
				'value' => isset( $result[ $area ] ) ? implode( ', ', $result[ $area ] ) : __( 'Nothing (EditorialOrbit handles it)', 'editorialorbit' ),
				'debug' => isset( $result[ $area ] ) ? implode( ', ', $result[ $area ] ) : 'none',
			);
		}

		return $info;
	}

	/**
	 * Active plugin files on this site, network-active ones included.
	 *
	 * @return list<string>
	 */
	public static function active_plugin_files(): array {
		$active = get_option( 'active_plugins', array() );
		$files  = is_array( $active ) ? array_values( array_filter( $active, 'is_string' ) ) : array();

		if ( is_multisite() ) {
			$network = get_site_option( 'active_sitewide_plugins', array() );
			if ( is_array( $network ) ) {
				$files = array_merge( $files, array_keys( array_filter( $network ) ) );
			}
		}

		return array_values( array_unique( array_map( 'strval', $files ) ) );
	}

	/**
	 * Whether a check matches.
	 *
	 * @param array<string, mixed> $check  The check.
	 * @param array<int, string>   $active Active plugin files.
	 */
	private static function matches( array $check, array $active ): bool {
		$found = false;

		foreach ( (array) ( $check['classes'] ?? array() ) as $class_name ) {
			if ( is_string( $class_name ) && class_exists( $class_name, false ) ) {
				$found = true;
				break;
			}
		}

		if ( ! $found ) {
			foreach ( (array) ( $check['constants'] ?? array() ) as $constant ) {
				if ( is_string( $constant ) && defined( $constant ) ) {
					$found = true;
					break;
				}
			}
		}

		if ( ! $found ) {
			$found = array() !== array_intersect( (array) ( $check['plugins'] ?? array() ), $active );
		}

		if ( ! $found ) {
			return false;
		}

		return ! isset( $check['when'] ) || ! is_callable( $check['when'] ) || (bool) call_user_func( $check['when'] );
	}

	/**
	 * A stored result in the shape detect() returns.
	 *
	 * @param array<mixed> $stored Stored option.
	 * @return array<string, list<string>>
	 */
	private static function normalise( array $stored ): array {
		$result = array();

		foreach ( KnownPlugins::AREAS as $area ) {
			if ( isset( $stored[ $area ] ) && is_array( $stored[ $area ] ) && array() !== $stored[ $area ] ) {
				$result[ $area ] = array_values( array_map( 'strval', $stored[ $area ] ) );
			}
		}

		ksort( $result );

		return $result;
	}
}
