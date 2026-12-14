<?php
/**
 * The M5 ways to sign in and two-step verification, inside module `sign_in` (R67, R500).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn;

use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Core\Auth\AuthEvents;
use EditorialOrbit\Core\Auth\AuthSettings;
use EditorialOrbit\Core\Auth\Conflicts\ConflictDetector;
use EditorialOrbit\Core\Auth\Limits\Lockout;
use EditorialOrbit\Core\Auth\Limits\RateLimiter;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Modules\SignIn\Cli\AuthCommand;
use EditorialOrbit\Modules\SignIn\Emergency\EmergencyAdmin;
use EditorialOrbit\Modules\SignIn\Invite\InviteFlow;
use EditorialOrbit\Modules\SignIn\Link\SignInLinkController;
use EditorialOrbit\Modules\SignIn\Link\SignInLinkMailer;
use EditorialOrbit\Modules\SignIn\Login\SessionStarter;
use EditorialOrbit\Modules\SignIn\Oidc\OidcClient;
use EditorialOrbit\Modules\SignIn\Oidc\StateStore;
use EditorialOrbit\Modules\SignIn\Password\PasswordPolicy;
use EditorialOrbit\Modules\SignIn\Rest\ProvidersController;
use EditorialOrbit\Modules\SignIn\Rest\SignInMethodsController;
use EditorialOrbit\Modules\SignIn\Rest\TwoStepController;
use EditorialOrbit\Modules\SignIn\Social\CloudBrokerProvider;
use EditorialOrbit\Modules\SignIn\Social\GoogleProvider;
use EditorialOrbit\Modules\SignIn\Social\IdentityLinker;
use EditorialOrbit\Modules\SignIn\Social\MicrosoftProvider;
use EditorialOrbit\Modules\SignIn\Social\SocialLoginController;
use EditorialOrbit\Modules\SignIn\Tokens\TokenHasher;
use EditorialOrbit\Modules\SignIn\Tokens\TokenRepository;
use EditorialOrbit\Modules\SignIn\TwoStep\DeviceTrust;
use EditorialOrbit\Modules\SignIn\TwoStep\RoleRequirement;
use EditorialOrbit\Modules\SignIn\TwoStep\TwoStepChallenge;
use EditorialOrbit\Modules\SignIn\TwoStep\TwoStepManager;
use EditorialOrbit\Modules\SignIn\TwoStep\TwoStepSetup;
use EditorialOrbit\Modules\SignIn\TwoStep\TwoStepStore;
use EditorialOrbit\Modules\SignIn\TwoStep\UsersTwoStep;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Continue with Google and Microsoft (the site's own app registrations, free), sign-in links,
 * two-step verification and the emergency admin (auth.md §3–§9). Every way ends in core's
 * session (ADR-023). The profile gets **Two-step verification** and **Ways to sign in** (entry
 * `two-step`), and Settings › Sign-in its M5 context.
 */
final class SignInMethods {

	/**
	 * The profile entry.
	 */
	public const PROFILE_ENTRY = 'two-step';

	/**
	 * Register the services.
	 *
	 * @param Container $c The plugin container.
	 */
	public static function register( Container $c ): void {
		$c->singleton( TwoStepStore::class, static fn(): TwoStepStore => new TwoStepStore() );
		$c->singleton( DeviceTrust::class, static fn(): DeviceTrust => new DeviceTrust() );
		$c->singleton(
			RoleRequirement::class,
			static fn( Container $c ): RoleRequirement => new RoleRequirement( $c->get( AuthSettings::class ), $c->get( TwoStepStore::class ) )
		);
		$c->singleton(
			TwoStepManager::class,
			static fn( Container $c ): TwoStepManager => new TwoStepManager(
				$c->get( TwoStepStore::class ),
				$c->get( DeviceTrust::class ),
				$c->get( RoleRequirement::class ),
				$c->get( ConflictDetector::class ),
				$c->get( AuthSettings::class ),
				$c->get( AuthEvents::class )
			)
		);
		$c->singleton( SessionStarter::class, static fn( Container $c ): SessionStarter => new SessionStarter( $c->get( AuthEvents::class ) ) );
		$c->singleton(
			TwoStepChallenge::class,
			static fn( Container $c ): TwoStepChallenge => new TwoStepChallenge(
				$c->get( TwoStepManager::class ),
				$c->get( SessionStarter::class ),
				$c->get( RateLimiter::class ),
				$c->get( AuthSettings::class ),
				$c->get( AuthEvents::class )
			)
		);
		$c->singleton( TwoStepSetup::class, static fn( Container $c ): TwoStepSetup => new TwoStepSetup( $c->get( TwoStepManager::class ) ) );
		$c->singleton( UsersTwoStep::class, static fn( Container $c ): UsersTwoStep => new UsersTwoStep( $c->get( TwoStepManager::class ) ) );
		$c->singleton( PasswordPolicy::class, static fn( Container $c ): PasswordPolicy => new PasswordPolicy( $c->get( AuthSettings::class ) ) );
		$c->singleton( EmergencyAdmin::class, static fn( Container $c ): EmergencyAdmin => new EmergencyAdmin( $c->get( AuthSettings::class ), $c->get( AuthEvents::class ) ) );
		$c->singleton(
			SignInLinkController::class,
			static fn( Container $c ): SignInLinkController => new SignInLinkController(
				$c->get( TokenRepository::class ),
				$c->get( TokenHasher::class ),
				new SignInLinkMailer(),
				$c->get( AuthSettings::class ),
				$c->get( RateLimiter::class ),
				$c->get( Lockout::class ),
				$c->get( AuthEvents::class ),
				$c->get( TwoStepChallenge::class )
			)
		);
		$c->singleton( OidcClient::class, static fn(): OidcClient => new OidcClient() );
		$c->singleton( GoogleProvider::class, static fn( Container $c ): GoogleProvider => new GoogleProvider( $c->get( AuthSettings::class ) ) );
		$c->singleton( MicrosoftProvider::class, static fn( Container $c ): MicrosoftProvider => new MicrosoftProvider( $c->get( AuthSettings::class ) ) );
		$c->singleton( IdentityLinker::class, static fn( Container $c ): IdentityLinker => new IdentityLinker( $c->get( AuthSettings::class ), $c->get( AuthEvents::class ) ) );
		$c->singleton(
			SocialLoginController::class,
			static fn( Container $c ): SocialLoginController => new SocialLoginController(
				array( $c->get( GoogleProvider::class ), $c->get( MicrosoftProvider::class ) ),
				$c->get( OidcClient::class ),
				new StateStore(),
				$c->get( IdentityLinker::class ),
				$c->get( TwoStepChallenge::class ),
				$c->get( InviteFlow::class ),
				$c->get( TokenRepository::class ),
				$c->get( AuthSettings::class ),
				$c->get( AuthEvents::class )
			)
		);
		$c->singleton( TwoStepController::class, static fn( Container $c ): TwoStepController => new TwoStepController( $c->get( TwoStepManager::class ) ) );
		$c->singleton(
			SignInMethodsController::class,
			static fn( Container $c ): SignInMethodsController => new SignInMethodsController(
				$c->get( IdentityLinker::class ),
				$c->get( SocialLoginController::class ),
				$c->get( TwoStepManager::class ),
				$c->get( AuthSettings::class )
			)
		);
		$c->singleton(
			ProvidersController::class,
			static fn( Container $c ): ProvidersController => new ProvidersController( $c->get( SocialLoginController::class ), $c->get( OidcClient::class ) )
		);
	}

	/**
	 * Add the hooks.
	 *
	 * @param Container $c The plugin container.
	 */
	public static function boot( Container $c ): void {
		$c->get( PasswordPolicy::class )->register();
		$c->get( EmergencyAdmin::class )->register();
		$c->get( TwoStepChallenge::class )->register();
		$c->get( TwoStepSetup::class )->register();
		$c->get( UsersTwoStep::class )->register();
		$c->get( SignInLinkController::class )->register();
		$c->get( SocialLoginController::class )->register();

		add_action(
			'rest_api_init',
			static function () use ( $c ): void {
				$c->get( TwoStepController::class )->register_routes();
				$c->get( SignInMethodsController::class )->register_routes();
				$c->get( ProvidersController::class )->register_routes();
			}
		);
		add_filter( 'eorb_sign_in_settings_context', static fn( $context ) => self::settings_context( $c, $context ) );
		add_action( 'show_user_profile', static fn( $user ) => self::profile( $c, $user ), 5 );
		add_action( 'after_password_reset', static fn( $user ) => self::password_changed( $c, $user ) );
		add_action( 'profile_update', static fn( $user_id, $old = null ) => self::profile_updated( $c, $user_id, $old ), 10, 2 );

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'editorialorbit auth', new AuthCommand( static fn( string $id ): object => $c->get( $id ) ) );
		}
	}

	/**
	 * `eorb_sign_in_settings_context`: the M5 parts of Settings › Sign-in.
	 *
	 * @param Container $c       The plugin container.
	 * @param mixed     $context Context so far.
	 * @return mixed
	 */
	public static function settings_context( Container $c, $context ) {
		if ( ! is_array( $context ) ) {
			return $context;
		}

		$roles = array();
		foreach ( wp_roles()->get_names() as $key => $name ) {
			$roles[] = array(
				'key'  => (string) $key,
				'name' => translate_user_role( (string) $name ),
			);
		}

		$admins = array();
		foreach ( get_users(
			array(
				'role'    => 'administrator',
				'number'  => 200,
				'orderby' => 'display_name',
			)
		) as $user ) {
			if ( $user instanceof WP_User ) {
				$admins[] = array(
					'id'    => $user->ID,
					'name'  => $user->display_name,
					'email' => $user->user_email,
				);
			}
		}

		$manager   = $c->get( TwoStepManager::class );
		$conflicts = $c->get( ConflictDetector::class );
		$cloud     = new CloudBrokerProvider();

		$context['m5']               = true;
		$context['redirectUri']      = OidcClient::redirect_uri();
		$context['roles']            = $roles;
		$context['administrators']   = $admins;
		$context['twoStepHandledBy'] = $manager->deferred_to();
		$context['twoStepCounts']    = $manager->roles()->counts( array_column( $roles, 'key' ) );
		$context['socialHandledBy']  = $conflicts->handled_by( 'social' );
		$context['emergencyLost']    = (bool) get_option( EmergencyAdmin::LOST_OPTION, false );
		$context['cloudBroker']      = $cloud->describe();
		$context['usersUrl']         = admin_url( 'users.php' );
		$context['guides']           = array(
			'google'    => 'https://editorialorbit.com/docs/sign-in/google',
			'microsoft' => 'https://editorialorbit.com/docs/sign-in/microsoft',
		);
		$context['webmail']          = Social\DomainPolicy::WEBMAIL;
		$context['secretConstants']  = array(
			'google'    => defined( 'EORB_AUTH_GOOGLE_CLIENT_SECRET' ),
			'microsoft' => defined( 'EORB_AUTH_MICROSOFT_CLIENT_SECRET' ),
		);

		return $context;
	}

	/**
	 * `show_user_profile` (own profile): Two-step verification and Ways to sign in.
	 *
	 * @param Container $c    The plugin container.
	 * @param mixed     $user The person.
	 */
	public static function profile( Container $c, $user ): void {
		if ( ! $user instanceof WP_User || get_current_user_id() !== $user->ID ) {
			return;
		}
		$loader = $c->has( AssetLoader::class ) ? $c->get( AssetLoader::class ) : null;
		if ( ! $loader instanceof AssetLoader || ! $loader->enqueue_entry( self::PROFILE_ENTRY ) ) {
			return;
		}

		$manager = $c->get( TwoStepManager::class );
		$data    = array(
			'twoStep'   => $manager->status( $user ),
			'siteName'  => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			'loginUrl'  => wp_login_url(),
			'message'   => self::profile_message(),
			'restNonce' => wp_create_nonce( 'wp_rest' ),
		);
		wp_add_inline_script( 'editorialorbit-' . self::PROFILE_ENTRY, 'window.eorbProfileSignIn = ' . wp_json_encode( $data ) . ';', 'before' );

		echo '<div id="eo-sign-in-profile" class="eo-root eo-profile-sign-in"></div>';
	}

	/**
	 * A provider message after linking from the profile (`eorb_linked`, or `eorb_auth_msg`).
	 *
	 * @return array{code: string, provider: string}|null
	 */
	private static function profile_message(): ?array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only: fixed codes.
		$provider = isset( $_GET['provider'] ) && is_string( $_GET['provider'] ) ? sanitize_key( wp_unslash( $_GET['provider'] ) ) : '';
		if ( isset( $_GET['eorb_linked'] ) && is_string( $_GET['eorb_linked'] ) ) {
			return array(
				'code'     => 'linked',
				'provider' => sanitize_key( wp_unslash( $_GET['eorb_linked'] ) ),
			);
		}
		if ( isset( $_GET['eorb_auth_msg'] ) && is_string( $_GET['eorb_auth_msg'] ) ) {
			return array(
				'code'     => sanitize_key( wp_unslash( $_GET['eorb_auth_msg'] ) ),
				'provider' => $provider,
			);
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return null;
	}

	/**
	 * `after_password_reset`: remembered devices are forgotten; a chosen password counts.
	 *
	 * @param Container $c    The plugin container.
	 * @param mixed     $user The person.
	 */
	public static function password_changed( Container $c, $user ): void {
		if ( $user instanceof WP_User ) {
			$c->get( DeviceTrust::class )->forget_all( $user->ID );
			delete_user_meta( $user->ID, IdentityLinker::META_NO_PASSWORD );
		}
	}

	/**
	 * `profile_update`: a new password forgets remembered devices.
	 *
	 * @param Container $c       The plugin container.
	 * @param mixed     $user_id User ID.
	 * @param mixed     $old     The user before.
	 */
	public static function profile_updated( Container $c, $user_id, $old = null ): void {
		if ( ! is_numeric( $user_id ) || ! $old instanceof WP_User ) {
			return;
		}
		$user = get_userdata( (int) $user_id );
		if ( $user instanceof WP_User && $user->user_pass !== $old->user_pass ) {
			self::password_changed( $c, $user );
		}
	}
}
