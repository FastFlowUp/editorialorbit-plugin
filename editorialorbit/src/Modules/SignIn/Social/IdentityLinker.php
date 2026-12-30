<?php
/**
 * Which WordPress account a Google or Microsoft sign-in is (auth.md §3.3, EO-AUTH-012, EO-AUTH-013).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Social;

use EditorialOrbit\Core\Auth\AuthEvents;
use EditorialOrbit\Core\Auth\AuthSettings;
use EditorialOrbit\Modules\SignIn\Mail\AccountNotice;
use EditorialOrbit\Modules\SignIn\Oidc\SignInFailure;
use EditorialOrbit\Support\Dates;
use WP_User;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are fixed codes or go out as JSON; the pages escape what they show.

/**
 * 1. A linked stable ID is that person (the email is ignored); the domain list still applies.
 * 2. Linking from the profile (intent `link`) links to the signed-in person after the domain check.
 * 3. Accepting an invite needs the invited email.
 * 4. Otherwise the email's domain must be allowed (an empty list lets only linked people in), the
 *    provider must vouch for the email, and then: one user with it, not an admin → link; an admin
 *    → `email_in_use`; nobody and **Create accounts on first sign-in** → create with the Default
 *    role; else `no_account`.
 * User meta: `eorb_auth_google_sub`, `eorb_auth_microsoft_id` (lookup keys) and
 * `eorb_auth_identities` (`{provider, id, email, linked_at, last_used_at}` for the profile).
 */
class IdentityLinker {

	/**
	 * Identities list (user meta).
	 */
	/**
	 * The role of an account someone makes themselves.
	 */
	public const NEW_ACCOUNT_ROLE = 'subscriber';

	public const META_IDENTITIES = 'eorb_auth_identities';

	/**
	 * User meta set on accounts created by a provider until a password is chosen.
	 */
	public const META_NO_PASSWORD = 'eorb_auth_no_password';

	/**
	 * Lookup keys per provider (user meta).
	 *
	 * @var array<string, string>
	 */
	public const META_KEYS = array(
		'google'    => 'eorb_auth_google_sub',
		'microsoft' => 'eorb_auth_microsoft_id',
	);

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
	 * Build it.
	 *
	 * @param AuthSettings $settings Settings.
	 * @param AuthEvents   $events   Activity log events.
	 */
	public function __construct( AuthSettings $settings, AuthEvents $events ) {
		$this->settings = $settings;
		$this->events   = $events;
	}

	/**
	 * The account a sign-in belongs to.
	 *
	 * @param Provider             $provider Provider.
	 * @param array<string, mixed> $claims   Checked ID token claims.
	 * @param string               $intent   `sign_in`, `invite` or `link`.
	 * @param WP_User|null         $target   The invited person (invite) or the signed-in person (link).
	 * @throws SignInFailure With the reason.
	 */
	public function resolve( Provider $provider, array $claims, string $intent, ?WP_User $target = null ): WP_User {
		$id      = $provider->stable_id( $claims );
		$email   = $provider->email( $claims );
		$domain  = DomainPolicy::domain_of( $email );
		$allowed = $this->settings->allowed_domains();
		$trusted = '' !== $email && $provider->email_trusted( $claims );
		$args    = array(
			'domain' => $domain,
			'email'  => $email,
		);

		if ( $provider->needs_trusted_email() && ! $trusted ) {
			throw new SignInFailure( 'email_not_verified', 'email_not_verified', $args );
		}

		$domain_ok = '' !== $domain && DomainPolicy::allows( $domain, $allowed ) && $provider->domain_claims_ok( $claims, $domain );
		$linked    = $this->find( $provider->key(), $id );

		if ( 'link' === $intent && $target instanceof WP_User ) {
			if ( null !== $linked && $linked->ID !== $target->ID ) {
				throw new SignInFailure( 'linked_elsewhere', 'email_in_use', $args );
			}
			if ( array() !== $allowed && ! $domain_ok ) {
				throw new SignInFailure( 'domain_not_allowed', 'domain_not_allowed', $args );
			}
			$this->link( $target, $provider, $id, $email, false );
			return $target;
		}

		if ( null !== $linked ) {
			if ( array() !== $allowed && ! $domain_ok ) {
				throw new SignInFailure( 'domain_not_allowed', 'domain_not_allowed', $args );
			}
			$this->touch( $linked, $provider->key(), $id );
			return $linked;
		}

		if ( 'invite' === $intent && $target instanceof WP_User ) {
			if ( ! $trusted ) {
				throw new SignInFailure( 'email_not_verified', 'email_not_verified', $args );
			}
			if ( strtolower( (string) $target->user_email ) !== $email ) {
				throw new SignInFailure( 'invite_mismatch', 'no_account', array_merge( $args, array( 'invited' => (string) $target->user_email ) ) );
			}
			$this->link( $target, $provider, $id, $email, false );
			return $target;
		}

		if ( array() === $allowed ) {
			throw new SignInFailure( 'no_account', 'no_account', $args );
		}
		if ( ! $domain_ok ) {
			throw new SignInFailure( 'domain_not_allowed', 'domain_not_allowed', $args );
		}
		if ( ! $trusted ) {
			throw new SignInFailure( 'email_not_verified', 'email_not_verified', $args );
		}

		$existing = get_user_by( 'email', $email );
		if ( $existing instanceof WP_User ) {
			if ( $this->protected_account( $existing ) ) {
				throw new SignInFailure( 'email_in_use', 'email_in_use', $args );
			}
			$this->link( $existing, $provider, $id, $email, true );
			return $existing;
		}

		if ( ! $this->settings->create_accounts() ) {
			throw new SignInFailure( 'no_account', 'no_account', $args );
		}

		return $this->create( $provider, $claims, $id, $email );
	}

	/**
	 * The person linked to a stable ID, or null.
	 *
	 * @param string $provider Provider key.
	 * @param string $id       Stable ID.
	 */
	public function find( string $provider, string $id ): ?WP_User {
		if ( '' === $id || ! isset( self::META_KEYS[ $provider ] ) ) {
			return null;
		}
		$users = get_users(
			array(
				'meta_key'   => self::META_KEYS[ $provider ], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- indexed lookup key (auth.md §3.3).
				'meta_value' => $id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- see above.
				'number'     => 1,
				'blog_id'    => 0,
			)
		);
		$user  = $users[0] ?? null;

		return $user instanceof WP_User ? $user : null;
	}

	/**
	 * Whether a person can't be linked by email: Administrators, sign-in managers, the emergency
	 * admin and people single sign-on links.
	 *
	 * @param WP_User $user The person.
	 */
	public function protected_account( WP_User $user ): bool {
		if ( in_array( 'administrator', (array) $user->roles, true ) || user_can( $user, 'eorb_manage_sign_in' ) ) {
			return true;
		}
		if ( $this->settings->emergency_admin_id() === $user->ID ) {
			return true;
		}

		return '' !== (string) get_user_meta( $user->ID, 'eorb_identity_links', true );
	}

	/**
	 * Link a provider account.
	 *
	 * @param WP_User  $user     The person.
	 * @param Provider $provider Provider.
	 * @param string   $id       Stable ID.
	 * @param string   $email    Provider email.
	 * @param bool     $notify   Email the person ("Google is now a way to sign in").
	 */
	public function link( WP_User $user, Provider $provider, string $id, string $email, bool $notify ): void {
		$key = $provider->key();
		update_user_meta( $user->ID, self::META_KEYS[ $key ], $id );

		$list   = array_values( array_filter( $this->identities( $user->ID ), static fn( array $row ): bool => $row['provider'] !== $key ) );
		$list[] = array(
			'provider'     => $key,
			'id'           => $id,
			'email'        => $email,
			'linked_at'    => Dates::now_utc(),
			'last_used_at' => null,
		);
		update_user_meta( $user->ID, self::META_IDENTITIES, $list );

		$this->events->log(
			'auth.identity_linked',
			array(
				'method'   => $key,
				'provider' => $key,
				'id_tail'  => substr( $id, -6 ),
			),
			$user->ID,
			$user->ID
		);

		/**
		 * After a Google or Microsoft account is linked (auth.md §14).
		 *
		 * @param WP_User $user     The person.
		 * @param string  $provider `google` or `microsoft`.
		 */
		do_action( 'eorb_auth_identity_linked', $user, $key );

		if ( $notify ) {
			AccountNotice::new_method( $user, $provider->name() );
		}
	}

	/**
	 * Unlink a provider.
	 *
	 * @param WP_User $user     The person.
	 * @param string  $provider Provider key.
	 * @param int     $by       Who.
	 */
	public function unlink( WP_User $user, string $provider, int $by ): void {
		if ( ! isset( self::META_KEYS[ $provider ] ) ) {
			return;
		}
		delete_user_meta( $user->ID, self::META_KEYS[ $provider ] );
		$list = array_values( array_filter( $this->identities( $user->ID ), static fn( array $row ): bool => $row['provider'] !== $provider ) );
		if ( array() === $list ) {
			delete_user_meta( $user->ID, self::META_IDENTITIES );
		} else {
			update_user_meta( $user->ID, self::META_IDENTITIES, $list );
		}
		$this->events->log(
			'auth.identity_unlinked',
			array(
				'method'   => $provider,
				'provider' => $provider,
				'by'       => $by,
			),
			$by,
			$user->ID
		);
	}

	/**
	 * The person's linked providers.
	 *
	 * @param int $user_id User ID.
	 * @return list<array{provider: string, id: string, email: string, linked_at: string, last_used_at: string|null}>
	 */
	public function identities( int $user_id ): array {
		$stored = get_user_meta( $user_id, self::META_IDENTITIES, true );
		$out    = array();
		foreach ( is_array( $stored ) ? $stored : array() as $row ) {
			if ( is_array( $row ) && isset( $row['provider'], $row['id'] ) && isset( self::META_KEYS[ $row['provider'] ] ) ) {
				$out[] = array(
					'provider'     => (string) $row['provider'],
					'id'           => (string) $row['id'],
					'email'        => (string) ( $row['email'] ?? '' ),
					'linked_at'    => (string) ( $row['linked_at'] ?? '' ),
					'last_used_at' => isset( $row['last_used_at'] ) && is_string( $row['last_used_at'] ) ? $row['last_used_at'] : null,
				);
			}
		}

		return $out;
	}

	/**
	 * Record the last use.
	 *
	 * @param WP_User $user     The person.
	 * @param string  $provider Provider key.
	 * @param string  $id       Stable ID.
	 */
	private function touch( WP_User $user, string $provider, string $id ): void {
		$list    = $this->identities( $user->ID );
		$found   = false;
		$changed = array();
		foreach ( $list as $row ) {
			if ( $row['provider'] === $provider ) {
				$row['last_used_at'] = Dates::now_utc();
				$found               = true;
			}
			$changed[] = $row;
		}
		if ( ! $found ) {
			$changed[] = array(
				'provider'     => $provider,
				'id'           => $id,
				'email'        => '',
				'linked_at'    => Dates::now_utc(),
				'last_used_at' => Dates::now_utc(),
			);
		}
		update_user_meta( $user->ID, self::META_IDENTITIES, $changed );
	}

	/**
	 * Create an account on first sign-in (EO-AUTH-013): always a Subscriber, who can only read. An
	 * administrator gives a role in Users, or invites the person with one first (R999).
	 *
	 * @param Provider             $provider Provider.
	 * @param array<string, mixed> $claims   Claims.
	 * @param string               $id       Stable ID.
	 * @param string               $email    Email.
	 * @throws SignInFailure `provider_error` when WordPress refuses.
	 */
	private function create( Provider $provider, array $claims, string $id, string $email ): WP_User {
		$base  = sanitize_user( strtolower( (string) strstr( $email, '@', true ) ), true );
		$base  = '' === $base ? 'user' : substr( $base, 0, 50 );
		$login = $base;
		$n     = 2;
		while ( username_exists( $login ) ) {
			$login = $base . $n;
			++$n;
		}

		$role  = null === get_role( self::NEW_ACCOUNT_ROLE ) ? '' : self::NEW_ACCOUNT_ROLE;
		$names = $provider->names( $claims );
		$new   = wp_insert_user(
			array(
				'user_login'   => $login,
				'user_email'   => $email,
				'user_pass'    => wp_generate_password( 64, true, true ),
				'first_name'   => $names['first'],
				'last_name'    => $names['last'],
				'display_name' => '' === $names['display'] ? $login : $names['display'],
				'role'         => $role,
			)
		);
		if ( ! is_int( $new ) ) {
			throw new SignInFailure( 'provider_error', 'provider_error', array(), 'insert user' );
		}
		$user = get_userdata( $new );
		if ( ! $user instanceof WP_User ) {
			throw new SignInFailure( 'provider_error', 'provider_error', array(), 'insert user' );
		}

		update_user_meta( $user->ID, self::META_NO_PASSWORD, 1 );
		$this->link( $user, $provider, $id, $email, false );
		$this->events->log(
			'auth.user_created',
			array(
				'method'   => $provider->key(),
				'provider' => $provider->key(),
				'role'     => $role,
			),
			0,
			$user->ID
		);

		/**
		 * After an account is created on first sign-in (auth.md §14).
		 *
		 * @param WP_User $user     The new person.
		 * @param string  $provider `google` or `microsoft`.
		 */
		do_action( 'eorb_auth_user_created', $user, $provider->key() );

		return $user;
	}
}
