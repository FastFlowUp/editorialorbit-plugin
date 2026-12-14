<?php
/**
 * Locks an account for one IP address, or an IP address for every sign-in action, after
 * repeated failures (auth.md §6, EO-AUTH-007).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Auth\Limits;

use Closure;
use EditorialOrbit\Core\Auth\AuthEvents;
use EditorialOrbit\Core\Auth\AuthSettings;
use EditorialOrbit\Core\Notifications\EmailLayout;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * - Account + IP: `lockout.attempts` failures (default 5) in 15 minutes lock that account for
 *   that IP address for `lockout.minutes` (default 15), doubling on each repeat within 24 hours,
 *   at most 1440 minutes. The account owner gets one email a day. The emergency admin is never
 *   account-locked.
 * - IP: 20 failures from one IP address (IPv6 by /64) in 15 minutes lock it for 60 minutes.
 * - A locked attempt is refused on `authenticate` priority 1, before any password check, with
 *   the same answer whether the password was right (no oracle). XML-RPC and REST Basic run the
 *   same filters.
 */
final class Lockout {

	/**
	 * Error code of a refused attempt.
	 */
	public const ERROR_CODE = 'eorb_locked_out';

	/**
	 * Transient prefix of every lock: `eorb_auth_lock_ua_{hash}` and `eorb_auth_lock_ip_{hash}`.
	 */
	public const LOCK_PREFIX = 'eorb_auth_lock_';

	/**
	 * Option listing recent locks for Settings › Sign-in › Locked right now (≤ 500).
	 */
	public const INDEX_OPTION = 'eorb_auth_lock_index';

	/**
	 * Most entries kept in the index.
	 */
	public const INDEX_MAX = 500;

	/**
	 * Window for counting failures, in seconds.
	 */
	public const WINDOW = 900;

	/**
	 * Length of an IP lock, in minutes.
	 */
	public const IP_LOCK_MINUTES = 60;

	/**
	 * Longest account lock, in minutes.
	 */
	public const MAX_MINUTES = 1440;

	/**
	 * Time within which a new lock counts as a repeat, in seconds.
	 */
	public const REPEAT_WINDOW = 86400;

	/**
	 * Core's password checks, removed while a locked attempt runs so no password is checked.
	 *
	 * @var list<string>
	 */
	private const PASSWORD_CHECKS = array( 'wp_authenticate_username_password', 'wp_authenticate_email_password', 'wp_authenticate_application_password' );

	/**
	 * Counters.
	 *
	 * @var RateLimiter
	 */
	private RateLimiter $limiter;

	/**
	 * Settings.
	 *
	 * @var AuthSettings
	 */
	private AuthSettings $settings;

	/**
	 * Activity log events.
	 *
	 * @var AuthEvents
	 */
	private AuthEvents $events;

	/**
	 * Returns the client address.
	 *
	 * @var Closure(): string
	 */
	private Closure $ip;

	/**
	 * The lock that refused (or was set by) the attempt in this request.
	 *
	 * @var array{key: string, scope: string, since: int, until: int}|null
	 */
	private ?array $current = null;

	/**
	 * Core password checks taken off for the attempt being refused, with their priorities.
	 *
	 * @var array<string, int>
	 */
	private array $removed = array();

	/**
	 * Build the lockout.
	 *
	 * @param RateLimiter  $limiter  Counters (and the clock).
	 * @param AuthSettings $settings Settings.
	 * @param AuthEvents   $events   Activity log events.
	 * @param Closure|null $ip       Returns the client address.
	 * @phpstan-param (Closure(): string)|null $ip
	 */
	public function __construct( RateLimiter $limiter, AuthSettings $settings, AuthEvents $events, ?Closure $ip = null ) {
		$this->limiter  = $limiter;
		$this->settings = $settings;
		$this->events   = $events;
		$this->ip       = $ip ?? static fn(): string => ClientIp::from_globals()->get();
	}

	/**
	 * `authenticate` priority 1: refuse at once when the IP address or account + IP is locked.
	 *
	 * @param mixed $user     Result so far.
	 * @param mixed $username What was typed.
	 * @param mixed $password Password typed.
	 * @return mixed
	 */
	public function check( $user, $username = '', $password = '' ) {
		$username = is_string( $username ) ? $username : '';
		$password = is_string( $password ) ? $password : '';

		// Core calls authenticate on every load of wp-login.php; an empty form isn't an attempt.
		if ( '' === $username && '' === $password ) {
			return $user;
		}

		$lock = $this->ip_lock() ?? $this->account_lock( $username );
		if ( null === $lock ) {
			return $user;
		}

		$this->current = $lock;
		$this->remove_password_checks();

		return $this->error( $lock );
	}

	/**
	 * `authenticate` last: a refused attempt stays refused, whatever ran in between.
	 *
	 * @param mixed $user Result so far.
	 * @return mixed
	 */
	public function enforce( $user ) {
		if ( array() !== $this->removed ) {
			foreach ( $this->removed as $callback => $priority ) {
				if ( is_callable( $callback ) ) {
					add_filter( 'authenticate', $callback, $priority, 3 );
				}
			}
			$this->removed = array();

			if ( null !== $this->current ) {
				return $this->error( $this->current );
			}
		}

		return $user;
	}

	/**
	 * `wp_login_failed`: count the failure and lock when a limit is reached.
	 *
	 * @param mixed $username What was typed.
	 * @param mixed $error    Why it failed.
	 */
	public function on_failed( $username, $error = null ): void {
		if ( $error instanceof WP_Error && in_array( $error->get_error_code(), array( self::ERROR_CODE, 'eorb_two_step_required' ), true ) ) {
			return;
		}

		$username = is_string( $username ) ? $username : '';
		$ip       = ( $this->ip )();
		$group    = ClientIp::group( $ip );
		$user     = AuthEvents::find_user( $username );

		if ( ! $this->is_emergency_admin( $user ) ) {
			$value = self::account_value( $username, $user ) . '|' . $group;
			$count = $this->limiter->hit( 'ua', $value, self::WINDOW );

			if ( $count >= $this->settings->lockout_attempts() ) {
				$this->limiter->clear( 'ua', $value );
				$this->lock_account( $value, $user, $ip );
			}
		}

		$ip_limit = $this->limiter->limit( 'login_ip' );
		$ip_count = $this->limiter->hit( 'ip', $group, $ip_limit['window'] );

		if ( $ip_count >= $ip_limit['limit'] ) {
			$this->limiter->clear( 'ip', $group );
			$this->lock_ip( $group, $ip );
		}
	}

	/**
	 * `wp_login`: a right password clears the account + IP counter.
	 *
	 * @param mixed $user_login Login name.
	 * @param mixed $user       The user.
	 */
	public function on_success( $user_login, $user = null ): void {
		if ( ! $user instanceof WP_User ) {
			return;
		}

		$group = ClientIp::group( ( $this->ip )() );
		$this->limiter->clear( 'ua', self::account_value( is_string( $user_login ) ? $user_login : '', $user ) . '|' . $group );
	}

	/**
	 * The lock that applies to this request: the one that refused or was set by this attempt,
	 * else an IP lock on the client address. Null when nothing is locked.
	 *
	 * @return array{key: string, scope: string, since: int, until: int}|null
	 */
	public function current_lock(): ?array {
		if ( null !== $this->current && $this->current['until'] > $this->limiter->now() ) {
			return $this->current;
		}

		return $this->ip_lock();
	}

	/**
	 * Forget this request's lock (for long-running processes such as WP-CLI and tests).
	 */
	public function end_request(): void {
		$this->current = null;
	}

	/**
	 * Whether the client's IP address is locked (forgot password, sign-in links and invites refuse
	 * every action then, EO-AUTH-007).
	 */
	public function is_ip_locked(): bool {
		return null !== $this->ip_lock();
	}

	/**
	 * Count a sign-in link or invite used with a wrong key from the client's address (auth.md §6
	 * `token_ip`: 10 in 15 minutes). Reaching the limit locks the address for every sign-in action.
	 *
	 * @return bool Whether the address is now locked.
	 */
	public function on_bad_token(): bool {
		$ip    = ( $this->ip )();
		$group = ClientIp::group( $ip );
		$limit = $this->limiter->limit( 'token_ip' );
		$count = $this->limiter->hit( 'tk', $group, $limit['window'] );

		if ( $count < $limit['limit'] ) {
			return false;
		}

		$this->limiter->clear( 'tk', $group );
		$this->lock_ip( $group, $ip );

		return true;
	}

	/**
	 * Whole minutes left on a lock (at least 1).
	 *
	 * @param array{until: int} $lock A lock.
	 */
	public function minutes_left( array $lock ): int {
		return max( 1, (int) ceil( ( $lock['until'] - $this->limiter->now() ) / 60 ) );
	}

	/**
	 * The lockout message (SCR-AUTH-01 Locked out).
	 *
	 * @param int $minutes Minutes left.
	 */
	public static function message( int $minutes ): string {
		return sprintf(
			/* translators: %d: minutes until the person can try again. */
			_n(
				'Too many attempts. Try again in %d minute, or reset your password.',
				'Too many attempts. Try again in %d minutes, or reset your password.',
				$minutes,
				'editorialorbit'
			),
			$minutes
		);
	}

	/**
	 * Active locks for Settings › Sign-in › Locked right now, newest first.
	 *
	 * @return list<array{key: string, scope: string, label: string, since: int, until: int}>
	 */
	public function locked_now(): array {
		$now    = $this->limiter->now();
		$active = array();

		foreach ( $this->index() as $entry ) {
			if ( $entry['until'] > $now && null !== $this->read_lock( $entry['key'] ) ) {
				$active[] = $entry;
			}
		}

		usort( $active, static fn( array $a, array $b ): int => $b['since'] <=> $a['since'] );

		return $active;
	}

	/**
	 * Remove a lock and its counters (Settings › Sign-in › Unlock, `wp editorialorbit auth unlock`).
	 *
	 * @param string $key   Index key (`ua_{hash}` or `ip_{hash}`).
	 * @param int    $by_id Who unlocked it.
	 * @return bool Whether a lock was removed.
	 */
	public function unlock( string $key, int $by_id = 0 ): bool {
		if ( 1 !== preg_match( '/^(ua|ip)_[a-f0-9]{64}$/', $key ) ) {
			return false;
		}

		$found = null !== $this->read_lock( $key );
		$entry = null;
		$index = array();

		foreach ( $this->index() as $row ) {
			if ( $row['key'] === $key ) {
				$entry = $row;
				continue;
			}
			$index[] = $row;
		}

		list( $scope, $hash ) = explode( '_', $key, 2 );

		delete_transient( self::LOCK_PREFIX . $key );
		delete_transient( RateLimiter::PREFIX . $scope . '_' . $hash );
		delete_transient( RateLimiter::PREFIX . 'rep_' . $hash );
		update_option( self::INDEX_OPTION, $index, false );

		if ( ! $found && null === $entry ) {
			return false;
		}

		$this->events->log(
			'auth.unlocked',
			array(
				'scope' => 'ua' === $scope ? 'account_ip' : 'ip',
				'by'    => $by_id,
			),
			$by_id
		);

		return true;
	}

	/**
	 * The value an account is counted by: the user ID when the login or email matches a user,
	 * else the typed name in lower case (unknown names count like known ones).
	 *
	 * @param string       $username What was typed.
	 * @param WP_User|null $user     The matching user.
	 */
	public static function account_value( string $username, ?WP_User $user ): string {
		if ( null !== $user ) {
			return 'user:' . $user->ID;
		}

		return 'name:' . strtolower( trim( $username ) );
	}

	/**
	 * An active IP lock on the client address, or null.
	 *
	 * @return array{key: string, scope: string, since: int, until: int}|null
	 */
	private function ip_lock(): ?array {
		return $this->read_lock( 'ip_' . RateLimiter::hash( ClientIp::group( ( $this->ip )() ) ) );
	}

	/**
	 * An active account + IP lock for what was typed, or null.
	 *
	 * @param string $username What was typed.
	 * @return array{key: string, scope: string, since: int, until: int}|null
	 */
	private function account_lock( string $username ): ?array {
		$user = AuthEvents::find_user( $username );
		if ( $this->is_emergency_admin( $user ) ) {
			return null;
		}

		$value = self::account_value( $username, $user ) . '|' . ClientIp::group( ( $this->ip )() );

		return $this->read_lock( 'ua_' . RateLimiter::hash( $value ) );
	}

	/**
	 * A stored lock that hasn't ended, or null.
	 *
	 * @param string $key Index key.
	 * @return array{key: string, scope: string, since: int, until: int}|null
	 */
	private function read_lock( string $key ): ?array {
		$lock = get_transient( self::LOCK_PREFIX . $key );

		if ( ! is_array( $lock ) || ! isset( $lock['until'], $lock['since'] ) || (int) $lock['until'] <= $this->limiter->now() ) {
			return null;
		}

		return array(
			'key'   => $key,
			'scope' => str_starts_with( $key, 'ip_' ) ? 'ip' : 'account_ip',
			'since' => (int) $lock['since'],
			'until' => (int) $lock['until'],
		);
	}

	/**
	 * Lock an account for one IP address, doubling on repeats within 24 hours.
	 *
	 * @param string       $value Account + IP group.
	 * @param WP_User|null $user  The matching user.
	 * @param string       $ip    Client address.
	 */
	private function lock_account( string $value, ?WP_User $user, string $ip ): void {
		$hash = RateLimiter::hash( $value );
		$now  = $this->limiter->now();

		$repeat = get_transient( RateLimiter::PREFIX . 'rep_' . $hash );
		$level  = is_array( $repeat ) && isset( $repeat['level'], $repeat['last'] ) && (int) $repeat['last'] + self::REPEAT_WINDOW > $now
			? (int) $repeat['level'] + 1
			: 0;

		$minutes = (int) min( self::MAX_MINUTES, $this->settings->lockout_minutes() * ( 2 ** min( $level, 12 ) ) );

		set_transient(
			RateLimiter::PREFIX . 'rep_' . $hash,
			array(
				'level' => $level,
				'last'  => $now + $minutes * 60,
			),
			$minutes * 60 + self::REPEAT_WINDOW
		);

		$label = null === $user ? __( 'Unknown account', 'editorialorbit' ) : $user->user_login;
		$this->set_lock( 'ua_' . $hash, $minutes, $label . ' · ' . ClientIp::mask( $ip ) );

		$this->events->log(
			'auth.locked_out',
			array(
				'scope'   => 'account_ip',
				'until'   => gmdate( 'Y-m-d H:i:s', $now + $minutes * 60 ),
				'minutes' => $minutes,
			),
			0,
			null === $user ? 0 : $user->ID
		);

		if ( null !== $user ) {
			$this->email_owner( $user );
		}
	}

	/**
	 * Lock an IP address for every sign-in action.
	 *
	 * @param string $group IP group.
	 * @param string $ip    Client address.
	 */
	private function lock_ip( string $group, string $ip ): void {
		$minutes = self::IP_LOCK_MINUTES;

		$this->set_lock( 'ip_' . RateLimiter::hash( $group ), $minutes, ClientIp::mask( $ip ) );

		$this->events->log(
			'auth.locked_out',
			array(
				'scope'   => 'ip',
				'until'   => gmdate( 'Y-m-d H:i:s', $this->limiter->now() + $minutes * 60 ),
				'minutes' => $minutes,
			)
		);
	}

	/**
	 * Store a lock, list it in the index and make it this request's lock.
	 *
	 * @param string $key     Index key.
	 * @param int    $minutes Length.
	 * @param string $label   What Locked right now shows.
	 */
	private function set_lock( string $key, int $minutes, string $label ): void {
		$now   = $this->limiter->now();
		$until = $now + $minutes * 60;

		set_transient(
			self::LOCK_PREFIX . $key,
			array(
				'since' => $now,
				'until' => $until,
			),
			$minutes * 60
		);

		$index = array_values(
			array_filter(
				$this->index(),
				static fn( array $row ): bool => $row['key'] !== $key && $row['until'] > $now
			)
		);

		array_unshift(
			$index,
			array(
				'key'   => $key,
				'scope' => str_starts_with( $key, 'ip_' ) ? 'ip' : 'account_ip',
				'label' => $label,
				'since' => $now,
				'until' => $until,
			)
		);

		update_option( self::INDEX_OPTION, array_slice( $index, 0, self::INDEX_MAX ), false );

		$this->current = array(
			'key'   => $key,
			'scope' => str_starts_with( $key, 'ip_' ) ? 'ip' : 'account_ip',
			'since' => $now,
			'until' => $until,
		);
	}

	/**
	 * The stored index.
	 *
	 * @return list<array{key: string, scope: string, label: string, since: int, until: int}>
	 */
	private function index(): array {
		$stored = get_option( self::INDEX_OPTION, array() );
		$rows   = array();

		foreach ( is_array( $stored ) ? $stored : array() as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['key'], $row['until'], $row['since'] ) || ! is_string( $row['key'] ) ) {
				continue;
			}

			$rows[] = array(
				'key'   => $row['key'],
				'scope' => isset( $row['scope'] ) && 'ip' === $row['scope'] ? 'ip' : 'account_ip',
				'label' => isset( $row['label'] ) && is_string( $row['label'] ) ? $row['label'] : '',
				'since' => (int) $row['since'],
				'until' => (int) $row['until'],
			);
		}

		return $rows;
	}

	/**
	 * Email the account owner, at most once a day (`auth_lockout_owner`).
	 *
	 * @param WP_User $user The locked account.
	 */
	private function email_owner( WP_User $user ): void {
		if ( '' === $user->user_email || ! is_email( $user->user_email ) ) {
			return;
		}

		$value = 'owner:' . $user->ID;
		if ( $this->limiter->count( 'om', $value ) > 0 ) {
			return;
		}
		$this->limiter->hit( 'om', $value, DAY_IN_SECONDS );

		$site = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );

		/* translators: %s: site name. */
		$subject = sprintf( __( 'Someone tried to sign in to your %s account', 'editorialorbit' ), $site );

		$ip = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		$email = EmailLayout::render(
			array(
				'subject'   => $subject,
				'preheader' => __( 'Several wrong passwords in a row. Your account is safe.', 'editorialorbit' ),
				'heading'   => __( 'We paused sign-in to your account', 'editorialorbit' ),
				'body'      => array(
					/* translators: %s: site name. */
					array( 'p' => sprintf( __( 'Someone typed the wrong password for your %s account several times, so we paused sign-in for a while from where they tried.', 'editorialorbit' ), $site ) ),
					array(
						'facts' => array_values(
							array_filter(
								array(
									array(
										'label' => __( 'Account', 'editorialorbit' ),
										'value' => (string) $user->user_email,
									),
									array(
										'label' => __( 'When', 'editorialorbit' ),
										'value' => (string) wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ) ),
									),
									array(
										'label' => __( 'IP address', 'editorialorbit' ),
										'value' => $ip,
									),
								),
								static fn( array $f ): bool => '' !== $f['value']
							)
						),
					),
					array( 'p' => __( 'If this was you, wait a few minutes and try again, or choose a new password:', 'editorialorbit' ) ),
				),
				'action'    => array(
					'label' => __( 'Choose a new password', 'editorialorbit' ),
					'url'   => wp_lostpassword_url(),
				),
				'show_link' => true,
				'after'     => array(
					array(
						'title'   => __( 'Wasn\'t you?', 'editorialorbit' ),
						'callout' => __( 'If it wasn\'t you, your account is still safe. Choosing a new password is a good idea anyway.', 'editorialorbit' ),
					),
				),
				'eyebrow'   => array(
					'text' => __( 'Security notice', 'editorialorbit' ),
					'tone' => 'warning',
				),
				'footer'    => array(
					/* translators: %s: site name. */
					'reason' => sprintf( __( 'You get this email because of your account on %s.', 'editorialorbit' ), $site ),
				),
			),
			$site
		);
		EmailLayout::send( array_merge( $email, array( 'to' => (string) $user->user_email ) ) );
	}

	/**
	 * Whether a user is the emergency admin (never account-locked).
	 *
	 * @param WP_User|null $user The user.
	 */
	private function is_emergency_admin( ?WP_User $user ): bool {
		$id = $this->settings->emergency_admin_id();

		return null !== $user && $id > 0 && $user->ID === $id;
	}

	/**
	 * The error returned for a locked attempt.
	 *
	 * @param array{until: int} $lock The lock.
	 */
	private function error( array $lock ): WP_Error {
		return new WP_Error( self::ERROR_CODE, self::message( $this->minutes_left( $lock ) ) );
	}

	/**
	 * Take core's password checks off for this attempt; enforce() puts them back.
	 */
	private function remove_password_checks(): void {
		foreach ( self::PASSWORD_CHECKS as $callback ) {
			$priority = has_filter( 'authenticate', $callback );
			if ( false !== $priority ) {
				remove_filter( 'authenticate', $callback, $priority );
				$this->removed[ $callback ] = $priority;
			}
		}
	}
}
