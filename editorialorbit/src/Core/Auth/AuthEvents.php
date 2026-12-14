<?php
/**
 * Sign-in events in the Activity log (auth.md §10, EO-AUTH-008).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Auth;

use Closure;
use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Auth\Limits\ClientIp;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Writes `auth.*` entries with `object_type = auth`, the method, IP address, browser and a
 * reference code `AUTH-{8 chars}` that the sign-in page shows under "Details for support".
 * Never logs a password, code, link, token or provider response.
 */
final class AuthEvents {

	/**
	 * `eorb_activity.object_type` of every sign-in event.
	 */
	public const OBJECT_TYPE = 'auth';

	/**
	 * Fixed failure reasons (EO-AUTH-008). Nothing else is ever stored as a reason.
	 *
	 * @var list<string>
	 */
	public const REASONS = array(
		'bad_credentials',
		'locked_out',
		'rate_limited',
		'method_off',
		'link_expired',
		'link_used',
		'link_invalid',
		'code_wrong',
		'code_reused',
		'domain_not_allowed',
		'email_not_verified',
		'email_in_use',
		'no_account',
		'state_mismatch',
		'provider_error',
	);

	/**
	 * Ways to sign in recorded in `meta.method`.
	 *
	 * @var list<string>
	 */
	public const METHODS = array( 'password', 'google', 'microsoft', 'link', 'sso', 'emergency' );

	/**
	 * Characters of reference codes: upper case and digits without look-alikes.
	 */
	private const REFERENCE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

	/**
	 * WordPress error codes that mean "wrong details" (one answer, no account oracle).
	 *
	 * @var list<string>
	 */
	private const BAD_CREDENTIAL_CODES = array( 'invalid_username', 'invalid_email', 'incorrect_password', 'empty_username', 'empty_password' );

	/**
	 * The Activity log writer.
	 *
	 * @var ActivityLogger
	 */
	private ActivityLogger $logger;

	/**
	 * Returns the client address.
	 *
	 * @var Closure(): string
	 */
	private Closure $ip;

	/**
	 * Reference code of the last event written in this request.
	 *
	 * @var string|null
	 */
	private ?string $last_reference = null;

	/**
	 * Method for the next `auth.login` (Pro sets it before it calls `wp_set_auth_cookie`).
	 *
	 * @var string
	 */
	private string $next_method = 'password';

	/**
	 * Build the writer.
	 *
	 * @param ActivityLogger $logger The Activity log writer.
	 * @param Closure|null   $ip     Returns the client address.
	 * @phpstan-param (Closure(): string)|null $ip
	 */
	public function __construct( ActivityLogger $logger, ?Closure $ip = null ) {
		$this->logger = $logger;
		$this->ip     = $ip ?? static fn(): string => ClientIp::from_globals()->get();
	}

	/**
	 * Hook the core sign-in actions.
	 */
	public function register(): void {
		add_action( 'wp_login', array( $this, 'on_login' ), 10, 2 );
		add_action( 'wp_login_failed', array( $this, 'on_login_failed' ), 5, 2 );
		add_action( 'wp_logout', array( $this, 'on_logout' ), 10, 1 );
		add_filter( 'eorb_activity_labels', array( $this, 'labels' ) );
	}

	/**
	 * Log `auth.login`.
	 *
	 * @param mixed $user_login Login name.
	 * @param mixed $user       The user.
	 */
	public function on_login( $user_login, $user = null ): void {
		unset( $user_login );

		if ( ! $user instanceof WP_User ) {
			return;
		}

		$method            = $this->next_method;
		$this->next_method = 'password';

		$this->log(
			'auth.login',
			array( 'method' => $method ),
			$user->ID,
			$user->ID
		);
	}

	/**
	 * Log `auth.login_failed` with a fixed reason.
	 *
	 * @param mixed $username What was typed.
	 * @param mixed $error    Why it failed.
	 */
	public function on_login_failed( $username, $error = null ): void {
		$reason = $error instanceof WP_Error ? self::reason_for( $error ) : 'bad_credentials';

		// Two-step (Pro) answers `eorb_two_step_required` after a right password: not a failure.
		if ( $error instanceof WP_Error && 'eorb_two_step_required' === $error->get_error_code() ) {
			return;
		}

		$user = self::find_user( is_string( $username ) ? $username : '' );
		$meta = array(
			'method' => 'password',
			'reason' => $reason,
		);

		if ( null !== $user ) {
			$meta['user_id'] = $user->ID;
		}

		$this->log( 'auth.login_failed', $meta, 0, null === $user ? 0 : $user->ID );
	}

	/**
	 * Log `auth.logout`.
	 *
	 * @param mixed $user_id Who signed out.
	 */
	public function on_logout( $user_id = 0 ): void {
		$user_id = is_numeric( $user_id ) ? (int) $user_id : 0;
		if ( $user_id <= 0 ) {
			return;
		}

		$this->log( 'auth.logout', array(), $user_id, $user_id );
	}

	/**
	 * Say which method the next `auth.login` used (Pro: google, microsoft, link, sso, emergency).
	 *
	 * @param string $method One of METHODS.
	 */
	public function use_method( string $method ): void {
		$this->next_method = in_array( $method, self::METHODS, true ) ? $method : 'password';
	}

	/**
	 * Write one `auth.*` entry.
	 *
	 * @param string               $action    Action, e.g. `auth.locked_out`.
	 * @param array<string, mixed> $meta      Extra meta (never secrets).
	 * @param int                  $actor_id  The person, or 0 when no one is signed in ("Sign-in").
	 * @param int                  $object_id The user the event is about, or 0.
	 * @return string The reference code shown to the person.
	 */
	public function log( string $action, array $meta = array(), int $actor_id = 0, int $object_id = 0 ): string {
		$reference = self::reference();

		$meta = array_merge(
			array( 'method' => 'password' ),
			$meta,
			array(
				'ip'         => ( $this->ip )(),
				'user_agent' => self::user_agent(),
				'reference'  => $reference,
			)
		);

		$args = array(
			'meta'     => $meta,
			'actor_id' => max( 0, $actor_id ),
		);

		if ( $actor_id <= 0 ) {
			$args['actor_label'] = __( 'Sign-in', 'editorialorbit' );
		}

		$this->logger->log( $action, self::OBJECT_TYPE, max( 0, $object_id ), $args );

		$this->last_reference = $reference;

		return $reference;
	}

	/**
	 * Reference code of the last event written in this request, or null.
	 */
	public function last_reference(): ?string {
		return $this->last_reference;
	}

	/**
	 * A new reference code: `AUTH-` and 8 characters.
	 */
	public static function reference(): string {
		$alphabet = self::REFERENCE_ALPHABET;
		$max      = strlen( $alphabet ) - 1;
		$code     = '';

		for ( $i = 0; $i < 8; $i++ ) {
			$code .= $alphabet[ random_int( 0, $max ) ];
		}

		return 'AUTH-' . $code;
	}

	/**
	 * Whether a string is a reference code.
	 *
	 * @param string $value Value.
	 */
	public static function is_reference( string $value ): bool {
		return 1 === preg_match( '/^AUTH-[' . self::REFERENCE_ALPHABET . ']{8}$/', $value );
	}

	/**
	 * The fixed reason for a sign-in error.
	 *
	 * @param WP_Error $error The error.
	 */
	public static function reason_for( WP_Error $error ): string {
		$code = (string) $error->get_error_code();

		if ( in_array( $code, self::BAD_CREDENTIAL_CODES, true ) ) {
			return 'bad_credentials';
		}

		$plain = str_starts_with( $code, 'eorb_' ) ? substr( $code, 5 ) : $code;

		return in_array( $plain, self::REASONS, true ) ? $plain : 'bad_credentials';
	}

	/**
	 * Plain-language labels for the History and Activity log views.
	 *
	 * @param mixed $labels Action => label.
	 * @return mixed
	 */
	public function labels( $labels ) {
		if ( ! is_array( $labels ) ) {
			return $labels;
		}

		return array_merge( $labels, self::default_labels() );
	}

	/**
	 * The labels of the `auth.*` actions written in Free (M1).
	 *
	 * @return array<string, string>
	 */
	public static function default_labels(): array {
		return array(
			'auth.login'                    => __( 'Signed in', 'editorialorbit' ),
			'auth.login_failed'             => __( 'Couldn\'t sign in', 'editorialorbit' ),
			'auth.locked_out'               => __( 'Locked out after too many attempts', 'editorialorbit' ),
			'auth.unlocked'                 => __( 'Unlocked sign-in', 'editorialorbit' ),
			'auth.rate_limited'             => __( 'Stopped for too many attempts', 'editorialorbit' ),
			'auth.logout'                   => __( 'Signed out', 'editorialorbit' ),
			'auth.conflict_detected'        => __( 'Another plugin took over part of sign-in', 'editorialorbit' ),
			'auth.conflict_cleared'         => __( 'EditorialOrbit handles that part of sign-in again', 'editorialorbit' ),
			'auth.disabled_by_constant'     => __( 'Sign-in rules are turned off in wp-config.php', 'editorialorbit' ),
			'auth.password_reset_requested' => __( 'Asked to reset the password', 'editorialorbit' ),
			'auth.password_reset'           => __( 'Reset the password', 'editorialorbit' ),
			'auth.invite_sent'              => __( 'Sent an invite', 'editorialorbit' ),
			'auth.invite_resent'            => __( 'Sent the invite again', 'editorialorbit' ),
			'auth.invite_accepted'          => __( 'Accepted the invite', 'editorialorbit' ),
			'auth.settings_changed'         => __( 'Changed the sign-in settings', 'editorialorbit' ),
		);
	}

	/**
	 * The Activity log filter group these events belong to (Settings › Activity log, Pro).
	 *
	 * @return array{key: string, label: string, prefixes: list<string>}
	 */
	public static function filter_group(): array {
		return array(
			'key'      => 'sign_in_accounts',
			'label'    => __( 'Sign-in and accounts', 'editorialorbit' ),
			'prefixes' => array( 'auth.', 'sso.', 'scim.' ),
		);
	}

	/**
	 * The user a typed login or email belongs to, or null.
	 *
	 * @param string $login Login or email.
	 */
	public static function find_user( string $login ): ?WP_User {
		$login = trim( $login );
		if ( '' === $login ) {
			return null;
		}

		$user = get_user_by( 'login', $login );
		if ( ! $user instanceof WP_User && str_contains( $login, '@' ) ) {
			$user = get_user_by( 'email', $login );
		}

		return $user instanceof WP_User ? $user : null;
	}

	/**
	 * The browser's user agent, shortened.
	 */
	private static function user_agent(): string {
		$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_USER_AGENT'] ) ) : '';

		return mb_substr( $agent, 0, 255 );
	}
}
