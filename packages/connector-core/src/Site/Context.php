<?php
/**
 * State of the signed request being served.
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Site;

use EditorialOrbit\ConnectorCore\Crypto\KeyPair;

defined( 'ABSPATH' ) || exit;

/**
 * Set once a main-site request verifies: the site's keys (kept so the answer can still be signed
 * after a revoke deleted them), the request's nonce and route. While it is set, edits come from
 * the connector, so WebhookDispatcher sends nothing for them (EO-HUB-004).
 */
final class Context {

	/**
	 * Site keys used to sign the answer.
	 *
	 * @var KeyPair|null
	 */
	private static ?KeyPair $keys = null;

	/**
	 * The request's nonce.
	 *
	 * @var string
	 */
	private static string $nonce = '';

	/**
	 * The request's route.
	 *
	 * @var string
	 */
	private static string $route = '';

	/**
	 * Nesting depth of connector work outside a REST request (jobs, tests).
	 *
	 * @var int
	 */
	private static int $quiet = 0;

	/**
	 * A verified request starts.
	 *
	 * @param KeyPair $keys  Site keys.
	 * @param string  $nonce Request nonce.
	 * @param string  $route Request route.
	 */
	public static function begin( KeyPair $keys, string $nonce, string $route ): void {
		self::$keys  = $keys;
		self::$nonce = $nonce;
		self::$route = $route;
	}

	/**
	 * The request is answered.
	 */
	public static function end(): void {
		self::$keys  = null;
		self::$nonce = '';
		self::$route = '';
	}

	/**
	 * Whether a verified main-site request is being served for this route.
	 *
	 * @param string $route Route.
	 */
	public static function serving( string $route ): bool {
		return null !== self::$keys && self::$route === $route;
	}

	/**
	 * Keys to sign the answer with.
	 */
	public static function keys(): ?KeyPair {
		return self::$keys;
	}

	/**
	 * Nonce of the request being served.
	 */
	public static function nonce(): string {
		return self::$nonce;
	}

	/**
	 * Run work that must not raise webhooks (a connector request, a preview, a resolve).
	 *
	 * @template T
	 * @param callable(): T $work Work.
	 * @return T
	 */
	public static function quietly( callable $work ): mixed {
		++self::$quiet;
		try {
			return $work();
		} finally {
			--self::$quiet;
		}
	}

	/**
	 * Whether edits now come from the connector itself.
	 */
	public static function is_connector_edit(): bool {
		return self::$quiet > 0 || null !== self::$keys;
	}
}
