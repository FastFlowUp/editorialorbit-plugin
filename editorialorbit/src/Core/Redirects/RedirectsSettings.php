<?php
/**
 * `eorb_settings_redirects` (settings-schema.md §12f, EO-CORE-022).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Redirects;

use EditorialOrbit\Core\Rest\RestError;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as REST JSON.

/**
 * Two settings: whether a changed published address makes a redirect by itself (on by
 * default), and the other hosts a redirect may send people to (none by default; only an
 * administrator with `eorb_manage_settings` changes this list, R907).
 */
final class RedirectsSettings {

	public const OPTION    = 'eorb_settings_redirects';
	public const MAX_HOSTS = 50;

	/**
	 * The saved values with defaults.
	 *
	 * @return array{auto_redirects: bool, allowed_hosts: list<string>}
	 */
	public function get(): array {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();

		$hosts = array();
		foreach ( is_array( $saved['allowed_hosts'] ?? null ) ? $saved['allowed_hosts'] : array() as $host ) {
			$host = self::clean_host( is_string( $host ) ? $host : '' );
			if ( null !== $host ) {
				$hosts[] = $host;
			}
		}

		return array(
			'auto_redirects' => (bool) ( $saved['auto_redirects'] ?? true ),
			'allowed_hosts'  => array_values( array_unique( $hosts ) ),
		);
	}

	/**
	 * Whether changed published addresses make redirects.
	 */
	public function auto_redirects(): bool {
		/**
		 * Filters whether a changed published address makes a redirect (EO-CORE-022).
		 *
		 * @param bool $enabled The saved setting.
		 */
		return (bool) apply_filters( 'eorb_redirects_auto', $this->get()['auto_redirects'] );
	}

	/**
	 * Whether redirects may send people to this host.
	 *
	 * @param string $host Host.
	 */
	public function host_allowed( string $host ): bool {
		$host = self::clean_host( $host );

		return null !== $host && in_array( $host, $this->allowed_hosts(), true );
	}

	/**
	 * The allowed other hosts, through `eorb_redirects_allowed_hosts`.
	 *
	 * @return list<string>
	 */
	public function allowed_hosts(): array {
		/**
		 * Filters the hosts other than this site that redirects may point to.
		 *
		 * @param list<string> $hosts Hosts, lower case.
		 */
		$hosts = self::untrusted( apply_filters( 'eorb_redirects_allowed_hosts', $this->get()['allowed_hosts'] ) );
		$clean = array();
		foreach ( is_array( $hosts ) ? $hosts : array() as $host ) {
			$host = is_string( $host ) ? self::clean_host( $host ) : null;
			if ( null !== $host ) {
				$clean[] = $host;
			}
		}

		return array_values( array_unique( $clean ) );
	}

	/**
	 * A filtered value as untyped: other plugins' callbacks can return anything.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function untrusted( $value ) {
		return $value;
	}

	/**
	 * Save some of the settings.
	 *
	 * @param array<string, mixed> $values `auto_redirects?`, `allowed_hosts?`.
	 * @return array{auto_redirects: bool, allowed_hosts: list<string>}
	 * @throws RestError `400 rest_invalid_param` with the field's message.
	 */
	public function save( array $values ): array {
		$current = $this->get();

		if ( array_key_exists( 'auto_redirects', $values ) ) {
			$current['auto_redirects'] = (bool) $values['auto_redirects'];
		}

		if ( array_key_exists( 'allowed_hosts', $values ) ) {
			$list = $values['allowed_hosts'];
			if ( is_string( $list ) ) {
				$list = preg_split( '/[\s,]+/', $list );
			}
			$hosts = array();
			foreach ( is_array( $list ) ? $list : array() as $host ) {
				$raw = trim( is_string( $host ) ? $host : '' );
				if ( '' === $raw ) {
					continue;
				}
				$clean = self::clean_host( $raw );
				if ( null === $clean ) {
					throw new RestError(
						'rest_invalid_param',
						/* translators: %s: what was typed. */
						sprintf( __( '“%s” isn’t a host name. Type only the host, like example.com.', 'editorialorbit' ), $raw ),
						400,
						array( 'params' => array( 'allowed_hosts' => __( 'Type host names only, like example.com.', 'editorialorbit' ) ) )
					);
				}
				$hosts[] = $clean;
			}
			$hosts = array_values( array_unique( $hosts ) );
			if ( count( $hosts ) > self::MAX_HOSTS ) {
				throw new RestError( 'rest_invalid_param', __( 'Add at most 50 hosts.', 'editorialorbit' ), 400, array( 'params' => array( 'allowed_hosts' => __( 'Add at most 50 hosts.', 'editorialorbit' ) ) ) );
			}
			$current['allowed_hosts'] = $hosts;
		}

		update_option( self::OPTION, $current, false );

		return $this->get();
	}

	/**
	 * A host in lower case, or null when it isn't one (`example.com`, `news.example.co.uk`,
	 * `localhost:8080`). A pasted address keeps only its host.
	 *
	 * @param string $host Host or address.
	 */
	public static function clean_host( string $host ): ?string {
		$host = strtolower( trim( $host ) );
		if ( str_contains( $host, '://' ) ) {
			$parsed = wp_parse_url( $host );
			$host   = is_array( $parsed ) ? (string) ( $parsed['host'] ?? '' ) . ( isset( $parsed['port'] ) ? ':' . $parsed['port'] : '' ) : '';
		}
		$host = rtrim( $host, '/.' );

		if ( '' === $host || strlen( $host ) > 253 ) {
			return null;
		}

		return 1 === preg_match( '/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*(:\d{1,5})?$/', $host ) ? $host : null;
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
