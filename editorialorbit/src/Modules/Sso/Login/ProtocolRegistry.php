<?php
/**
 * How each protocol starts a sign-in (filled by SamlModule and OidcModule).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Login;

use EditorialOrbit\Modules\Sso\Connections\Connection;

defined( 'ABSPATH' ) || exit;

/**
 * A starter is `fn( Connection $connection, array $relay, bool $force_authn ): void` and never
 * returns (it redirects to the provider through the Responder). `$relay` is the RelayState
 * payload (`c` slug, `r` redirect, `t` test ID, `p` passive: sign in only when the provider
 * can without a prompt, EO-SSO-018); `$force_authn` is true for test sign-in.
 */
class ProtocolRegistry {

	/**
	 * Starters by protocol.
	 *
	 * @var array<string, callable>
	 */
	private array $starters = array();

	/**
	 * Add a starter.
	 *
	 * @param string   $protocol `saml` or `oidc`.
	 * @param callable $starter  Starter.
	 */
	public function add_starter( string $protocol, callable $starter ): void {
		$this->starters[ $protocol ] = $starter;
	}

	/**
	 * Start a sign-in.
	 *
	 * @param Connection           $connection  Connection.
	 * @param array<string, mixed> $relay       RelayState payload.
	 * @param bool                 $force_authn Ask the provider to sign in again (test).
	 * @return bool False when the protocol has no starter.
	 */
	public function start( Connection $connection, array $relay, bool $force_authn = false ): bool {
		$starter = $this->starters[ $connection->protocol() ] ?? null;
		if ( null === $starter ) {
			return false;
		}
		$starter( $connection, $relay, $force_authn );

		return true;
	}
}
