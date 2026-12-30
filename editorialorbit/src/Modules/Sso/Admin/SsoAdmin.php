<?php
/**
 * What Settings › Single sign-on needs beyond its REST routes (SCR-SSO-01, SCR-SSO-02).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Admin;

use EditorialOrbit\Core\Auth\ProviderRoles;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Modules\Sso\Connections\ConnectionResolver;
use EditorialOrbit\Modules\Sso\Connections\Presets;
use EditorialOrbit\Modules\Sso\SsoSettings;
use EditorialOrbit\Plugin;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * The section itself is a lazy chunk of the Settings screen (`settings-sso`). On that screen,
 * for people with `eorb_manage_sso`, `window.eorbSsoSettings` carries the presets, the
 * wp-config lock, the network state and the pickers' choices (roles, teams, administrators,
 * people who can take open work). No secrets, nothing per connection.
 */
final class SsoAdmin {

	/**
	 * The Settings screen's script handle.
	 */
	public const SCRIPT_HANDLE = 'editorialorbit-settings';

	/**
	 * Nothing to bind.
	 *
	 * @param Container $container Container.
	 */
	public static function register( Container $container ): void {
		unset( $container );
	}

	/**
	 * Hook the Settings screen.
	 *
	 * @param Container $container Container.
	 */
	public static function boot( Container $container ): void {
		unset( $container );
		add_action( 'admin_enqueue_scripts', array( self::class, 'add_context' ), 20 );
	}

	/**
	 * `admin_enqueue_scripts`: print the context before the Settings script.
	 */
	public static function add_context(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- routing value compared with a fixed slug.
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		if ( 'eorb-settings' !== $page || ! current_user_can( 'eorb_manage_sso' ) || ! wp_script_is( self::SCRIPT_HANDLE, 'registered' ) ) {
			return;
		}

		wp_add_inline_script(
			self::SCRIPT_HANDLE,
			'window.eorbSsoSettings = ' . wp_json_encode( self::context() ) . ';',
			'before'
		);
	}

	/**
	 * The section's context.
	 *
	 * @return array<string, mixed>
	 */
	public static function context(): array {
		$roles = array();
		foreach ( wp_roles()->get_names() as $key => $name ) {
			$roles[] = array(
				'key'      => (string) $key,
				'name'     => translate_user_role( (string) $name ),
				'provider' => ProviderRoles::allowed( (string) $key ),
			);
		}

		$teams = array();
		try {
			foreach ( ( new TeamRepository() )->search( '', 1, 200 ) as $team ) {
				$teams[] = array(
					'id'   => $team->id,
					'name' => $team->name,
				);
			}
		} catch ( Throwable $error ) {
			unset( $error );
		}

		$presets = array();
		foreach ( Presets::all() as $preset ) {
			$presets[] = $preset;
		}

		$network = array(
			'multisite'         => is_multisite(),
			'usesNetwork'       => false,
			'networkConnection' => null,
			'allowSiteOverride' => true,
		);
		if ( is_multisite() ) {
			$network['allowSiteOverride'] = SsoSettings::network()['allow_site_override'];
			try {
				$resolver = Plugin::instance()->container()->get( ConnectionResolver::class );
				if ( $resolver instanceof ConnectionResolver ) {
					$network['usesNetwork'] = $resolver->uses_network();
					$active                 = $resolver->network()->active();
					if ( array() !== $active ) {
						$network['networkConnection'] = array(
							'id'       => $active[0]->id(),
							'name'     => $active[0]->name(),
							'protocol' => $active[0]->protocol(),
						);
					}
				}
			} catch ( Throwable $error ) {
				unset( $error );
			}
		}

		return array(
			'presets'            => $presets,
			'disabledByConstant' => SsoSettings::disabled_by_constant(),
			'network'            => $network,
			'roles'              => $roles,
			'teams'              => $teams,
			'administrators'     => self::people( array( 'role' => 'administrator' ) ),
			'workOwners'         => self::people( array( 'capability' => 'eorb_edit_all_tasks' ) ),
			'currentUserId'      => get_current_user_id(),
			'siteName'           => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
		);
	}

	/**
	 * People for a picker (at most 200).
	 *
	 * @param array<string, string> $query `get_users()` filter.
	 * @phpstan-param array{role?: string, capability?: string} $query
	 * @return list<array{id: int, name: string, email: string}>
	 */
	private static function people( array $query ): array {
		$out = array();
		foreach (
			get_users(
				array_merge(
					$query,
					array(
						'number'  => 200,
						'orderby' => 'display_name',
						'fields'  => array( 'ID', 'display_name', 'user_email' ),
					)
				)
			) as $user
		) {
			$out[] = array(
				'id'    => (int) $user->ID,
				'name'  => (string) $user->display_name,
				'email' => (string) $user->user_email,
			);
		}

		return $out;
	}
}
