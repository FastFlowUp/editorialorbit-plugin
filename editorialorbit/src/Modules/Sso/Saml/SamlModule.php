<?php
/**
 * Registers SAML sign-in, logout, metadata, certificate routes and jobs (M6-T04…T06, T13).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Saml;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Modules\Sso\Connections\Connection;
use EditorialOrbit\Modules\Sso\Connections\ConnectionResolver;
use EditorialOrbit\Modules\Sso\Connections\MetadataReader;
use EditorialOrbit\Modules\Sso\Jobs\CertificateExpiryJob;
use EditorialOrbit\Modules\Sso\Jobs\MetadataRefreshJob;
use EditorialOrbit\Modules\Sso\Login\ProtocolRegistry;
use EditorialOrbit\Modules\Sso\Login\SessionPolicy;
use EditorialOrbit\Modules\Sso\Login\SignInFinisher;
use EditorialOrbit\Modules\Sso\Schema\SsoSchema;
use EditorialOrbit\Modules\Sso\SsoSettings;
use EditorialOrbit\Modules\Sso\Support\SsoLog;

defined( 'ABSPATH' ) || exit;

/**
 * The SAML part of the Single sign-on module. Front-end endpoints are wp-login.php actions
 * (sso.md §5.1); none of them run while `EORB_SSO_DISABLE` is set.
 */
final class SamlModule {

	/**
	 * Services.
	 *
	 * @param Container $c Container.
	 */
	public static function register( Container $c ): void {
		$opt = static fn( Container $c, string $id ) => $c->has( $id ) ? $c->get( $id ) : null;

		$c->singleton( RequestStore::class, static fn(): RequestStore => new RequestStore() );
		$c->singleton( ReplayCache::class, static fn(): ReplayCache => new ReplayCache() );
		$c->singleton( AssertionValidator::class, static fn(): AssertionValidator => new AssertionValidator() );
		$c->singleton( MetadataReader::class, static fn(): MetadataReader => new MetadataReader() );
		$c->singleton(
			LoginController::class,
			static fn( Container $c ): LoginController => new LoginController(
				$c->get( ConnectionResolver::class ),
				$c->get( SignInFinisher::class ),
				$c->get( RequestStore::class ),
				$c->get( ReplayCache::class ),
				$c->get( AssertionValidator::class )
			)
		);
		$c->singleton(
			LogoutController::class,
			static fn( Container $c ): LogoutController => new LogoutController(
				$c->get( ConnectionResolver::class ),
				$c->get( SignInFinisher::class ),
				$c->get( SessionPolicy::class ),
				$c->get( RequestStore::class )
			)
		);
		$c->singleton( SamlRestController::class, static fn( Container $c ): SamlRestController => new SamlRestController( $c->get( MetadataReader::class ), $c->get( SsoLog::class ) ) );
		$c->singleton( MetadataRefreshJob::class, static fn( Container $c ): MetadataRefreshJob => new MetadataRefreshJob( $c->get( MetadataReader::class ), $c->get( SsoLog::class ), $opt( $c, Notifier::class ) ) );
		$c->singleton( CertificateExpiryJob::class, static fn( Container $c ): CertificateExpiryJob => new CertificateExpiryJob( $c->get( SsoLog::class ), $opt( $c, Notifier::class ) ) );
	}

	/**
	 * Hooks.
	 *
	 * @param Container $c Container.
	 */
	public static function boot( Container $c ): void {
		add_action( 'rest_api_init', static fn() => $c->get( SamlRestController::class )->register_routes() );
		add_action( MetadataRefreshJob::HOOK, static fn() => $c->get( MetadataRefreshJob::class )->run() );
		add_action(
			CertificateExpiryJob::HOOK,
			static function () use ( $c ): void {
				$c->get( CertificateExpiryJob::class )->run();
			}
		);

		if ( SsoSettings::disabled_by_constant() || ! $c->get( SsoSchema::class )->is_current() ) {
			return;
		}

		$c->get( ProtocolRegistry::class )->add_starter(
			'saml',
			static function ( Connection $connection, array $relay, bool $force_authn ) use ( $c ): void {
				$c->get( LoginController::class )->start( $connection, $relay, $force_authn );
			}
		);
		$c->get( SessionPolicy::class )->register_logout_builder(
			'saml',
			static fn( Connection $connection, array $session, string $return_to ): ?string => $c->get( LogoutController::class )->logout_url( $connection, $session, $return_to )
		);

		add_action( 'login_form_eorb_saml_acs', static fn() => $c->get( LoginController::class )->acs() );
		add_action( 'login_form_eorb_saml_sls', static fn() => $c->get( LogoutController::class )->sls() );
		add_action(
			'login_form_eorb_saml_metadata',
			static function () use ( $c ): void {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public metadata.
				$slug = isset( $_GET['connection'] ) ? sanitize_key( wp_unslash( $_GET['connection'] ) ) : '';
				$c->get( LoginController::class )->metadata( $slug );
			}
		);
		add_action(
			'template_redirect',
			static function () use ( $c ): void {
				$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
				$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
				if ( str_contains( $path, '/eorb-sso/' ) ) {
					$c->get( LoginController::class )->entity_id_redirect( $path );
				}
			},
			1
		);
	}
}
