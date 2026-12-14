<?php
/**
 * Agent access (module `agents`, off by default, depends on Plan and Workflows): WordPress
 * abilities, the MCP server, agent sign-in, permissions, logging, limits and the kill switch
 * (R54b, ADR-018, M5-T29…T41).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Settings\SettingsRegistry;
use EditorialOrbit\Modules\Agents\Abilities\AbilityRegistry;
use EditorialOrbit\Modules\Agents\Abilities\AddCommentAbility;
use EditorialOrbit\Modules\Agents\Abilities\ApproveTaskAbility;
use EditorialOrbit\Modules\Agents\Abilities\CreateTaskAbility;
use EditorialOrbit\Modules\Agents\Abilities\DraftContentAbility;
use EditorialOrbit\Modules\Agents\Abilities\GetReportAbility;
use EditorialOrbit\Modules\Agents\Abilities\GetTaskAbility;
use EditorialOrbit\Modules\Agents\Abilities\ListTasksAbility;
use EditorialOrbit\Modules\Agents\Abilities\PublishTaskAbility;
use EditorialOrbit\Modules\Agents\Abilities\RestBridge;
use EditorialOrbit\Modules\Agents\Abilities\RunChecksAbility;
use EditorialOrbit\Modules\Agents\Abilities\SubmitForReviewAbility;
use EditorialOrbit\Modules\Agents\Abilities\WpAbilitiesBridge;
use EditorialOrbit\Modules\Agents\Admin\ProfileAgents;
use EditorialOrbit\Modules\Agents\Auth\AgentAuthenticator;
use EditorialOrbit\Modules\Agents\Jobs\AgentJobs;
use EditorialOrbit\Modules\Agents\Mcp\MarkdownConverter;
use EditorialOrbit\Modules\Agents\Mcp\McpServer;
use EditorialOrbit\Modules\Agents\OAuth\AuthorizationServer;
use EditorialOrbit\Modules\Agents\OAuth\ClientRepository;
use EditorialOrbit\Modules\Agents\OAuth\ConsentScreen;
use EditorialOrbit\Modules\Agents\OAuth\Metadata;
use EditorialOrbit\Modules\Agents\OAuth\TokenRepository;
use EditorialOrbit\Modules\Agents\Permissions\AgentPermissions;
use EditorialOrbit\Modules\Agents\Rest\AgentsController;
use EditorialOrbit\Modules\Agents\Rest\OAuthController;
use EditorialOrbit\Modules\Agents\Schema\AgentsSchema;
use EditorialOrbit\Modules\Workflows\Editor\HtmlToDoc;
use EditorialOrbit\Modules\Workflows\Editor\VersionRepository;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Loaded by the module loader while `agents` is on. Off: no route, ability, consent page or
 * screen exists; connections, the call log and settings are kept (EO-CORE-002, AGT rule 9).
 */
final class AgentsServiceProvider implements ServiceProvider {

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

		$container->singleton( AgentsSchema::class, static fn(): AgentsSchema => new AgentsSchema() );
		$container->singleton( AgentsSettings::class, static fn(): AgentsSettings => new AgentsSettings() );
		$container->singleton( AgentContext::class, static fn(): AgentContext => new AgentContext() );
		$container->singleton( ClientRepository::class, static fn(): ClientRepository => new ClientRepository() );
		$container->singleton( TokenRepository::class, static fn(): TokenRepository => new TokenRepository() );
		$container->singleton( CallLog::class, static fn(): CallLog => new CallLog() );
		$container->singleton( RateLimiter::class, static fn( Container $c ): RateLimiter => new RateLimiter( $c->get( AgentsSettings::class ) ) );
		$container->singleton( AgentPermissions::class, static fn( Container $c ): AgentPermissions => new AgentPermissions( $c->get( AgentsSettings::class ) ) );
		$container->singleton( RestBridge::class, static fn(): RestBridge => new RestBridge() );
		$container->singleton( MarkdownConverter::class, static fn( Container $c ): MarkdownConverter => new MarkdownConverter( $c->has( HtmlToDoc::class ) ? $c->get( HtmlToDoc::class ) : new HtmlToDoc() ) );
		$container->singleton(
			AbilityRegistry::class,
			static fn( Container $c ): AbilityRegistry => new AbilityRegistry(
				static fn(): array => self::abilities( $c ),
				$c->get( AgentPermissions::class ),
				$c->get( RateLimiter::class ),
				$c->get( CallLog::class ),
				$c->get( AgentContext::class ),
				$c->get( ClientRepository::class ),
				$opt( $c, ActivityLogger::class ),
				$opt( $c, Notifier::class )
			)
		);
		$container->singleton( WpAbilitiesBridge::class, static fn( Container $c ): WpAbilitiesBridge => new WpAbilitiesBridge( $c->get( AbilityRegistry::class ), $c->get( AgentsSettings::class ) ) );
		$container->singleton(
			AgentAuthenticator::class,
			static fn( Container $c ): AgentAuthenticator => new AgentAuthenticator(
				$c->get( AgentsSettings::class ),
				$c->get( ClientRepository::class ),
				$c->get( TokenRepository::class ),
				$c->get( AgentContext::class ),
				$c->get( RateLimiter::class )
			)
		);
		$container->singleton(
			McpServer::class,
			static fn( Container $c ): McpServer => new McpServer(
				$c->get( AbilityRegistry::class ),
				$c->get( AgentAuthenticator::class ),
				$c->get( AgentContext::class ),
				$c->get( AgentsSettings::class ),
				$c->get( CallLog::class )
			)
		);
		$container->singleton( Metadata::class, static fn( Container $c ): Metadata => new Metadata( $c->get( AgentsSettings::class ) ) );
		$container->singleton(
			AuthorizationServer::class,
			static fn( Container $c ): AuthorizationServer => new AuthorizationServer(
				$c->get( ClientRepository::class ),
				$c->get( TokenRepository::class ),
				$c->get( AgentsSettings::class ),
				$opt( $c, ActivityLogger::class ),
				$opt( $c, Notifier::class )
			)
		);
		$container->singleton( ConsentScreen::class, static fn( Container $c ): ConsentScreen => new ConsentScreen( $c->get( AuthorizationServer::class ), $c->get( AgentsSettings::class ) ) );
		$container->singleton(
			AgentsController::class,
			static fn( Container $c ): AgentsController => new AgentsController(
				$c->get( ClientRepository::class ),
				$c->get( TokenRepository::class ),
				$c->get( CallLog::class ),
				$c->get( AbilityRegistry::class ),
				$c->get( AgentsSettings::class ),
				$opt( $c, ActivityLogger::class ),
				$opt( $c, Notifier::class )
			)
		);
		$container->singleton( OAuthController::class, static fn( Container $c ): OAuthController => new OAuthController( $c->get( AuthorizationServer::class ), $c->get( AgentsSettings::class ), $c->get( RateLimiter::class ) ) );
		$container->singleton( SettingsWatcher::class, static fn( Container $c ): SettingsWatcher => new SettingsWatcher( $c->get( AgentsSettings::class ), $opt( $c, ActivityLogger::class ), $opt( $c, Notifier::class ) ) );
		$container->singleton( AgentJobs::class, static fn( Container $c ): AgentJobs => new AgentJobs( $c->get( CallLog::class ), $c->get( TokenRepository::class ), $c->get( ClientRepository::class ) ) );
		$container->singleton( ProfileAgents::class, static fn( Container $c ): ProfileAgents => new ProfileAgents( $c->get( ClientRepository::class ), static fn(): AgentsController => $c->get( AgentsController::class ) ) );
	}

	/**
	 * The ten built-in abilities, in tool-list order.
	 *
	 * @param Container $c Container.
	 * @return array<string, \EditorialOrbit\Modules\Agents\Abilities\Ability>
	 */
	private static function abilities( Container $c ): array {
		$rest      = $c->get( RestBridge::class );
		$checks    = new RunChecksAbility( $rest );
		$context   = $c->get( AgentContext::class );
		$connected = static function () use ( $c ): bool {
			$class = 'EditorialOrbit\\Modules\\Analytics\\AnalyticsSettings';

			return $c->has( $class ) && (bool) $c->get( $class )->is_configured();
		};
		$list      = array(
			new ListTasksAbility( $rest ),
			new GetTaskAbility( $rest, $checks ),
			new CreateTaskAbility( $rest ),
			new DraftContentAbility(
				$rest,
				$c->get( MarkdownConverter::class ),
				static fn(): ?VersionRepository => $c->has( VersionRepository::class ) ? $c->get( VersionRepository::class ) : null,
				static fn(): string => $context->agent_name(),
				static fn(): ?int => $context->client()?->id
			),
			new AddCommentAbility( $rest ),
			new SubmitForReviewAbility( $rest ),
			$checks,
			new GetReportAbility( $rest, $connected ),
			new ApproveTaskAbility( $rest ),
			new PublishTaskAbility( $rest ),
		);
		$out       = array();
		foreach ( $list as $ability ) {
			$out[ $ability->name() ] = $ability;
		}

		return $out;
	}

	/**
	 * Hooks only: services and the database are resolved inside the callbacks.
	 */
	public function boot(): void {
		$c = $this->container();

		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'admin_init', array( $this, 'maybe_install' ) );
		add_action( 'admin_init', array( $this, 'consent' ), 1 );
		add_action( 'admin_menu', array( $this, 'consent_page' ) );
		add_action( 'parse_request', array( $this, 'well_known' ), 0 );
		add_filter( 'rest_post_dispatch', array( $this, 'post_dispatch' ), 20, 3 );
		add_filter( 'rest_pre_serve_request', array( $this, 'pre_serve' ), 10, 1 );
		add_action( AgentJobs::CALLS_PRUNE, array( $this, 'job_prune_calls' ) );
		add_action( AgentJobs::TOKENS_PRUNE, array( $this, 'job_prune_tokens' ) );
		add_action( 'eorb_uninstall', array( $this, 'uninstall' ) );

		// Every hook goes through this provider, so booting twice never adds a hook twice.
		add_filter( 'eorb_detect_source', array( $this, 'detect_source' ) );
		add_filter( 'eorb_activity_entry', array( $this, 'activity_entry' ), 5 );
		add_filter( 'eorb_agent_name', array( $this, 'agent_name' ) );
		add_action( 'application_password_did_authenticate', array( $this, 'app_password_used' ), 10, 2 );
		add_filter( 'rest_authentication_errors', array( $this, 'agent_passwords_on_mcp' ), 99 );
		add_filter( 'rest_dispatch_request', array( $this, 'check_settings_save' ), 5, 3 );
		add_action( 'update_option_' . AgentsSettings::OPTION, array( $this, 'settings_changed' ), 10, 2 );
		add_action( 'add_option_' . AgentsSettings::OPTION, array( $this, 'settings_added' ), 10, 2 );
		add_action( 'show_user_profile', array( $this, 'profile_section' ), 30 );
		add_action( 'edit_user_profile', array( $this, 'profile_section' ), 30 );
		add_action( 'admin_post_' . ProfileAgents::ACTION, array( $this, 'profile_disconnect' ) );
		if ( WpAbilitiesBridge::available() ) {
			add_action( 'wp_abilities_api_categories_init', array( $this, 'abilities_category' ) );
			add_action( 'wp_abilities_api_init', array( $this, 'abilities_register' ) );
		}

		if ( $c->has( SettingsRegistry::class ) ) {
			$c->get( SettingsRegistry::class )->add_schema( new AgentsTab() );
		}
	}

	/**
	 * `eorb_detect_source`.
	 *
	 * @param mixed $source Source.
	 * @return mixed
	 */
	public function detect_source( $source ) {
		return $this->container()->get( AgentContext::class )->detect_source( $source );
	}

	/**
	 * `eorb_activity_entry`.
	 *
	 * @param mixed $entry Entry.
	 * @return mixed
	 */
	public function activity_entry( $entry ) {
		return $this->container()->get( AgentContext::class )->activity_entry( $entry );
	}

	/**
	 * `eorb_agent_name`: the acting agent's name.
	 *
	 * @param mixed $name Name.
	 * @return mixed
	 */
	public function agent_name( $name ) {
		$context = $this->container()->get( AgentContext::class );

		return $context->is_acting() ? $context->agent_name() : $name;
	}

	/**
	 * `application_password_did_authenticate`.
	 *
	 * @param mixed $user User.
	 * @param mixed $item Application password.
	 */
	public function app_password_used( $user, $item ): void {
		$this->container()->get( AgentAuthenticator::class )->remember_app_password( $user, $item );
	}

	/**
	 * `rest_authentication_errors`.
	 *
	 * @param mixed $errors Errors.
	 * @return mixed
	 */
	public function agent_passwords_on_mcp( $errors ) {
		return $this->container()->get( AgentAuthenticator::class )->keep_agent_passwords_on_mcp( $errors );
	}

	/**
	 * `rest_dispatch_request`: Agents settings checks.
	 *
	 * @param mixed $result  Result.
	 * @param mixed $request Request.
	 * @param mixed $route   Route.
	 * @return mixed
	 */
	public function check_settings_save( $result, $request, $route ) {
		return $this->container()->get( SettingsWatcher::class )->check_save( $result, $request, $route );
	}

	/**
	 * `update_option_eorb_settings_agents`.
	 *
	 * @param mixed $before Before.
	 * @param mixed $after  After.
	 */
	public function settings_changed( $before, $after ): void {
		$this->container()->get( SettingsWatcher::class )->changed( $before, $after );
	}

	/**
	 * `add_option_eorb_settings_agents`.
	 *
	 * @param mixed $option Option.
	 * @param mixed $value  Value.
	 */
	public function settings_added( $option, $value ): void {
		$this->container()->get( SettingsWatcher::class )->added( $option, $value );
	}

	/**
	 * Profile › EditorialOrbit agents.
	 *
	 * @param mixed $user Profile user.
	 */
	public function profile_section( $user ): void {
		$this->container()->get( ProfileAgents::class )->render( $user );
	}

	/**
	 * `admin_post_eorb_agent_disconnect`.
	 */
	public function profile_disconnect(): void {
		$this->container()->get( ProfileAgents::class )->disconnect();
	}

	/**
	 * `wp_abilities_api_categories_init`.
	 */
	public function abilities_category(): void {
		$this->container()->get( WpAbilitiesBridge::class )->register_category();
	}

	/**
	 * `wp_abilities_api_init`.
	 */
	public function abilities_register(): void {
		$this->container()->get( WpAbilitiesBridge::class )->register_abilities();
	}

	/**
	 * Tables and the daily jobs.
	 */
	public function activate(): void {
		$this->container()->get( AgentsSchema::class )->install();
		$this->schedule();
	}

	/**
	 * Nothing to undo: the module switcher cancels the recurring jobs.
	 */
	public function deactivate(): void {
	}

	/**
	 * `rest_api_init`.
	 */
	public function register_routes(): void {
		$c = $this->container();
		$c->get( McpServer::class )->register_routes();
		$c->get( AgentsController::class )->register_routes();
		$c->get( OAuthController::class )->register_routes();
	}

	/**
	 * `admin_init`: create the tables when needed and keep the jobs scheduled.
	 */
	public function maybe_install(): void {
		$schema = $this->container()->get( AgentsSchema::class );
		try {
			if ( ! $schema->is_current() ) {
				$schema->install();
			}
		} catch ( Throwable $error ) {
			unset( $error ); // Site Health reports missing tables.
			return;
		}
		$this->schedule();
	}

	/**
	 * `admin_init` p1: the consent page (SCR-AGT-02).
	 */
	public function consent(): void {
		$this->container()->get( ConsentScreen::class )->maybe_handle();
	}

	/**
	 * `admin_menu`: register the consent page (hidden; any signed-in person may open it, the page
	 * itself decides), so wp-admin lets the request reach `admin_init`.
	 */
	public function consent_page(): void {
		add_submenu_page( 'options.php', __( 'Connect an agent', 'editorialorbit' ), '', 'read', ConsentScreen::PAGE, '__return_null' );
	}

	/**
	 * `parse_request`: the OAuth discovery documents.
	 *
	 * @param mixed $wp Request.
	 */
	public function well_known( $wp ): void {
		if ( $wp instanceof \WP ) {
			$this->container()->get( Metadata::class )->serve( $wp );
		}
	}

	/**
	 * `rest_post_dispatch`.
	 *
	 * @param mixed $response Response.
	 * @param mixed $server   Server.
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public function post_dispatch( $response, $server, $request ) {
		return $this->container()->get( McpServer::class )->post_dispatch( $response, $server, $request );
	}

	/**
	 * `rest_pre_serve_request`.
	 *
	 * @param mixed $served Served.
	 * @return mixed
	 */
	public function pre_serve( $served ) {
		return $this->container()->get( McpServer::class )->pre_serve( $served );
	}

	/**
	 * `eorb_agent_calls_prune`.
	 */
	public function job_prune_calls(): void {
		$this->container()->get( AgentJobs::class )->prune_calls();
	}

	/**
	 * `eorb_agent_tokens_prune`.
	 */
	public function job_prune_tokens(): void {
		$this->container()->get( AgentJobs::class )->prune_tokens();
	}

	/**
	 * `eorb_uninstall` ("Delete all data").
	 */
	public function uninstall(): void {
		( new AgentsSchema() )->drop();
		delete_option( AgentsSettings::OPTION );
	}

	/**
	 * The daily jobs.
	 */
	private function schedule(): void {
		if ( $this->container()->has( JobScheduler::class ) ) {
			$jobs = $this->container()->get( JobScheduler::class );
			$jobs->schedule_daily( AgentJobs::CALLS_PRUNE, '03:30', AgentJobs::MODULE );
			$jobs->schedule_daily( AgentJobs::TOKENS_PRUNE, '03:40', AgentJobs::MODULE );
		}
	}

	/**
	 * The container.
	 */
	private function container(): Container {
		$container = $this->container ?? \EditorialOrbit\Plugin::instance()->container();
		// Hooks can outlive a container that was rebuilt without the module (tests): bind again.
		if ( ! $container->has( McpServer::class ) ) {
			$this->register( $container );
		}
		$this->container = $container;

		return $container;
	}
}
