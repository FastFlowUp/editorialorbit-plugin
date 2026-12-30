<?php
/**
 * The shared end of every SSO sign-in: identity, groups, session, redirect, or a test result.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Login;

use EditorialOrbit\Core\Admin\StandalonePage;
use EditorialOrbit\Core\Auth\AuthEvents;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Modules\Sso\Connections\Connection;
use EditorialOrbit\Modules\Sso\Connections\ConnectionRepository;
use EditorialOrbit\Modules\Sso\Connections\Presets;
use EditorialOrbit\Modules\Sso\Identity\Attributes;
use EditorialOrbit\Modules\Sso\Identity\EffectiveGroups;
use EditorialOrbit\Modules\Sso\Identity\GroupMapper;
use EditorialOrbit\Modules\Sso\Identity\IdentityLinkRepository;
use EditorialOrbit\Modules\Sso\Identity\IdentityResolver;
use EditorialOrbit\Modules\Sso\SsoSettings;
use EditorialOrbit\Modules\Sso\Support\SsoLog;
use EditorialOrbit\Modules\Sso\Test\TestResultStore;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * The SAML and OIDC login controllers validate the provider's answer and hand over parsed
 * Attributes (or a failure reason) here. Nothing below ever sees a raw assertion or token.
 *
 * Test sign-in (RelayState `t`): the same checks run, the resolver and group mapper run as a
 * dry run, the result is stored for the admin who started it, and no cookie is set.
 *
 * @phpstan-type Check array{key: string, ok: bool, label: string, detail: string, fix: string}
 */
class SignInFinisher {

	/**
	 * Failed sign-ins for one person in this window before admins hear about it.
	 */
	public const FAILURE_LIMIT  = 10;
	public const FAILURE_WINDOW = 15 * MINUTE_IN_SECONDS;

	/**
	 * Collaborators.
	 *
	 * @var array{resolver: IdentityResolver, mapper: GroupMapper, groups: EffectiveGroups, links: IdentityLinkRepository, session: SessionPolicy, tests: TestResultStore, log: SsoLog, responder: Responder, teams: TeamRepository, notifier: Notifier|null}
	 */
	private array $deps;

	/**
	 * Build.
	 *
	 * @param IdentityResolver       $resolver  Identity.
	 * @param GroupMapper            $mapper    Groups.
	 * @param EffectiveGroups        $groups    Effective groups.
	 * @param IdentityLinkRepository $links     Links.
	 * @param SessionPolicy          $session   Sessions.
	 * @param TestResultStore        $tests     Test results.
	 * @param SsoLog                 $log       Log.
	 * @param Responder              $responder Responder.
	 * @param TeamRepository         $teams     Teams.
	 * @param Notifier|null          $notifier  Notifications.
	 */
	public function __construct( IdentityResolver $resolver, GroupMapper $mapper, EffectiveGroups $groups, IdentityLinkRepository $links, SessionPolicy $session, TestResultStore $tests, SsoLog $log, Responder $responder, TeamRepository $teams, ?Notifier $notifier ) {
		$this->deps = array(
			'resolver'  => $resolver,
			'mapper'    => $mapper,
			'groups'    => $groups,
			'links'     => $links,
			'session'   => $session,
			'tests'     => $tests,
			'log'       => $log,
			'responder' => $responder,
			'teams'     => $teams,
			'notifier'  => $notifier,
		);
	}

	/**
	 * The responder (controllers use it for provider redirects).
	 */
	public function responder(): Responder {
		return $this->deps['responder'];
	}

	/**
	 * Swap the responder (tests).
	 *
	 * @param Responder $responder Responder.
	 */
	public function set_responder( Responder $responder ): void {
		$this->deps['responder'] = $responder;
	}

	/**
	 * Address that starts sign-in with a connection.
	 *
	 * @param Connection $connection  Connection.
	 * @param string     $redirect_to Where to land afterwards.
	 * @param bool       $passive     Sign in only when the provider can without a prompt (EO-SSO-018).
	 */
	public static function start_url( Connection $connection, string $redirect_to = '', bool $passive = false ): string {
		$args = array(
			'action'     => 'eorb_sso',
			'connection' => $connection->slug(),
		);
		if ( '' !== $redirect_to ) {
			$args['redirect_to'] = rawurlencode( $redirect_to );
		}
		if ( $passive ) {
			$args['eorb_passive'] = '1';
		}

		return add_query_arg( $args, wp_login_url() );
	}

	/**
	 * Where a person lands: `redirect_to` when it's on this site, else the landing page.
	 *
	 * @param string       $requested Requested address.
	 * @param WP_User|null $user      User.
	 */
	public static function landing( string $requested, ?WP_User $user ): string {
		$fallback = admin_url();
		$safe     = '' !== $requested ? wp_validate_redirect( $requested, '' ) : '';
		/** This filter is documented in wp-login.php. */
		$target = apply_filters( 'login_redirect', '' !== $safe ? $safe : $fallback, $safe, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.

		return wp_validate_redirect( is_string( $target ) ? $target : '', $fallback );
	}

	/**
	 * Finish a validated sign-in. Never returns: redirects (or sends the test page).
	 *
	 * @param Connection           $connection Connection.
	 * @param Attributes           $attributes Attributes from the signed answer.
	 * @param array<string, mixed> $relay   Opened RelayState / state record (`r`, `t`).
	 * @param array<int, Check>    $checks     Protocol checks (test sign-in).
	 */
	public function complete( Connection $connection, Attributes $attributes, array $relay, array $checks = array() ): void {
		/**
		 * Filters the attributes before linking (for example lower-case emails).
		 *
		 * @param Attributes $attributes Attributes.
		 * @param Connection $connection Connection.
		 */
		/**
		 * Filtered attributes, checked below.
		 *
		 * @var mixed $filtered
		 */
		$filtered   = apply_filters( 'eorb_sso_attributes', $attributes, $connection );
		$attributes = $filtered instanceof Attributes ? $filtered : $attributes;

		if ( isset( $relay['t'] ) && is_string( $relay['t'] ) && '' !== $relay['t'] ) {
			$this->finish_test( $connection, $relay['t'], $checks, $attributes );
			return;
		}

		$decision = $this->deps['resolver']->decide( $connection, $attributes );
		if ( 'existing' === $decision['action'] && self::is_turned_off( $decision['user_id'] ) ) {
			$this->fail( $connection, 'account_turned_off', $relay, array(), $attributes );
			return;
		}
		if ( 'refuse' === $decision['action'] ) {
			$this->fail( $connection, $decision['reason'], $relay, array(), $attributes );
			return;
		}

		$groups  = $this->deps['groups']->for_user( $connection, $decision['user_id'], $attributes );
		$preview = $this->deps['mapper']->map( $connection, $groups );
		$applied = $this->deps['resolver']->apply( $connection, $attributes, $preview['role'] );
		if ( 'refuse' === $applied['action'] ) {
			$this->fail( $connection, $applied['reason'], $relay, array(), $attributes );
			return;
		}
		$user_id = $applied['user_id'];
		$user    = get_userdata( $user_id );
		if ( false === $user ) {
			$this->fail( $connection, 'no_account', $relay, array(), $attributes );
			return;
		}

		/**
		 * Extra checks before an SSO sign-in (return a WP_Error to refuse).
		 *
		 * @param bool|WP_Error $allow      Whether to allow.
		 * @param WP_User       $user       User.
		 * @param Connection    $connection Connection.
		 */
		$allow = apply_filters( 'eorb_sso_allow_login', true, $user, $connection );
		if ( true !== $allow ) {
			$this->fail( $connection, $allow instanceof WP_Error && in_array( $allow->get_error_code(), LoginErrors::REASONS, true ) ? (string) $allow->get_error_code() : 'no_account', $relay, array(), $attributes );
			return;
		}

		$groups = $this->deps['groups']->for_user( $connection, $user_id, $attributes );
		$this->deps['mapper']->apply( $connection, $user_id, $groups, 'create' === $applied['action'] );

		$this->deps['links']->update( $applied['link_id'], array( 'last_login_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		$repo = new ConnectionRepository( 'network' === $connection->scope() );
		$repo->update( $connection->id(), array( 'last_login_at' => gmdate( 'Y-m-d H:i:s' ) ) );

		$this->sign_in( $connection, $user, $attributes );

		$this->deps['log']->log(
			'sso.login',
			$user_id,
			array(
				'connection' => $connection->slug(),
				'protocol'   => $connection->protocol(),
			),
			array( 'actor_id' => $user_id )
		);

		/**
		 * Fires after a successful SSO sign-in.
		 *
		 * @param WP_User    $user       User.
		 * @param Connection $connection Connection.
		 */
		do_action( 'eorb_sso_login', $user, $connection );

		$this->deps['responder']->redirect( self::landing( (string) ( $relay['r'] ?? '' ), $this->user_or_null( $user_id ) ) );
	}

	/**
	 * A failed sign-in. Never returns: back to the login page with a reference (or the test page).
	 *
	 * @param Connection|null      $connection Connection, when known.
	 * @param string               $reason     Reason code (LoginErrors::REASONS).
	 * @param array<string, mixed> $relay      Opened RelayState, when trusted.
	 * @param array<int, Check>    $checks     Protocol checks (test sign-in).
	 * @param Attributes|null      $attributes What was read, when anything.
	 */
	public function fail( ?Connection $connection, string $reason, array $relay = array(), array $checks = array(), ?Attributes $attributes = null ): void {
		$reason = in_array( $reason, LoginErrors::REASONS, true ) ? $reason : 'idp_error';

		if ( null !== $connection && isset( $relay['t'] ) && is_string( $relay['t'] ) && '' !== $relay['t'] ) {
			$checks[] = self::check( 'outcome', false, __( 'Sign-in accepted', 'editorialorbit' ), LoginErrors::message( $reason ), '' );
			$this->finish_test( $connection, $relay['t'], $checks, $attributes, $reason );
			return;
		}

		$person = null !== $attributes ? ( '' !== $attributes->email ? $attributes->email : $attributes->external_id ) : '';
		$ref    = $this->deps['log']->log(
			'sso.login_failed',
			null === $connection ? 0 : $connection->id(),
			array(
				'connection' => null === $connection ? '' : $connection->slug(),
				'reason'     => $reason,
				'person'     => $person,
			),
			array(
				'actor_id'    => 0,
				'actor_label' => SsoLog::ACTOR_PROVIDER,
			)
		);
		$this->count_failure( $person, $reason );

		$this->deps['responder']->redirect( LoginErrors::login_url( $reason, $ref ) );
	}

	/**
	 * A passive start (EO-SSO-018) the provider couldn't finish without a prompt. Not a failed
	 * sign-in: nothing is logged or counted, and the person sees this site's normal login
	 * screen (with `redirect_to` kept), where the usual rules apply. Never returns.
	 *
	 * @param array<string, mixed> $relay Opened RelayState / state record.
	 */
	public function passive_fallback( array $relay ): void {
		$target = is_string( $relay['r'] ?? null ) ? wp_validate_redirect( $relay['r'], '' ) : '';

		$this->deps['responder']->redirect( wp_login_url( $target ) );
	}

	/**
	 * Whether a user's access is turned off (EO-SSO-013).
	 *
	 * @param int $user_id User.
	 */
	public static function is_turned_off( int $user_id ): bool {
		$meta = get_user_meta( $user_id, 'eorb_sso_deactivated', true );

		return is_array( $meta ) && array() !== $meta;
	}

	/**
	 * A check line for the test report.
	 *
	 * @param string $key    Key.
	 * @param bool   $ok     Passed.
	 * @param string $label  What was checked.
	 * @param string $detail What was found.
	 * @param string $fix    How to fix it.
	 * @return Check
	 */
	public static function check( string $key, bool $ok, string $label, string $detail = '', string $fix = '' ): array {
		return array(
			'key'    => $key,
			'ok'     => $ok,
			'label'  => $label,
			'detail' => $detail,
			'fix'    => $ok ? '' : $fix,
		);
	}

	/**
	 * A user or null.
	 *
	 * @param int $user_id User.
	 */
	private function user_or_null( int $user_id ): ?WP_User {
		$user = get_userdata( $user_id );

		return false === $user ? null : $user;
	}

	/**
	 * Set the auth cookie for an SSO session.
	 *
	 * @param Connection $connection Connection.
	 * @param WP_User    $user       User.
	 * @param Attributes $attributes Attributes.
	 */
	private function sign_in( Connection $connection, WP_User $user, Attributes $attributes ): void {
		$this->deps['session']->begin(
			array_merge(
				array(
					'connection_id' => $connection->id(),
					'scope'         => $connection->scope(),
					'emergency'     => false,
				),
				$attributes->session
			)
		);
		wp_set_auth_cookie( $user->ID, false, is_ssl() );
		$this->deps['session']->end_pending();
		wp_set_current_user( $user->ID );
		$container = \EditorialOrbit\Plugin::instance()->container();
		if ( $container->has( AuthEvents::class ) ) {
			$container->get( AuthEvents::class )->use_method( 'sso' );
		}
		/** This action is documented in wp-includes/user.php. */
		do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
	}

	/**
	 * Store a test result and show "Test finished".
	 *
	 * @param Connection        $connection Connection.
	 * @param string            $test_id    Test ID.
	 * @param array<int, Check> $checks     Protocol checks.
	 * @param Attributes|null   $attributes Attributes.
	 * @param string            $reason     Failure reason, or ''.
	 */
	private function finish_test( Connection $connection, string $test_id, array $checks, ?Attributes $attributes, string $reason = '' ): void {
		$record = $this->deps['tests']->raw( $test_id );
		if ( null === $record || (int) $record['connection_id'] !== $connection->id() ) {
			$this->deps['responder']->send( $this->test_page( false ) );
		}

		$preset = Presets::get( $connection->preset() ) ?? array();
		$would  = null;
		if ( null !== $attributes ) {
			$checks[]  = self::check(
				'email',
				'' !== $attributes->email,
				__( 'Email address received', 'editorialorbit' ),
				$attributes->email,
				__( 'Send the person\'s email address in the attribute named in Advanced.', 'editorialorbit' )
			);
			$groups_ok = $attributes->groups_received && ! $attributes->groups_overage;
			$detail    = $attributes->groups_overage
				? __( 'Entra left out this person\'s groups. In Entra, send only the groups assigned to the app.', 'editorialorbit' )
				: implode( ', ', $attributes->groups );
			$checks[]  = self::check( 'groups', $groups_ok || array() === $connection->group_rules(), __( 'Groups received', 'editorialorbit' ), $detail, (string) ( $preset['groups_fix'] ?? '' ) );
			$would     = $this->would( $connection, $attributes );
		}

		$passed = '' === $reason && array() === array_filter( $checks, static fn( array $c ): bool => ! $c['ok'] );
		$this->deps['tests']->finish(
			$test_id,
			array(
				'passed'     => $passed,
				'reason'     => $reason,
				'checks'     => $checks,
				'attributes' => null === $attributes ? array() : SsoLog::redact( $attributes->raw ),
				'would'      => $would,
			)
		);

		$repo = new ConnectionRepository( 'network' === $connection->scope() );
		$data = array(
			'last_test_at'     => gmdate( 'Y-m-d H:i:s' ),
			'last_test_result' => $passed ? 'passed' : 'failed',
		);
		if ( $passed && 'draft' === $connection->status() ) {
			$data['status'] = 'tested';
		}
		$repo->update( $connection->id(), $data );
		$this->deps['log']->log(
			'sso.test_run',
			$connection->id(),
			array(
				'connection' => $connection->slug(),
				'result'     => $passed ? 'passed' : 'failed',
				'reason'     => $reason,
			),
			array( 'actor_id' => (int) $record['owner'] )
		);

		$this->deps['responder']->send( $this->test_page( true ) );
	}

	/**
	 * "What would happen" for a test sign-in (dry run: nothing is written).
	 *
	 * @param Connection $connection Connection.
	 * @param Attributes $attributes Attributes.
	 * @return array<string, mixed>
	 */
	private function would( Connection $connection, Attributes $attributes ): array {
		$decision = $this->deps['resolver']->decide( $connection, $attributes );
		$groups   = $this->deps['groups']->for_user( $connection, $decision['user_id'], $attributes );
		$user     = $decision['user_id'] > 0 ? get_userdata( $decision['user_id'] ) : false;
		$map      = $this->deps['mapper']->map( $connection, $groups, false === $user ? null : $user );
		$teams    = array();
		foreach ( $map['team_ids'] as $team_id ) {
			$team = $this->deps['teams']->find( $team_id );
			if ( null !== $team ) {
				$teams[] = $team->name;
			}
		}
		$roles = wp_roles()->get_names();

		return array(
			'action'     => 'existing' === $decision['action'] && self::is_turned_off( $decision['user_id'] ) ? 'refuse' : $decision['action'],
			'reason'     => 'existing' === $decision['action'] && self::is_turned_off( $decision['user_id'] ) ? 'account_turned_off' : $decision['reason'],
			'name'       => $attributes->name(),
			'user_login' => false === $user ? '' : $user->user_login,
			'role'       => $map['role'],
			'role_name'  => '' === $map['role'] ? '' : translate_user_role( (string) ( $roles[ $map['role'] ] ?? $map['role'] ) ),
			'teams'      => $teams,
			'emergency'  => false !== $user && ( new SsoSettings() )->is_emergency_admin( $user->ID ),
		);
	}

	/**
	 * The small page the test window shows.
	 *
	 * @param bool $known Whether the test was found.
	 */
	private function test_page( bool $known ): string {
		$text = $known
			? __( 'Test finished. You can close this window.', 'editorialorbit' )
			: __( 'This test has expired. Start it again from Settings › Single sign-on.', 'editorialorbit' );

		StandalonePage::inline_script( 'editorialorbit-sso-test', 'window.opener&&window.opener.postMessage({eorbSsoTest:"done"},window.location.origin);' );

		return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>' . esc_html__( 'Test sign-in', 'editorialorbit' ) . '</title></head><body style="font:16px/1.5 -apple-system,BlinkMacSystemFont,Segoe UI,sans-serif;padding:48px;text-align:center"><p>' . esc_html( $text ) . '</p>' . StandalonePage::scripts( 'editorialorbit-sso-test' ) . '</body></html>';
	}

	/**
	 * Count failures per person; one notification at the limit (EO-SSO-014).
	 *
	 * @param string $person Email or provider ID.
	 * @param string $reason Reason.
	 */
	private function count_failure( string $person, string $reason ): void {
		if ( '' === $person || null === $this->deps['notifier'] ) {
			return;
		}
		$key   = 'eorb_sso_fail_' . md5( $person );
		$count = (int) get_transient( $key ) + 1;
		set_transient( $key, $count, self::FAILURE_WINDOW );
		if ( self::FAILURE_LIMIT + 1 !== $count ) {
			return;
		}
		$notifier = $this->deps['notifier'];
		$notifier->notify(
			'sso_sign_in_failures',
			$notifier->users_with_capability( 'eorb_manage_sso' ),
			array(
				'actor_id'   => 0,
				'capability' => 'eorb_manage_sso',
				'link'       => 'admin.php?page=eorb-settings&tab=activity',
				'vars'       => array(
					'person'  => $person,
					'details' => LoginErrors::message( $reason ),
				),
			)
		);
	}
}
