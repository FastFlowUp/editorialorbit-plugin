<?php
/**
 * Continue with Google (auth.md §3.2, EO-AUTH-010).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Social;

defined( 'ABSPATH' ) || exit;

/**
 * Issuer `https://accounts.google.com` (or without the scheme), stable ID `sub`, email trusted only
 * with `email_verified === true`, and a Workspace `hd` claim must match the email's domain.
 */
class GoogleProvider extends BaseProvider {

	/**
	 * Discovery document.
	 */
	public const DISCOVERY = 'https://accounts.google.com/.well-known/openid-configuration';

	/**
	 * `google`.
	 */
	public function key(): string {
		return 'google';
	}

	/**
	 * `Google`.
	 */
	public function name(): string {
		return 'Google';
	}

	/**
	 * Discovery address (filterable for the e2e Keycloak realm).
	 */
	public function discovery_url(): string {
		/**
		 * The discovery address of a sign-in provider (tests point it at a stand-in).
		 *
		 * @param string $url      Address.
		 * @param string $provider `google` or `microsoft`.
		 */
		return (string) apply_filters( 'eorb_auth_discovery_url', self::DISCOVERY, 'google' );
	}

	/**
	 * No extra parameters.
	 *
	 * @return array<string, string>
	 */
	public function authorize_params(): array {
		return array();
	}

	/**
	 * Issuer rule.
	 *
	 * @param array<string, mixed> $claims Claims.
	 */
	public function issuer_ok( array $claims ): bool {
		$issuers = (array) apply_filters( 'eorb_auth_google_issuers', array( 'https://accounts.google.com', 'accounts.google.com' ) );

		return isset( $claims['iss'] ) && in_array( $claims['iss'], $issuers, true );
	}

	/**
	 * Always a provider error.
	 *
	 * @param array<string, mixed> $claims Claims.
	 */
	public function issuer_reason( array $claims ): string {
		unset( $claims );

		return 'provider_error';
	}

	/**
	 * `sub`.
	 *
	 * @param array<string, mixed> $claims Claims.
	 */
	public function stable_id( array $claims ): string {
		return isset( $claims['sub'] ) && is_string( $claims['sub'] ) ? $claims['sub'] : '';
	}

	/**
	 * `email_verified === true` (Google sends a boolean; some stand-ins send "true").
	 *
	 * @param array<string, mixed> $claims Claims.
	 */
	public function email_trusted( array $claims ): bool {
		$verified = $claims['email_verified'] ?? false;

		return true === $verified || 'true' === $verified;
	}

	/**
	 * Google refuses every sign-in with an unverified email (EO-AUTH-010).
	 */
	public function needs_trusted_email(): bool {
		return true;
	}

	/**
	 * `hd`, when present, must be the email's domain.
	 *
	 * @param array<string, mixed> $claims Claims.
	 * @param string               $domain The email's domain.
	 */
	public function domain_claims_ok( array $claims, string $domain ): bool {
		if ( ! isset( $claims['hd'] ) || ! is_string( $claims['hd'] ) || '' === $claims['hd'] ) {
			return true;
		}

		return strtolower( $claims['hd'] ) === $domain;
	}
}
