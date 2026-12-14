<?php
/**
 * Registers the OpenID Connect part of the Single sign-on module (M6-T07, M6-T13).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Oidc;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Modules\Sso\Connections\Connection;
use EditorialOrbit\Modules\Sso\Connections\ConnectionResolver;
use EditorialOrbit\Modules\Sso\Login\ProtocolRegistry;
use EditorialOrbit\Modules\Sso\Login\SessionPolicy;
use EditorialOrbit\Modules\Sso\Login\SignInFinisher;

defined( 'ABSPATH' ) || exit;

/**
 * Services, the `oidc` starter, the callback and back-channel actions on wp-login.php, and
 * the RP-initiated logout address.
 */
final class OidcModule {

	/**
	 * Services.
	 *
	 * @param Container $c Container.
	 */
	public static function register( Container $c ): void {
		$c->singleton( Http::class, static fn(): Http => new Http() );
		$c->singleton( Discovery::class, static fn( Container $c ): Discovery => new Discovery( $c->get( Http::class ) ) );
		$c->singleton( JwksCache::class, static fn( Container $c ): JwksCache => new JwksCache( $c->get( Http::class ) ) );
		$c->singleton( IdTokenValidator::class, static fn( Container $c ): IdTokenValidator => new IdTokenValidator( $c->get( JwksCache::class ) ) );
		$c->singleton( StateStore::class, static fn(): StateStore => new StateStore() );
		$c->singleton( ClientFactory::class, static fn( Container $c ): ClientFactory => new ClientFactory( $c->get( Http::class ) ) );
		$c->singleton(
			LoginController::class,
			static fn( Container $c ): LoginController => new LoginController(
				$c->get( Discovery::class ),
				$c->get( StateStore::class ),
				$c->get( ClientFactory::class ),
				$c->get( IdTokenValidator::class ),
				$c->get( ConnectionResolver::class ),
				$c->get( SignInFinisher::class )
			)
		);
		$c->singleton(
			BackChannelLogout::class,
			static fn( Container $c ): BackChannelLogout => new BackChannelLogout(
				$c->get( Discovery::class ),
				$c->get( IdTokenValidator::class ),
				$c->get( ConnectionResolver::class ),
				$c->get( SessionPolicy::class ),
				$c->get( SignInFinisher::class )
			)
		);
	}

	/**
	 * Hooks.
	 *
	 * @param Container $c Container.
	 */
	public static function boot( Container $c ): void {
		$c->get( ProtocolRegistry::class )->add_starter( 'oidc', array( self::class, 'start' ) );
		$c->get( SessionPolicy::class )->register_logout_builder( 'oidc', array( BackChannelLogout::class, 'logout_url' ) );
		add_action( 'login_form_eorb_oidc_callback', array( self::class, 'callback' ) );
		add_action( 'login_form_eorb_oidc_backchannel', array( self::class, 'backchannel' ) );
	}

	/**
	 * The `oidc` starter.
	 *
	 * @param Connection           $connection  Connection.
	 * @param array<string, mixed> $relay       RelayState payload.
	 * @param bool                 $force_authn Test sign-in.
	 */
	public static function start( Connection $connection, array $relay, bool $force_authn = false ): void {
		self::container()->get( LoginController::class )->start( $connection, $relay, $force_authn );
	}

	/**
	 * `login_form_eorb_oidc_callback`.
	 */
	public static function callback(): void {
		self::container()->get( LoginController::class )->callback();
	}

	/**
	 * `login_form_eorb_oidc_backchannel`.
	 */
	public static function backchannel(): void {
		self::container()->get( BackChannelLogout::class )->handle();
	}

	/**
	 * The container.
	 */
	private static function container(): Container {
		return \EditorialOrbit\Plugin::instance()->container();
	}
}
