<?php
/**
 * This site's addresses for a connection (sso.md §5.1): what admins copy into the provider.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * Every endpoint is a wp-login.php action, so it follows `wp_login_url()` when a security
 * plugin renames the login page. The SAML entity ID is an identifier, not a page.
 */
final class Endpoints {

	/**
	 * A wp-login.php action URL.
	 *
	 * @param string                $action Action.
	 * @param array<string, string> $args  More query args.
	 */
	public static function login_action( string $action, array $args = array() ): string {
		return add_query_arg( array_merge( array( 'action' => $action ), $args ), wp_login_url() );
	}

	/**
	 * SAML entity ID: `{home}/eorb-sso/{slug}`. A network connection has one entity ID for
	 * every site, the network's main site's, so the provider knows it as one app; each site
	 * keeps its own Assertion Consumer Service address (EO-SSO-017).
	 *
	 * @param Connection $c Connection.
	 */
	public static function entity_id( Connection $c ): string {
		if ( 'network' === $c->scope() && is_multisite() ) {
			return get_home_url( get_main_site_id(), '/eorb-sso/' . $c->slug() );
		}

		return home_url( '/eorb-sso/' . $c->slug() );
	}

	/**
	 * SAML Assertion Consumer Service.
	 *
	 * @param Connection $c Connection.
	 */
	public static function acs_url( Connection $c ): string {
		return self::login_action( 'eorb_saml_acs', array( 'connection' => $c->slug() ) );
	}

	/**
	 * SAML Single Logout.
	 *
	 * @param Connection $c Connection.
	 */
	public static function slo_url( Connection $c ): string {
		return self::login_action( 'eorb_saml_sls', array( 'connection' => $c->slug() ) );
	}

	/**
	 * Our SAML metadata.
	 *
	 * @param Connection $c Connection.
	 */
	public static function metadata_url( Connection $c ): string {
		return self::login_action( 'eorb_saml_metadata', array( 'connection' => $c->slug() ) );
	}

	/**
	 * OIDC redirect URI (one for every connection: the connection comes from `state`).
	 */
	public static function redirect_uri(): string {
		return self::login_action( 'eorb_oidc_callback' );
	}

	/**
	 * Where the provider sends people after signing out.
	 */
	public static function post_logout_redirect_uri(): string {
		return add_query_arg( 'loggedout', 'true', wp_login_url() );
	}

	/**
	 * OIDC back-channel logout.
	 *
	 * @param Connection $c Connection.
	 */
	public static function backchannel_uri( Connection $c ): string {
		return self::login_action( 'eorb_oidc_backchannel', array( 'connection' => $c->slug() ) );
	}

	/**
	 * The block the REST API returns: `sp` for SAML, `rp` for OIDC.
	 *
	 * @param Connection $c Connection.
	 * @return array<string, array<string, string>>
	 */
	public static function for_rest( Connection $c ): array {
		if ( 'oidc' === $c->protocol() ) {
			return array(
				'rp' => array(
					'redirect_uri'             => self::redirect_uri(),
					'post_logout_redirect_uri' => self::post_logout_redirect_uri(),
					'backchannel_logout_uri'   => self::backchannel_uri( $c ),
				),
			);
		}

		return array(
			'sp' => array(
				'entity_id'    => self::entity_id( $c ),
				'acs_url'      => self::acs_url( $c ),
				'slo_url'      => self::slo_url( $c ),
				'metadata_url' => self::metadata_url( $c ),
			),
		);
	}
}
