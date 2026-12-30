<?php
/**
 * The Single sign-on module (key `sso`): SAML and OpenID Connect sign-in and
 * the sign-in rules that go with them (M6, sso.md, R520).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso;

defined( 'ABSPATH' ) || exit;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Settings\SettingsRegistry;
use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Modules\Sso\Connections\ConnectionRepository;
use EditorialOrbit\Modules\Sso\Connections\ConnectionResolver;
use EditorialOrbit\Modules\Sso\Identity\EffectiveGroups;
use EditorialOrbit\Modules\Sso\Identity\GroupMapper;
use EditorialOrbit\Modules\Sso\Identity\IdentityLinkRepository;
use EditorialOrbit\Modules\Sso\Identity\IdentityResolver;
use EditorialOrbit\Modules\Sso\Identity\UserProvisioner;
use EditorialOrbit\Modules\Sso\Login\ProtocolRegistry;
use EditorialOrbit\Modules\Sso\Login\Responder;
use EditorialOrbit\Modules\Sso\Login\SessionPolicy;
use EditorialOrbit\Modules\Sso\Login\SignInFinisher;
use EditorialOrbit\Modules\Sso\Network\NetworkEvents;
use EditorialOrbit\Modules\Sso\Schema\SsoSchema;
use EditorialOrbit\Modules\Sso\Support\SsoLog;
use EditorialOrbit\Modules\Sso\Test\TestResultStore;
use Throwable;

/**
 * Loaded by the module loader when Single sign-on is switched on (off by default). Every local
 * feature here is free (ADR-024, R520); switching the module off stops Require SSO at once and
 * keeps every setting and link (SSO rule 10).
 *
 * The protocol parts register themselves through small module classes so each part can be
 * built and tested on its own: `Saml\SamlModule`, `Oidc\OidcModule`,
 * `Deprovision\DeprovisionModule`, `Admin\SsoAdmin` and `Login\LoginModule`.
 */
final class SsoServiceProvider implements ServiceProvider {

	/**
	 * Parts with `register( Container )` and `boot( Container )`, in boot order.
	 */
	public const PARTS = array(
		'EditorialOrbit\\Modules\\Sso\\Login\\LoginModule',
		'EditorialOrbit\\Modules\\Sso\\Saml\\SamlModule',
		'EditorialOrbit\\Modules\\Sso\\Oidc\\OidcModule',
		'EditorialOrbit\\Modules\\Sso\\Deprovision\\DeprovisionModule',
		'EditorialOrbit\\Modules\\Sso\\Admin\\SsoAdmin',
		'EditorialOrbit\\Modules\\Sso\\Network\\NetworkAdminPage',
	);

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Register the services.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;
		$opt             = static fn( Container $c, string $id ) => $c->has( $id ) ? $c->get( $id ) : null;

		$container->singleton( SsoSettings::class, static fn(): SsoSettings => new SsoSettings() );
		$container->singleton( SsoSchema::class, static fn(): SsoSchema => new SsoSchema() );
		$container->singleton( SsoLog::class, static fn( Container $c ): SsoLog => new SsoLog( $opt( $c, ActivityLogger::class ) ) );
		$container->singleton( ConnectionRepository::class, static fn(): ConnectionRepository => new ConnectionRepository() );
		$container->singleton(
			ConnectionResolver::class,
			static fn( Container $c ): ConnectionResolver => new ConnectionResolver( $c->get( ConnectionRepository::class ), new ConnectionRepository( true ), $c->get( SsoSettings::class ) )
		);
		$container->singleton( IdentityLinkRepository::class, static fn(): IdentityLinkRepository => new IdentityLinkRepository() );
		$container->singleton( UserProvisioner::class, static fn(): UserProvisioner => new UserProvisioner() );
		$container->singleton(
			IdentityResolver::class,
			static fn( Container $c ): IdentityResolver => new IdentityResolver( $c->get( IdentityLinkRepository::class ), $c->get( UserProvisioner::class ), $c->get( SsoLog::class ) )
		);
		$container->singleton( EffectiveGroups::class, static fn( Container $c ): EffectiveGroups => new EffectiveGroups( $c->get( IdentityLinkRepository::class ) ) );
		$container->singleton(
			GroupMapper::class,
			static fn( Container $c ): GroupMapper => new GroupMapper(
				$c->has( TeamRepository::class ) ? $c->get( TeamRepository::class ) : new TeamRepository(),
				$c->get( IdentityLinkRepository::class ),
				$c->get( SsoSettings::class ),
				$c->get( SsoLog::class )
			)
		);
		$container->singleton( TestResultStore::class, static fn(): TestResultStore => new TestResultStore() );
		$container->singleton( Responder::class, static fn(): Responder => new Responder() );
		$container->singleton( ProtocolRegistry::class, static fn(): ProtocolRegistry => new ProtocolRegistry() );
		$container->singleton(
			SessionPolicy::class,
			static fn( Container $c ): SessionPolicy => new SessionPolicy( $c->get( SsoSettings::class ), $c->get( ConnectionResolver::class ), $c->get( IdentityLinkRepository::class ), $c->get( SsoLog::class ) )
		);
		$container->singleton(
			SignInFinisher::class,
			static fn( Container $c ): SignInFinisher => new SignInFinisher(
				$c->get( IdentityResolver::class ),
				$c->get( GroupMapper::class ),
				$c->get( EffectiveGroups::class ),
				$c->get( IdentityLinkRepository::class ),
				$c->get( SessionPolicy::class ),
				$c->get( TestResultStore::class ),
				$c->get( SsoLog::class ),
				$c->get( Responder::class ),
				$c->has( TeamRepository::class ) ? $c->get( TeamRepository::class ) : new TeamRepository(),
				$opt( $c, Notifier::class )
			)
		);

		foreach ( self::PARTS as $part ) {
			if ( class_exists( $part ) ) {
				$part::register( $container );
			}
		}
	}

	/**
	 * Hooks only: services and the database are resolved inside the callbacks.
	 */
	public function boot(): void {
		$container = $this->container();
		add_action( 'admin_init', array( $this, 'maybe_install' ) );
		add_action( 'deleted_user', array( $this, 'user_deleted' ) );
		add_action( 'eorb_settings_saved', array( $this, 'settings_saved' ), 10, 3 );
		add_action( 'eorb_uninstall', array( $this, 'uninstall' ) );

		if ( $container->has( SettingsRegistry::class ) ) {
			$container->get( SettingsRegistry::class )->add_schema( new SsoTab( fn(): ConnectionResolver => $this->container()->get( ConnectionResolver::class ) ) );
		}

		// Sign-in hooks need the tables: skip them until the first install.
		if ( $container->get( SsoSchema::class )->is_current() ) {
			$container->get( SessionPolicy::class )->register();
		}

		foreach ( self::PARTS as $part ) {
			if ( class_exists( $part ) ) {
				$part::boot( $container );
			}
		}
	}

	/**
	 * Tables and recurring jobs.
	 */
	public function activate(): void {
		$this->container()->get( SsoSchema::class )->install();
		if ( is_multisite() && is_main_site() ) {
			update_network_option( null, 'eorb_sso_network_db_version', SsoSchema::VERSION );
		}
		$this->schedule();
	}

	/**
	 * Nothing to undo: the module switcher cancels the recurring jobs; settings and links stay.
	 */
	public function deactivate(): void {
	}

	/**
	 * `admin_init`: create or upgrade the tables when needed.
	 */
	public function maybe_install(): void {
		if ( $this->container()->get( SsoSchema::class )->is_current() ) {
			$this->schedule();
			return;
		}
		try {
			$this->activate();
		} catch ( Throwable $error ) {
			unset( $error ); // Site Health reports missing tables.
		}
	}

	/**
	 * Daily metadata refresh and certificate check (sso.md §10).
	 */
	private function schedule(): void {
		$container = $this->container();
		if ( ! $container->has( JobScheduler::class ) ) {
			return;
		}
		$jobs = $container->get( JobScheduler::class );
		if ( ! $jobs->is_ready() ) {
			return;
		}
		foreach ( array(
			'eorb_sso_metadata_refresh'  => '03:10',
			'eorb_sso_certificate_check' => '03:20',
		) as $hook => $time ) {
			if ( ! $jobs->has_pending( $hook, 'sso' ) ) {
				$jobs->schedule_daily( $hook, $time, 'sso' );
			}
		}
	}

	/**
	 * `deleted_user`: its links go too.
	 *
	 * @param int $user_id User.
	 */
	public function user_deleted( $user_id ): void {
		if ( $this->container()->get( SsoSchema::class )->is_current() ) {
			$this->container()->get( IdentityLinkRepository::class )->delete_for_user( (int) $user_id );
		}
	}

	/**
	 * `eorb_settings_saved` for `sso`: move the emergency admin to `eorb_settings_auth` (R67),
	 * and when Require SSO is switched on, turn app passwords off (unless chosen in the same
	 * save) and end every other password session (EO-SSO-007).
	 *
	 * @param string             $tab     Tab.
	 * @param array<int, string> $changed Changed keys.
	 * @param int                $user_id Who saved.
	 */
	public function settings_saved( $tab, $changed, $user_id ): void {
		if ( 'sso' !== $tab ) {
			return;
		}
		$changed  = (array) $changed;
		$settings = $this->container()->get( SsoSettings::class );
		$stored   = $settings->all();
		$log      = $this->container()->get( SsoLog::class );

		if ( in_array( 'emergency_admin_id', $changed, true ) ) {
			$before                     = $settings->emergency_admin_id();
			$auth                       = get_option( 'eorb_settings_auth', array() );
			$auth                       = is_array( $auth ) ? $auth : array();
			$auth['emergency_admin_id'] = (int) ( $stored['emergency_admin_id'] ?? 0 );
			update_option( 'eorb_settings_auth', $auth );
			unset( $stored['emergency_admin_id'] );
			update_option( SsoSettings::OPTION, $stored );
			$log->log(
				'sso.emergency_admin_changed',
				(int) $auth['emergency_admin_id'],
				array(),
				array(
					'actor_id' => (int) $user_id,
					'before'   => $before,
					'after'    => (int) $auth['emergency_admin_id'],
				)
			);
		}

		if ( in_array( 'network_mode', $changed, true ) && is_multisite() ) {
			NetworkEvents::mode_changed( get_current_blog_id(), $settings->network_mode(), (int) $user_id );
		}

		if ( in_array( 'require_sso', $changed, true ) ) {
			$on = true === ( $stored['require_sso'] ?? false );
			if ( $on ) {
				if ( ! in_array( 'allow_app_passwords', $changed, true ) ) {
					$settings->update( array( 'allow_app_passwords' => false ) );
				}
				$this->end_password_sessions( (int) $user_id );
			}
			$log->log(
				'sso.require_changed',
				0,
				array(),
				array(
					'actor_id' => (int) $user_id,
					'before'   => ! $on,
					'after'    => $on,
				)
			);
		}
	}

	/**
	 * End every session that didn't start through SSO, except the current one.
	 *
	 * @param int $keep_user_id The admin switching it on.
	 */
	private function end_password_sessions( int $keep_user_id ): void {
		$current = wp_get_session_token();
		foreach ( get_users( array( 'fields' => 'ID' ) ) as $id ) {
			$id       = (int) $id;
			$sessions = get_user_meta( $id, 'session_tokens', true );
			if ( ! is_array( $sessions ) || array() === $sessions ) {
				continue;
			}
			$kept = array();
			foreach ( $sessions as $verifier => $session ) {
				$is_sso  = is_array( $session ) && isset( $session['eorb_sso'] ) && empty( $session['eorb_sso']['emergency'] );
				$is_mine = $id === $keep_user_id && '' !== $current && hash_equals( (string) $verifier, hash( 'sha256', $current ) );
				if ( $is_sso || $is_mine ) {
					$kept[ $verifier ] = $session;
				}
			}
			if ( count( $kept ) !== count( $sessions ) ) {
				update_user_meta( $id, 'session_tokens', $kept );
			}
		}
	}

	/**
	 * Uninstall with "delete data": drop the tables and options.
	 */
	public function uninstall(): void {
		$this->container()->get( SsoSchema::class )->drop();
		delete_option( SsoSettings::OPTION );
	}

	/**
	 * The container.
	 */
	private function container(): Container {
		if ( null === $this->container ) {
			$this->container = \EditorialOrbit\Plugin::instance()->container();
		}

		return $this->container;
	}
}
