<?php
/**
 * A "Continue with …" provider (auth.md §3.2).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Social;

use EditorialOrbit\Modules\SignIn\Oidc\SignInFailure;

defined( 'ABSPATH' ) || exit;

/**
 * What differs between Google and Microsoft: discovery address, issuer rule, the stable ID used to
 * link accounts, when the email address can be trusted and how errors read.
 */
interface Provider {

	/**
	 * Key: `google` or `microsoft`.
	 */
	public function key(): string;

	/**
	 * Name people see: `Google` or `Microsoft`.
	 */
	public function name(): string;

	/**
	 * Whether the client ID and secret are there.
	 */
	public function configured(): bool;

	/**
	 * Whether the method is switched on and set up.
	 */
	public function enabled(): bool;

	/**
	 * Client ID.
	 */
	public function client_id(): string;

	/**
	 * Client secret (plain, never logged).
	 */
	public function client_secret(): string;

	/**
	 * Discovery document address.
	 */
	public function discovery_url(): string;

	/**
	 * Extra authorize parameters.
	 *
	 * @return array<string, string>
	 */
	public function authorize_params(): array;

	/**
	 * Whether the token's issuer is right.
	 *
	 * @param array<string, mixed> $claims Claims.
	 */
	public function issuer_ok( array $claims ): bool;

	/**
	 * Message code when the issuer is wrong (`provider_error`, or `not_in_org` for another tenant).
	 *
	 * @param array<string, mixed> $claims Claims.
	 */
	public function issuer_reason( array $claims ): string;

	/**
	 * The stable ID accounts are linked by (Google `sub`, Microsoft `tid:oid`), or ''.
	 *
	 * @param array<string, mixed> $claims Claims.
	 */
	public function stable_id( array $claims ): string;

	/**
	 * The email address (lower-case), or ''.
	 *
	 * @param array<string, mixed> $claims Claims.
	 */
	public function email( array $claims ): string;

	/**
	 * Whether the provider vouches for the email (may link by email or create).
	 *
	 * @param array<string, mixed> $claims Claims.
	 */
	public function email_trusted( array $claims ): bool;

	/**
	 * Whether an untrusted email refuses every sign-in (Google) or only linking by email (Microsoft).
	 */
	public function needs_trusted_email(): bool;

	/**
	 * Domain checks beyond the email's own (Google `hd`); true when fine.
	 *
	 * @param array<string, mixed> $claims Claims.
	 * @param string               $domain The email's domain.
	 */
	public function domain_claims_ok( array $claims, string $domain ): bool;

	/**
	 * Display name for a new account.
	 *
	 * @param array<string, mixed> $claims Claims.
	 * @return array{first: string, last: string, display: string}
	 */
	public function names( array $claims ): array;

	/**
	 * A provider error (`?error=` on the return, or the token response) as a failure.
	 *
	 * @param string $error       Error code.
	 * @param string $description Error description.
	 */
	public function map_error( string $error, string $description ): SignInFailure;
}
