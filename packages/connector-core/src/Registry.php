<?php
/**
 * One active copy of connector-core per site (connector-protocol.md §1, EO-HUB-007).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore;

defined( 'ABSPATH' ) || exit;

/**
 * Every plugin that bundles the library (Pro, the Connector) calls `offer( $version, $boot,
 * $host )` while it loads. Each plugin's copy is prefixed by Strauss, so the copies share state
 * through one global (`$GLOBALS['eorb_connector_core']`), not a static property. At
 * `plugins_loaded` priority 30 the first copy to run picks the highest version, breaks ties in
 * favour of `editorialorbit-pro`, then the first offer, calls that one boot callable and records
 * the winner; every later call is a no-op. `booted()` tells the Connector plugin whether its own
 * copy runs ("EditorialOrbit already provides the connector").
 */
final class Registry {

	public const GLOBAL_KEY = 'eorb_connector_core';

	public const BOOT_PRIORITY = 30;

	public const PRO = 'editorialorbit-pro';

	/**
	 * Offer a copy.
	 *
	 * @param string   $version Library version of this copy (Version::VERSION).
	 * @param callable $boot    Boots this copy; called at most once, with no arguments.
	 * @param string   $host    Bundling plugin's slug.
	 */
	public static function offer( string $version, callable $boot, string $host ): void {
		$state = self::state();

		$state['offers'][] = array(
			'version' => $version,
			'boot'    => $boot,
			'host'    => $host,
		);

		$GLOBALS['eorb_connector_core'] = $state; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- our own prefixed global, shared by every bundled copy.

		if ( function_exists( 'add_action' ) && false === has_action( 'plugins_loaded', array( self::class, 'boot_winner' ) ) ) {
			add_action( 'plugins_loaded', array( self::class, 'boot_winner' ), self::BOOT_PRIORITY );
		}
	}

	/**
	 * Boot the winning copy (once per request).
	 */
	public static function boot_winner(): void {
		$state = self::state();
		if ( null !== $state['booted'] || array() === $state['offers'] ) {
			return;
		}

		$winner = self::winner( $state['offers'] );

		$state['booted'] = array(
			'version' => $winner['version'],
			'host'    => $winner['host'],
		);

		$GLOBALS['eorb_connector_core'] = $state; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- see offer().

		call_user_func( $winner['boot'] );
	}

	/**
	 * The copy that booted: `{version, host}`, or null before priority 30.
	 *
	 * @return array{version: string, host: string}|null
	 */
	public static function booted(): ?array {
		return self::state()['booted'];
	}

	/**
	 * The offers so far (version and host only).
	 *
	 * @return list<array{version: string, host: string}>
	 */
	public static function offers(): array {
		return array_map(
			static fn( array $offer ): array => array(
				'version' => $offer['version'],
				'host'    => $offer['host'],
			),
			self::state()['offers']
		);
	}

	/**
	 * Forget every offer (tests).
	 */
	public static function reset(): void {
		unset( $GLOBALS['eorb_connector_core'] );
	}

	/**
	 * Highest version; ties go to Pro, then to the earliest offer.
	 *
	 * @param non-empty-list<array{version: string, boot: callable, host: string}> $offers Offers.
	 * @return array{version: string, boot: callable, host: string}
	 */
	public static function winner( array $offers ): array {
		$best = $offers[0];
		foreach ( array_slice( $offers, 1 ) as $offer ) {
			$compare = version_compare( $offer['version'], $best['version'] );
			if ( $compare > 0 || ( 0 === $compare && self::PRO === $offer['host'] && self::PRO !== $best['host'] ) ) {
				$best = $offer;
			}
		}

		return $best;
	}

	/**
	 * The shared state.
	 *
	 * @return array{offers: list<array{version: string, boot: callable, host: string}>, booted: array{version: string, host: string}|null}
	 */
	private static function state(): array {
		$state = $GLOBALS['eorb_connector_core'] ?? null;
		if ( ! is_array( $state ) || ! isset( $state['offers'] ) || ! array_key_exists( 'booted', $state ) ) {
			$state = array(
				'offers' => array(),
				'booted' => null,
			);
		}

		/**
		 * The shared state.
		 *
		 * @var array{offers: list<array{version: string, boot: callable, host: string}>, booted: array{version: string, host: string}|null} $state
		 */
		return $state;
	}
}
