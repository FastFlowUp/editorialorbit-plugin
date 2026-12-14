<?php
/**
 * A connected site's identity and the clone rule (connector-protocol.md §2, EO-HUB-017).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore;

use EditorialOrbit\ConnectorCore\Signing\Headers;
use EditorialOrbit\ConnectorCore\Signing\SignatureError;

defined( 'ABSPATH' ) || exit;

/**
 * The site generates `site_uuid` at pairing and sends it with its address (`home_url()`) on every
 * signed request and answer (`X-EO-Site-UUID`, `X-EO-Site-Url`; webhooks also carry both in the
 * signed body). The main site compares the address with `eorb_sites.url` for that UUID: a copy
 * of the site's database at another address (a staging clone) is refused with
 * `401 eorb_site_url_changed` and must pair as a new site. Addresses compare by
 * `normalise()`, the identity key the full plugin's `InstanceIdentity` uses too (R64d).
 * environment() is the shared environment rule (instances.md §2, M2-T50).
 */
final class Identity {

	/**
	 * Environments, in `wp_get_environment_type()` order.
	 *
	 * @var list<string>
	 */
	public const ENVIRONMENTS = array( 'production', 'staging', 'development', 'local' );

	/**
	 * Built-in staging host patterns (instances.md §2); the same list as the full plugin's
	 * `InstanceIdentity::STAGING_PATTERNS`, kept equal by the shared vectors.
	 *
	 * @var list<string>
	 */
	public const STAGING_PATTERNS = array(
		'staging.*',
		'*.staging.*',
		'stage.*',
		'dev.*',
		'*.wpengine.com',
		'*.wpenginepowered.com',
		'*.kinsta.cloud',
		'*.flywheelstaging.com',
		'dev-*.pantheonsite.io',
		'test-*.pantheonsite.io',
		'*.wpcomstaging.com',
		'*.instawp.xyz',
		'*.tastewp.com',
		'*.cloudwaysapps.com',
		'*.myftpupload.com',
	);

	/**
	 * Local hosts: always `local` (R64b).
	 *
	 * @var list<string>
	 */
	public const LOCAL_PATTERNS = array( 'localhost', '127.0.0.1', '*.local', '*.test', '*.localhost', '*.ddev.site', '*.lndo.site' );

	/**
	 * The identity key of an address (R64d, instances.md §1.1): no scheme, lower-case host
	 * without a leading `www.`, no default port (`:80`, `:443`; others kept), the path kept
	 * without trailing slashes, no query or fragment.
	 *
	 * @param string $url Address.
	 */
	public static function normalise( string $url ): string {
		$url = trim( $url );
		$url = (string) preg_replace( '#^[a-z][a-z0-9+.-]*://#i', '', $url );
		$url = (string) preg_replace( '/[?#].*$/s', '', $url );

		$slash = strpos( $url, '/' );
		$host  = false === $slash ? $url : substr( $url, 0, $slash );
		$path  = false === $slash ? '' : substr( $url, $slash );

		$at = strrpos( $host, '@' );
		if ( false !== $at ) {
			$host = substr( $host, $at + 1 );
		}
		$host = strtolower( $host );
		$host = (string) preg_replace( '/:(80|443)$/', '', $host );
		$host = (string) preg_replace( '/^www\./', '', $host );

		return $host . rtrim( $path, '/' );
	}

	/**
	 * This site's environment, by the same rules as the full plugin's
	 * `InstanceIdentity::detect()` plus the `eorb_instance_environment` filter (instances.md §2):
	 * `wp_get_environment_type()`, with a `production` value turned into `local` on a local
	 * host and `staging` on a known staging host (`EORB_STAGING_DOMAINS` and the
	 * `eorb_staging_domain_patterns` filter add hosts).
	 *
	 * @param string|null $url     Address; `home_url()` when null.
	 * @param string|null $type    The environment type; `wp_get_environment_type()` when null.
	 * @param bool        $filters Whether this site's filters apply (false for another site's address).
	 */
	public static function environment( ?string $url = null, ?string $type = null, bool $filters = true ): string {
		$url  = $url ?? ( function_exists( 'home_url' ) ? (string) home_url() : '' );
		$host = (string) preg_replace( '/:\d+$/', '', explode( '/', self::normalise( $url ) )[0] );
		$type = $type ?? ( function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production' );
		$env  = in_array( $type, self::ENVIRONMENTS, true ) ? $type : 'production';

		if ( 'production' === $env ) {
			if ( self::host_matches( $host, self::LOCAL_PATTERNS ) ) {
				$env = 'local';
			} elseif ( self::host_matches( $host, $filters ? self::staging_patterns() : self::STAGING_PATTERNS ) ) {
				$env = 'staging';
			}
		}

		if ( ! $filters || ! function_exists( 'apply_filters' ) ) {
			return $env;
		}

		/** This filter is documented in the full plugin's InstanceService (instances.md §9). */
		$filtered = apply_filters( 'eorb_instance_environment', $env, $host );

		return is_string( $filtered ) && in_array( $filtered, self::ENVIRONMENTS, true ) ? $filtered : $env;
	}

	/**
	 * Staging patterns: built in, `EORB_STAGING_DOMAINS`, then `eorb_staging_domain_patterns`.
	 *
	 * @return list<string>
	 */
	public static function staging_patterns(): array {
		$patterns = self::STAGING_PATTERNS;
		if ( defined( 'EORB_STAGING_DOMAINS' ) && is_string( constant( 'EORB_STAGING_DOMAINS' ) ) ) {
			foreach ( explode( ',', (string) constant( 'EORB_STAGING_DOMAINS' ) ) as $host ) {
				$host = strtolower( trim( $host ) );
				if ( '' !== $host ) {
					$patterns[] = $host;
				}
			}
		}
		if ( function_exists( 'apply_filters' ) ) {
			/** This filter is documented in the full plugin's InstanceIdentity (instances.md §9). */
			$patterns = (array) apply_filters( 'eorb_staging_domain_patterns', $patterns );
		}

		return array_values( array_filter( $patterns, 'is_string' ) );
	}

	/**
	 * Whether a host matches any pattern (`*` = one or more characters).
	 *
	 * @param string             $host     Host, lower case, no port.
	 * @param array<int, string> $patterns Patterns.
	 */
	public static function host_matches( string $host, array $patterns ): bool {
		foreach ( $patterns as $pattern ) {
			$pattern = strtolower( trim( $pattern ) );
			if ( '' !== $pattern && '' !== $host && 1 === preg_match( '/^' . str_replace( '\*', '.+', preg_quote( $pattern, '/' ) ) . '$/', $host ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a reported address differs from the registered one.
	 *
	 * @param string $registered Address the main site stored at pairing.
	 * @param string $reported   Address the site reports now.
	 */
	public static function url_changed( string $registered, string $reported ): bool {
		return self::normalise( $registered ) !== self::normalise( $reported );
	}

	/**
	 * The clone refusal (main site side).
	 */
	public static function clone_error(): SignatureError {
		return new SignatureError( SignatureError::URL_CHANGED, 401, "This site's URL changed; pair it again." );
	}

	/**
	 * Headers a site adds to what it signs.
	 *
	 * @param string $site_uuid Site UUID.
	 * @param string $home_url  `home_url()`.
	 * @return array<string, string>
	 */
	public static function headers( string $site_uuid, string $home_url ): array {
		return array(
			Headers::SITE_UUID => $site_uuid,
			Headers::SITE_URL  => $home_url,
		);
	}
}
