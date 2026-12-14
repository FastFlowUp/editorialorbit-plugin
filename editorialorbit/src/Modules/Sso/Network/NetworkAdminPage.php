<?php
/**
 * Network Admin › EditorialOrbit › Single sign-on (EO-SSO-017, R55b, M6-T37).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Network;

use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Modules\Sso\Admin\SsoAdmin;
use EditorialOrbit\Modules\Sso\SsoSettings;
use EditorialOrbit\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * The super admin's page for the network's sign-in provider. It reuses the site screen's
 * list, setup wizard, connection page and test sign-in (`assets/src/network-sso/`), pointed at
 * the `/network/sso/*` routes, plus the one network setting "Sites can use their own provider".
 * Require single sign-on, the emergency admin and automatic account updates stay per site, so
 * they aren't on this page. Needs `manage_network_options`; the routes check it too.
 */
final class NetworkAdminPage {

	/**
	 * The page slug (and the EditorialOrbit network menu's).
	 */
	public const SLUG = 'eorb-network-sso';

	/**
	 * The script entry (a folder in assets/src) and its handle.
	 */
	public const ENTRY  = 'network-sso';
	public const HANDLE = 'editorialorbit-network-sso';

	/**
	 * The capability.
	 */
	public const CAPABILITY = 'manage_network_options';

	/**
	 * Nothing to bind.
	 *
	 * @param Container $container Container.
	 */
	public static function register( Container $container ): void {
		unset( $container );
	}

	/**
	 * Add the menu on multisite.
	 *
	 * @param Container $container Container.
	 */
	public static function boot( Container $container ): void {
		unset( $container );
		if ( is_multisite() ) {
			add_action( 'network_admin_menu', array( self::class, 'menu' ) );
		}
	}

	/**
	 * `network_admin_menu`: EditorialOrbit › Single sign-on.
	 */
	public static function menu(): void {
		$hook = add_menu_page(
			__( 'Single sign-on', 'editorialorbit' ),
			__( 'EditorialOrbit', 'editorialorbit' ),
			self::CAPABILITY,
			self::SLUG,
			array( self::class, 'render' ),
			'dashicons-admin-network',
			30
		);
		add_submenu_page(
			self::SLUG,
			__( 'Single sign-on', 'editorialorbit' ),
			__( 'Single sign-on', 'editorialorbit' ),
			self::CAPABILITY,
			self::SLUG,
			array( self::class, 'render' )
		);
		if ( is_string( $hook ) && '' !== $hook ) {
			add_action( 'load-' . $hook, array( self::class, 'load' ) );
		}
	}

	/**
	 * `load-{hook}`: the script, Orbit UI and the page's context.
	 */
	public static function load(): void {
		$container = Plugin::instance()->container();
		if ( ! $container->has( AssetLoader::class ) ) {
			return;
		}
		$loader = $container->get( AssetLoader::class );
		add_action(
			'admin_enqueue_scripts',
			static function () use ( $loader ): void {
				if ( $loader->enqueue_entry( self::ENTRY ) ) {
					wp_add_inline_script( self::HANDLE, 'window.eorbSsoSettings = ' . wp_json_encode( self::context() ) . ';', 'before' );
				}
			},
			20
		);
	}

	/**
	 * The page's context: the site screen's, marked as the network's.
	 *
	 * @return array<string, mixed>
	 */
	public static function context(): array {
		$context                 = SsoAdmin::context();
		$context['networkAdmin'] = true;
		$context['network']      = array(
			'multisite'         => true,
			'usesNetwork'       => false,
			'networkConnection' => null,
			'allowSiteOverride' => SsoSettings::network()['allow_site_override'],
		);
		$context['siteName']     = wp_specialchars_decode( (string) get_network_option( null, 'site_name', '' ), ENT_QUOTES );

		return $context;
	}

	/**
	 * The data the script starts from.
	 *
	 * @return array<string, mixed>
	 */
	public static function boot_data(): array {
		return array(
			'screen'    => self::ENTRY,
			'page'      => self::SLUG,
			'restRoot'  => esc_url_raw( rest_url( 'editorialorbit/v1' ) ),
			'restNonce' => wp_create_nonce( 'wp_rest' ),
			'adminUrl'  => esc_url_raw( network_admin_url() ),
			'version'   => defined( 'EORB_VERSION' ) ? EORB_VERSION : '',
			'user'      => array( 'id' => get_current_user_id() ),
		);
	}

	/**
	 * Print the mount node.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You don\'t have access to this page.', 'editorialorbit' ), 403 );
		}
		printf(
			'<div class="wrap eo-screen"><hr class="wp-header-end" hidden /><div id="eo-app" class="eo-root" data-eo-screen="%1$s" data-eo-boot="%2$s"><p class="eo-screen__loading">%3$s</p></div></div>',
			esc_attr( self::ENTRY ),
			esc_attr( (string) wp_json_encode( self::boot_data() ) ),
			esc_html__( 'Loading…', 'editorialorbit' )
		);
	}
}
