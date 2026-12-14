<?php
/**
 * The stored Sign-in settings tab: `eorb_settings_auth` through `GET|PUT /settings/auth`.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Auth\Settings;

use Closure;
use EditorialOrbit\Core\Auth\AuthServiceProvider;
use EditorialOrbit\Core\Auth\AuthSettings;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Settings\Tabs\TabSchema;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON (REST inline errors); the screen escapes them where it shows them.

/**
 * Every key of settings-schema.md §12e (EO-AUTH-006, 007, 009…013, 019; M1-T141, M5-T44…T53).
 * Keys are stored flat with dots (`lockout.attempts`), which AuthSettings reads. The tab is always
 * there, whether or not module `sign_in` is on (R98), and is read-only while `EORB_AUTH_DISABLE`
 * is set. Rules that join two keys (a method needs its set-up, Create accounts needs domains,
 * Email and password off needs an emergency admin) read the whole PUT body over the saved values,
 * so one save can change both. `confirm_webmail` and `confirm` are one-time confirmations: they
 * are accepted in a PUT and never stored.
 *
 * @phpstan-import-type FieldSpec from TabSchema
 */
final class AuthTab implements TabSchema {

	/**
	 * The REST tab key (option `eorb_settings_auth`).
	 */
	public const KEY = 'auth';

	/**
	 * Methods only Pro can turn on.
	 *
	 * @var list<string>
	 */
	public const PRO_METHODS = array( 'google', 'microsoft', 'sign_in_link' );

	/**
	 * Values of the PUT being saved (`values` of `PUT /settings/auth`), for rules across keys.
	 *
	 * @var array<string, mixed>
	 */
	private static array $incoming = array();

	/**
	 * Whether `EORB_AUTH_DISABLE` is set (tests replace it).
	 *
	 * @var Closure(): bool
	 */
	private Closure $disabled;

	/**
	 * Build the tab.
	 *
	 * @param Closure|null $disabled Whether `EORB_AUTH_DISABLE` is set.
	 * @phpstan-param (Closure(): bool)|null $disabled
	 */
	public function __construct( ?Closure $disabled = null ) {
		$this->disabled = $disabled ?? static fn(): bool => AuthServiceProvider::disabled_by_constant();
	}

	/**
	 * The REST tab key.
	 */
	public function key(): string {
		return self::KEY;
	}

	/**
	 * `rest_request_before_callbacks`: keep the body of `PUT /settings/auth` for rules across keys.
	 *
	 * @param mixed $response Earlier response.
	 * @param mixed $handler  Route handler.
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public static function capture( $response, $handler = null, $request = null ) {
		unset( $handler );
		if ( $request instanceof \WP_REST_Request && 'GET' !== $request->get_method() && str_ends_with( untrailingslashit( $request->get_route() ), '/settings/' . self::KEY ) ) {
			$values         = $request->get_param( 'values' );
			self::$incoming = is_array( $values ) ? $values : array();
		}

		return $response;
	}

	/**
	 * `rest_request_after_callbacks`: forget the body.
	 *
	 * @param mixed $response Response.
	 * @return mixed
	 */
	public static function release( $response ) {
		self::$incoming = array();

		return $response;
	}

	/**
	 * Set the values being saved (tests and callers outside REST).
	 *
	 * @param array<string, mixed> $values Values.
	 */
	public static function set_incoming( array $values ): void {
		self::$incoming = $values;
	}

	/**
	 * A value as it will be after this save: sent, else saved.
	 *
	 * @param string $key Field key.
	 * @return mixed
	 */
	private static function merged( string $key ) {
		if ( array_key_exists( $key, self::$incoming ) ) {
			return self::$incoming[ $key ];
		}
		$stored = get_option( AuthSettings::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		return $stored[ $key ] ?? null;
	}

	/**
	 * `eorb_manage_sign_in` (Administrators; it can't be taken from them).
	 */
	public function capability(): string {
		return 'eorb_manage_sign_in';
	}

	/**
	 * Always there (R98): attempt limits and Locked right now stay with the module off.
	 */
	public function module(): ?string {
		return null;
	}

	/**
	 * Field specs.
	 *
	 * @return array<string, FieldSpec>
	 */
	public function fields(): array {
		$fields = array(
			'methods.password'    => array(
				'type'      => 'custom',
				'default'   => true,
				'validate'  => fn( $value ): bool => $this->password_method( $value ),
				'normalize' => static fn( $stored ): bool => ! is_bool( $stored ) || $stored,
			),
			'keep_signed_in_days' => array(
				'type'      => 'custom',
				'default'   => AuthSettings::DEFAULT_KEEP_SIGNED_IN_DAYS,
				'validate'  => fn( $value ): int => $this->whole_number( $value, 1, 90 ),
				'normalize' => static fn( $stored ): int => self::clamp( $stored, AuthSettings::DEFAULT_KEEP_SIGNED_IN_DAYS, 1, 90 ),
			),
			'lockout.attempts'    => array(
				'type'      => 'custom',
				'default'   => AuthSettings::DEFAULT_LOCKOUT_ATTEMPTS,
				'validate'  => fn( $value ): int => $this->whole_number( $value, 3, 20 ),
				'normalize' => static fn( $stored ): int => self::clamp( $stored, AuthSettings::DEFAULT_LOCKOUT_ATTEMPTS, 3, 20 ),
			),
			'lockout.minutes'     => array(
				'type'      => 'custom',
				'default'   => AuthSettings::DEFAULT_LOCKOUT_MINUTES,
				'validate'  => fn( $value ): int => $this->whole_number( $value, 5, 1440 ),
				'normalize' => static fn( $stored ): int => self::clamp( $stored, AuthSettings::DEFAULT_LOCKOUT_MINUTES, 5, 1440 ),
			),
		);

		foreach ( self::PRO_METHODS as $method ) {
			$fields[ 'methods.' . $method ] = array(
				'type'      => 'custom',
				'default'   => false,
				'validate'  => fn( $value ): bool => $this->method_switch( $method, $value ),
				'normalize' => static fn( $stored ): bool => true === $stored,
			);
		}

		return array_merge( $fields, $this->m5_fields() );
	}

	/**
	 * Email and password: `false` only when another way to sign in is on and an emergency admin is
	 * chosen (EO-AUTH-009). In M1 no other way exists, so it stays on.
	 *
	 * @param mixed $value Sent value.
	 * @throws RestError `400 eorb_auth_password_required`.
	 */
	private function password_method( $value ): bool {
		$on = $this->switch_value( $value );
		if ( $on ) {
			return true;
		}

		$other_on = false;
		foreach ( self::PRO_METHODS as $method ) {
			$other_on = $other_on || true === self::merged( 'methods.' . $method );
		}
		$admin     = self::merged( 'emergency_admin_id' );
		$emergency = is_numeric( $admin ) && (int) $admin > 0;

		if ( ! $other_on || ! $emergency ) {
			throw new RestError(
				'eorb_auth_password_required',
				__( 'Turn on another way to sign in and choose an emergency admin first.', 'editorialorbit' ),
				400,
				array( 'params' => array( 'methods.password' => __( 'Turn on another way to sign in and choose an emergency admin first.', 'editorialorbit' ) ) )
			);
		}

		return false;
	}

	/**
	 * The M5 keys: providers, domains, accounts, links, two-step and the emergency admin.
	 *
	 * @return array<string, FieldSpec>
	 */
	private function m5_fields(): array {
		$text = static fn( $stored ): string => is_string( $stored ) ? $stored : '';
		$list = static fn( $stored ): array => is_array( $stored ) ? array_values( array_filter( $stored, 'is_string' ) ) : array();

		return array(
			'google.client_id'          => array(
				'type'      => 'custom',
				'default'   => '',
				'validate'  => fn( $value ): string => $this->client_id( 'google', $value ),
				'normalize' => $text,
			),
			'google.client_secret'      => array(
				'type'     => 'secret',
				'max'      => 500,
				'constant' => 'EORB_AUTH_GOOGLE_CLIENT_SECRET',
			),
			'microsoft.client_id'       => array(
				'type'      => 'custom',
				'default'   => '',
				'validate'  => fn( $value ): string => $this->client_id( 'microsoft', $value ),
				'normalize' => $text,
			),
			'microsoft.client_secret'   => array(
				'type'     => 'secret',
				'max'      => 500,
				'constant' => 'EORB_AUTH_MICROSOFT_CLIENT_SECRET',
			),
			'microsoft.audience'        => array(
				'type'      => 'custom',
				'default'   => 'organizations',
				'validate'  => fn( $value ): string => $this->one_of( $value, array( 'organizations', 'tenant', 'common' ) ),
				'normalize' => static fn( $stored ): string => in_array( $stored, array( 'organizations', 'tenant', 'common' ), true ) ? (string) $stored : 'organizations',
			),
			'microsoft.tenant_id'       => array(
				'type'      => 'custom',
				'default'   => '',
				'validate'  => fn( $value ): string => $this->tenant_id( $value ),
				'normalize' => $text,
			),
			'allowed_domains'           => array(
				'type'      => 'custom',
				'default'   => array(),
				'validate'  => fn( $value, $current = array() ): array => $this->domains( $value, $current ),
				'normalize' => $list,
			),
			'confirm_webmail'           => array(
				'type'      => 'custom',
				'default'   => false,
				'validate'  => fn( $value ): bool => $this->confirmation( $value ),
				'normalize' => static fn(): bool => false,
			),
			'confirm'                   => array(
				'type'      => 'custom',
				'default'   => false,
				'validate'  => fn( $value ): bool => $this->confirmation( $value ),
				'normalize' => static fn(): bool => false,
			),
			'create_accounts'           => array(
				'type'      => 'custom',
				'default'   => false,
				'validate'  => fn( $value ): bool => $this->create_accounts( $value ),
				'normalize' => static fn( $stored ): bool => true === $stored,
			),
			'default_role'              => array(
				'type'      => 'custom',
				'default'   => 'contributor',
				'validate'  => fn( $value, $current = 'contributor' ): string => $this->default_role( $value, $current ),
				'normalize' => static fn( $stored ): string => is_string( $stored ) && '' !== $stored && 'administrator' !== $stored ? $stored : 'contributor',
			),
			'link_blocked_roles'        => array(
				'type'      => 'custom',
				'default'   => array( 'administrator' ),
				'validate'  => fn( $value ): array => $this->roles( $value ),
				'normalize' => static fn( $stored ): array => is_array( $stored ) ? array_values( array_filter( $stored, 'is_string' ) ) : array( 'administrator' ),
			),
			'two_step.required_roles'   => array(
				'type'      => 'custom',
				'default'   => array(),
				'validate'  => fn( $value ): array => $this->roles( $value ),
				'normalize' => $list,
			),
			'two_step.grace_days'       => array(
				'type'      => 'custom',
				'default'   => 7,
				'validate'  => fn( $value ): int => $this->whole_number( $value, 0, 14 ),
				'normalize' => static fn( $stored ): int => self::clamp( $stored, 7, 0, 14 ),
			),
			'two_step.remember_devices' => array(
				'type'      => 'custom',
				'default'   => true,
				'validate'  => fn( $value ): bool => $this->switch_value( $value ),
				'normalize' => static fn( $stored ): bool => ! is_bool( $stored ) || $stored,
			),
			'two_step.after_provider'   => array(
				'type'      => 'custom',
				'default'   => false,
				'validate'  => fn( $value ): bool => $this->switch_value( $value ),
				'normalize' => static fn( $stored ): bool => true === $stored,
			),
			'emergency_admin_id'        => array(
				'type'      => 'custom',
				'default'   => 0,
				'validate'  => fn( $value ): int => $this->emergency_admin( $value ),
				'normalize' => static fn( $stored ): int => is_numeric( $stored ) ? max( 0, (int) $stored ) : 0,
			),
		);
	}

	/**
	 * A way to sign in: on only when it's set up (Google and Microsoft need a client ID and a
	 * secret, or the EditorialOrbit Cloud broker, R683; Microsoft's one organisation needs its
	 * tenant ID).
	 *
	 * @param string $method `google`, `microsoft`, `sign_in_link`.
	 * @param mixed  $value  Sent value.
	 * @throws InvalidArgumentException When it isn't set up.
	 */
	private function method_switch( string $method, $value ): bool {
		$on = $this->switch_value( $value );
		if ( ! $on || 'sign_in_link' === $method ) {
			return $on;
		}

		$client_id  = self::merged( $method . '.client_id' );
		$secret     = self::merged( $method . '.client_secret' );
		$constant   = 'EORB_AUTH_' . strtoupper( $method ) . '_CLIENT_SECRET';
		$has_secret = ( is_string( $secret ) && '' !== $secret ) || ( defined( $constant ) && '' !== (string) constant( $constant ) );
		$own_app    = is_string( $client_id ) && '' !== trim( $client_id ) && $has_secret;
		/** This filter is documented in src/Modules/SignIn/Social/CloudBrokerProvider.php */
		if ( ! $own_app && ! (bool) apply_filters( 'eorb_auth_cloud_broker_available', false ) ) {
			throw new InvalidArgumentException( __( 'Add the client ID and client secret first.', 'editorialorbit' ) );
		}
		if ( 'microsoft' === $method && 'tenant' === self::merged( 'microsoft.audience' ) && '' === trim( (string) self::merged( 'microsoft.tenant_id' ) ) ) {
			throw new InvalidArgumentException( __( 'Add the directory (tenant) ID first.', 'editorialorbit' ) );
		}

		return true;
	}

	/**
	 * A client ID: '' or the provider's format.
	 *
	 * @param string $provider `google` or `microsoft`.
	 * @param mixed  $value    Sent value.
	 * @throws InvalidArgumentException When the format is wrong.
	 */
	private function client_id( string $provider, $value ): string {
		$this->guard();
		$value = is_string( $value ) ? trim( $value ) : '';
		if ( '' === $value ) {
			return '';
		}
		if ( 'google' === $provider && 1 !== preg_match( '/^[A-Za-z0-9._-]+\.apps\.googleusercontent\.com$/', $value ) ) {
			throw new InvalidArgumentException( __( 'The client ID should end with .apps.googleusercontent.com.', 'editorialorbit' ) ); // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- only a hint in an error message about the Google client ID format; nothing is loaded from there.
		}
		if ( 'microsoft' === $provider && ! self::is_guid( $value ) ) {
			throw new InvalidArgumentException( __( 'The application (client) ID should look like 00000000-0000-0000-0000-000000000000.', 'editorialorbit' ) );
		}

		return $value;
	}

	/**
	 * The Microsoft tenant ID: '' or a GUID; needed for **Only our organisation**.
	 *
	 * @param mixed $value Sent value.
	 * @throws InvalidArgumentException When it's wrong.
	 */
	private function tenant_id( $value ): string {
		$this->guard();
		$value = is_string( $value ) ? strtolower( trim( $value ) ) : '';
		if ( '' === $value ) {
			if ( 'tenant' === self::merged( 'microsoft.audience' ) ) {
				throw new InvalidArgumentException( __( 'Enter your directory (tenant) ID.', 'editorialorbit' ) );
			}
			return '';
		}
		if ( ! self::is_guid( $value ) ) {
			throw new InvalidArgumentException( __( 'The directory (tenant) ID should look like 00000000-0000-0000-0000-000000000000.', 'editorialorbit' ) );
		}

		return $value;
	}

	/**
	 * Allowed email domains (EO-AUTH-012).
	 *
	 * @param mixed $value   Sent value.
	 * @param mixed $current Saved value.
	 * @return list<string>
	 * @throws InvalidArgumentException When a domain is wrong.
	 * @throws RestError `400 eorb_auth_webmail_confirm`, `400 eorb_auth_domains_required`.
	 */
	private function domains( $value, $current = array() ): array {
		$this->guard();
		$clean   = \EditorialOrbit\Modules\SignIn\Social\DomainPolicy::clean_list( $value );
		$current = is_array( $current ) ? $current : array();
		$webmail = array_values( array_diff( \EditorialOrbit\Modules\SignIn\Social\DomainPolicy::webmail_in( $clean ), $current ) );
		if ( array() !== $webmail && true !== self::merged( 'confirm_webmail' ) ) {
			/* translators: %s: webmail domain, e.g. "gmail.com". */
			$message = sprintf( __( 'Anyone with a %s address could sign in.', 'editorialorbit' ), $webmail[0] );
			throw new RestError(
				'eorb_auth_webmail_confirm',
				$message,
				400,
				array(
					'params'  => array( 'allowed_domains' => $message ),
					'domains' => $webmail,
				)
			);
		}
		if ( array() === $clean && true === self::merged( 'create_accounts' ) ) {
			throw self::domains_required();
		}

		return $clean;
	}

	/**
	 * Create accounts on first sign-in: needs at least one allowed domain.
	 *
	 * @param mixed $value Sent value.
	 * @throws RestError `400 eorb_auth_domains_required`.
	 */
	private function create_accounts( $value ): bool {
		$on = $this->switch_value( $value );
		if ( $on ) {
			$domains = self::merged( 'allowed_domains' );
			if ( is_string( $domains ) ) {
				$domains = preg_split( '/[\s,]+/', $domains );
			}
			if ( ! is_array( $domains ) || array() === array_filter( $domains ) ) {
				throw self::domains_required();
			}
		}

		return $on;
	}

	/**
	 * `400 eorb_auth_domains_required`.
	 */
	private static function domains_required(): RestError {
		$message = __( 'Add at least one allowed email domain first.', 'editorialorbit' );

		return new RestError( 'eorb_auth_domains_required', $message, 400, array( 'params' => array( 'create_accounts' => $message ) ) );
	}

	/**
	 * Default role: an existing role, never Administrator; Editor needs `confirm: true`.
	 *
	 * @param mixed $value   Sent value.
	 * @param mixed $current Saved value.
	 * @throws InvalidArgumentException When it isn't allowed.
	 */
	private function default_role( $value, $current = 'contributor' ): string {
		$this->guard();
		$value = is_string( $value ) ? sanitize_key( $value ) : '';
		if ( '' === $value || null === get_role( $value ) ) {
			throw new InvalidArgumentException( __( 'Choose a role.', 'editorialorbit' ) );
		}
		if ( 'administrator' === $value ) {
			throw new InvalidArgumentException( __( 'New accounts can\'t be Administrators. Choose another role.', 'editorialorbit' ) );
		}
		if ( 'editor' === $value && 'editor' !== $current && true !== self::merged( 'confirm' ) ) {
			throw new InvalidArgumentException( __( 'Editors can publish and change anyone\'s posts. Confirm to give new accounts this role.', 'editorialorbit' ) );
		}

		return $value;
	}

	/**
	 * A list of existing roles.
	 *
	 * @param mixed $value Sent value.
	 * @return list<string>
	 * @throws InvalidArgumentException When a role doesn't exist.
	 */
	private function roles( $value ): array {
		$this->guard();
		if ( ! is_array( $value ) ) {
			throw new InvalidArgumentException( __( 'Choose roles from the list.', 'editorialorbit' ) );
		}
		$clean = array();
		foreach ( $value as $role ) {
			$role = is_string( $role ) ? sanitize_key( $role ) : '';
			if ( '' === $role || null === get_role( $role ) ) {
				throw new InvalidArgumentException( __( 'Choose roles from the list.', 'editorialorbit' ) );
			}
			$clean[ $role ] = $role;
		}

		return array_values( $clean );
	}

	/**
	 * The emergency admin: an Administrator, or 0 while Email and password stays on.
	 *
	 * @param mixed $value Sent value.
	 * @throws InvalidArgumentException When it isn't an Administrator.
	 * @throws RestError `400 eorb_auth_emergency_required`.
	 */
	private function emergency_admin( $value ): int {
		$this->guard();
		$id = is_numeric( $value ) ? (int) $value : -1;
		if ( $id < 0 ) {
			throw new InvalidArgumentException( __( 'Choose an administrator.', 'editorialorbit' ) );
		}
		if ( 0 === $id ) {
			if ( false === self::merged( 'methods.password' ) ) {
				$message = __( 'Email and password is off, so the site needs an emergency admin. Choose one, or turn Email and password on first.', 'editorialorbit' );
				throw new RestError( 'eorb_auth_emergency_required', $message, 400, array( 'params' => array( 'emergency_admin_id' => $message ) ) );
			}
			return 0;
		}
		$user = get_userdata( $id );
		if ( ! $user instanceof \WP_User || ! in_array( 'administrator', (array) $user->roles, true ) ) {
			throw new InvalidArgumentException( __( 'Choose an administrator.', 'editorialorbit' ) );
		}

		return $id;
	}

	/**
	 * A one-time confirmation: accepted, never stored.
	 *
	 * @param mixed $value Sent value.
	 */
	private function confirmation( $value ): bool {
		unset( $value );

		return false;
	}

	/**
	 * One of a list.
	 *
	 * @param mixed    $value   Sent value.
	 * @param string[] $choices Choices.
	 * @throws InvalidArgumentException When it isn't.
	 */
	private function one_of( $value, array $choices ): string {
		$this->guard();
		if ( ! is_string( $value ) || ! in_array( $value, $choices, true ) ) {
			throw new InvalidArgumentException( __( 'Choose one of the options.', 'editorialorbit' ) );
		}

		return $value;
	}

	/**
	 * Whether text is a GUID.
	 *
	 * @param string $value Text.
	 */
	private static function is_guid( string $value ): bool {
		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value );
	}

	/**
	 * A switch value.
	 *
	 * @param mixed $value Sent value.
	 * @throws InvalidArgumentException When it isn't true or false.
	 */
	private function switch_value( $value ): bool {
		$this->guard();

		if ( ! is_bool( $value ) ) {
			throw new InvalidArgumentException( __( 'Choose on or off.', 'editorialorbit' ) );
		}

		return $value;
	}

	/**
	 * A whole number in a range (numeric strings are accepted).
	 *
	 * @param mixed $value Sent value.
	 * @param int   $min   Smallest.
	 * @param int   $max   Largest.
	 * @throws InvalidArgumentException When it's out of range.
	 */
	private function whole_number( $value, int $min, int $max ): int {
		$this->guard();

		if ( is_string( $value ) && 1 === preg_match( '/^-?\d+$/', $value ) ) {
			$value = (int) $value;
		}

		if ( ! is_int( $value ) || $value < $min || $value > $max ) {
			/* translators: 1: smallest number, 2: largest number. */
			throw new InvalidArgumentException( sprintf( __( 'Enter a whole number from %1$d to %2$d.', 'editorialorbit' ), $min, $max ) );
		}

		return $value;
	}

	/**
	 * A stored number clamped to its range, or the default (reading never throws).
	 *
	 * @param mixed $stored   Stored value.
	 * @param int   $fallback Default.
	 * @param int   $min      Smallest.
	 * @param int   $max      Largest.
	 */
	private static function clamp( $stored, int $fallback, int $min, int $max ): int {
		return is_numeric( $stored ) ? max( $min, min( $max, (int) $stored ) ) : $fallback;
	}

	/**
	 * The whole option is read-only while `EORB_AUTH_DISABLE` is set.
	 *
	 * @throws RestError `409 eorb_locked_by_constant`.
	 */
	private function guard(): void {
		if ( ( $this->disabled )() ) {
			throw new RestError(
				'eorb_locked_by_constant',
				__( 'Sign-in rules are turned off in wp-config.php.', 'editorialorbit' ),
				409,
				array( 'keys' => array( 'EORB_AUTH_DISABLE' ) )
			);
		}
	}
}
