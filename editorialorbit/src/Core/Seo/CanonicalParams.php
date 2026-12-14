<?php
/**
 * Canonical URL query parameters: only the allowed ones stay (EO-WF-029, R42).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Seo;

use EditorialOrbit\Core\Settings\SettingsRepository;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * The allowed list is Settings › General › Publishing "Allowed canonical URL parameters"
 * (`eorb_settings_general.canonical_allowed_params`, default none), filtered by
 * `eorb_canonical_allowed_params`. Every other query parameter is removed from a canonical URL
 * and named, so the editor can say which ones went.
 */
class CanonicalParams {

	/**
	 * Settings.
	 *
	 * @var SettingsRepository|null
	 */
	private ?SettingsRepository $settings;

	/**
	 * Build the cleaner.
	 *
	 * @param SettingsRepository|null $settings Settings (none: nothing is allowed).
	 */
	public function __construct( ?SettingsRepository $settings = null ) {
		$this->settings = $settings;
	}

	/**
	 * The allowed parameter names, lower case.
	 *
	 * @return list<string>
	 */
	public function allowed(): array {
		$params = array();
		if ( null !== $this->settings ) {
			try {
				$stored = $this->settings->get( 'general', 'canonical_allowed_params' );
				$params = is_array( $stored ) ? $stored : array();
			} catch ( Throwable $error ) {
				$params = array();
			}
		}

		/**
		 * Filters the query parameters a canonical URL may keep (EO-WF-029).
		 *
		 * @param string[] $params Allowed parameter names (Settings › General › Publishing).
		 */
		$filtered = apply_filters( 'eorb_canonical_allowed_params', array_values( array_filter( $params, 'is_string' ) ) );

		$out = array();
		foreach ( is_array( $filtered ) ? $filtered : array() as $param ) { // @phpstan-ignore ternary.elseUnreachable (a filter may return anything)
			if ( is_string( $param ) && '' !== trim( $param ) ) {
				$out[] = strtolower( trim( $param ) );
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * Remove the query parameters that aren't allowed.
	 *
	 * @param string $url Canonical URL (already sanitized).
	 * @return array{url: string, removed: list<string>} The URL and the removed parameter names, in order.
	 */
	public function clean( string $url ): array {
		$query_at = strpos( $url, '?' );
		if ( false === $query_at ) {
			return array(
				'url'     => $url,
				'removed' => array(),
			);
		}

		$fragment = '';
		$hash_at  = strpos( $url, '#', $query_at );
		if ( false !== $hash_at ) {
			$fragment = substr( $url, $hash_at );
			$url      = substr( $url, 0, $hash_at );
		}

		$base    = substr( $url, 0, $query_at );
		$query   = substr( $url, $query_at + 1 );
		$allowed = $this->allowed();
		$kept    = array();
		$removed = array();

		foreach ( explode( '&', $query ) as $pair ) {
			if ( '' === $pair ) {
				continue;
			}
			$name = urldecode( explode( '=', $pair, 2 )[0] );
			if ( in_array( strtolower( $name ), $allowed, true ) ) {
				$kept[] = $pair;
			} elseif ( ! in_array( $name, $removed, true ) ) {
				$removed[] = $name;
			}
		}

		return array(
			'url'     => $base . ( array() === $kept ? '' : '?' . implode( '&', $kept ) ) . $fragment,
			'removed' => $removed,
		);
	}
}
