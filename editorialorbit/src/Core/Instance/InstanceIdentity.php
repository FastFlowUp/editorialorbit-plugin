<?php
/**
 * Who this install is: the address key and the environment (EO-CORE-017, instances.md §1–§2).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Instance;

use Closure;

defined( 'ABSPATH' ) || exit;

/**
 * Pure rules, no storage. normalise() is the identity key CloneGuard, connector-core's
 * `Identity` and the license server all compare (R64d): no scheme, no leading `www.`, no
 * default port, no trailing slashes, query or fragment. current_environment() is
 * `wp_get_environment_type()`, with a `production` value turned into `staging` on a known
 * staging host and into `local` on a local host. connector-core runs the same rules
 * (`Identity::environment()`); the shared vectors keep them equal (TC-CORE-018t).
 */
class InstanceIdentity {

	/**
	 * Environments, in wp_get_environment_type() order.
	 *
	 * @var list<string>
	 */
	public const ENVIRONMENTS = array( 'production', 'staging', 'development', 'local' );

	/**
	 * The wp-config switch: `false` turns clone protection off (EO-CORE-018).
	 */
	public const CHECK_CONSTANT = 'EORB_INSTANCE_CHECK';

	/**
	 * The wp-config comma list of extra staging hosts (patterns allowed).
	 */
	public const STAGING_CONSTANT = 'EORB_STAGING_DOMAINS';

	/**
	 * Built-in staging host patterns (instances.md §2). `*` matches one or more characters.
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
	 * Local hosts: always `local`, never counted by the license server (R64b).
	 *
	 * @var list<string>
	 */
	public const LOCAL_PATTERNS = array( 'localhost', '127.0.0.1', '*.local', '*.test', '*.localhost', '*.ddev.site', '*.lndo.site' );

	/**
	 * Reads a constant: `fn( string $name ): mixed`, null when undefined.
	 *
	 * @var Closure
	 */
	private Closure $constant;

	/**
	 * `fn(): string` this site's address (`home_url()`).
	 *
	 * @var Closure
	 */
	private Closure $home;

	/**
	 * `fn(): array` the network defaults (empty off multisite).
	 *
	 * @var Closure
	 */
	private Closure $network;

	/**
	 * Build the rules.
	 *
	 * @param Closure|null $constant `fn( string $name ): mixed` (tests).
	 * @param Closure|null $home     `fn(): string` the current address (tests).
	 * @param Closure|null $network  `fn(): array` the network defaults (tests).
	 */
	public function __construct( ?Closure $constant = null, ?Closure $home = null, ?Closure $network = null ) {
		$this->constant = $constant ?? static fn( string $name ) => defined( $name ) ? constant( $name ) : null;
		$this->home     = $home ?? static fn(): string => (string) home_url();
		$this->network  = $network ?? static fn(): array => NetworkDefaults::get();
	}

	/**
	 * The identity key of an address (R64d, instances.md §1.1).
	 *
	 * @param string $url Address.
	 */
	public static function normalise( string $url ): string {
		$parts = self::parts( $url, true );

		return $parts['host'] . $parts['port'] . $parts['path'];
	}

	/**
	 * The recorded form of an address: lower-case scheme and host, default port dropped,
	 * trailing slashes, query and fragment removed; a `www.` is kept (shown in the UI).
	 *
	 * @param string $url Address.
	 */
	public static function display( string $url ): string {
		$parts = self::parts( $url, false );

		return ( '' === $parts['scheme'] ? 'https' : $parts['scheme'] ) . '://' . $parts['host'] . $parts['port'] . $parts['path'];
	}

	/**
	 * An address without its scheme, for short copy ("lumen.com", "lumen.com/news").
	 *
	 * @param string $url Address.
	 */
	public static function short( string $url ): string {
		$parts = self::parts( $url, false );

		return $parts['host'] . $parts['port'] . $parts['path'];
	}

	/**
	 * Whether two addresses are the same instance.
	 *
	 * @param string $a Address.
	 * @param string $b Address.
	 */
	public static function same( string $a, string $b ): bool {
		return self::normalise( $a ) === self::normalise( $b );
	}

	/**
	 * This site's address in its recorded form.
	 */
	public function current_url(): string {
		return self::display( ( $this->home )() );
	}

	/**
	 * This site's identity key.
	 */
	public function current_key(): string {
		return self::normalise( ( $this->home )() );
	}

	/**
	 * The detected environment for an address (instances.md §2, steps 1–2). Step 3 (a
	 * recorded "Use as staging") is InstanceService's; the `eorb_instance_environment`
	 * filter has the last word there.
	 *
	 * @param string|null $url Address; this site's when null.
	 */
	public function detect( ?string $url = null ): string {
		$host = self::host( $url ?? ( $this->home )() );

		$forced = $this->forced();
		if ( null !== $forced ) {
			return $forced;
		}

		$type = $this->environment_type();
		if ( 'production' !== $type ) {
			return $type;
		}

		foreach ( self::LOCAL_PATTERNS as $pattern ) {
			if ( self::matches( $host, $pattern ) ) {
				return 'local';
			}
		}

		foreach ( $this->staging_patterns() as $pattern ) {
			if ( self::matches( $host, $pattern ) ) {
				return 'staging';
			}
		}

		return 'production';
	}

	/**
	 * Staging patterns: built in, `EORB_STAGING_DOMAINS`, the network's list, then the
	 * `eorb_staging_domain_patterns` filter.
	 *
	 * @return list<string>
	 */
	public function staging_patterns(): array {
		$patterns = self::STAGING_PATTERNS;

		$constant = ( $this->constant )( self::STAGING_CONSTANT );
		if ( is_string( $constant ) ) {
			$patterns = array_merge( $patterns, self::split_hosts( $constant ) );
		}

		$network = ( $this->network )();
		if ( isset( $network['staging_domains'] ) && is_array( $network['staging_domains'] ) ) {
			$patterns = array_merge( $patterns, array_values( array_filter( $network['staging_domains'], 'is_string' ) ) );
		}

		/**
		 * Filters the host patterns that make a `production` site count as `staging`.
		 *
		 * @param string[] $patterns Patterns; `*` matches one or more characters.
		 */
		$patterns = apply_filters( 'eorb_staging_domain_patterns', $patterns );

		return array_values( array_unique( array_map( 'strtolower', array_filter( (array) $patterns, 'is_string' ) ) ) );
	}

	/**
	 * Whether clone protection is on (`EORB_INSTANCE_CHECK` isn't false).
	 */
	public function check_enabled(): bool {
		$value = ( $this->constant )( self::CHECK_CONSTANT );

		return null === $value || false !== filter_var( $value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
	}

	/**
	 * Whether a host matches a pattern (`*` = one or more characters, case-insensitive).
	 *
	 * @param string $host    Host, lower case.
	 * @param string $pattern Pattern.
	 */
	public static function matches( string $host, string $pattern ): bool {
		$pattern = strtolower( trim( $pattern ) );
		if ( '' === $pattern || '' === $host ) {
			return false;
		}

		$regex = '/^' . str_replace( '\*', '.+', preg_quote( $pattern, '/' ) ) . '$/';

		return 1 === preg_match( $regex, $host );
	}

	/**
	 * Hosts from a comma list (`EORB_STAGING_DOMAINS`).
	 *
	 * @param string $hosts_list Comma list.
	 * @return list<string>
	 */
	public static function split_hosts( string $hosts_list ): array {
		$hosts = array();
		foreach ( explode( ',', $hosts_list ) as $host ) {
			$host = strtolower( trim( $host ) );
			if ( '' !== $host && 1 === preg_match( '/^[a-z0-9*.:-]+$/', $host ) ) {
				$hosts[] = $host;
			}
		}

		return $hosts;
	}

	/**
	 * The lower-case host of an address, without port.
	 *
	 * @param string $url Address.
	 */
	public static function host( string $url ): string {
		return self::parts( $url, true )['host'];
	}

	/**
	 * Step 1: `wp_get_environment_type()`, or the network's default environment when the
	 * site sets none (no `WP_ENVIRONMENT_TYPE` constant or variable, EO-CORE-021).
	 */
	private function environment_type(): string {
		$set = null !== ( $this->constant )( 'WP_ENVIRONMENT_TYPE' ) || false !== getenv( 'WP_ENVIRONMENT_TYPE' );
		if ( ! $set ) {
			$network = ( $this->network )();
			$default = isset( $network['default_environment'] ) && is_string( $network['default_environment'] ) ? $network['default_environment'] : '';
			if ( in_array( $default, self::ENVIRONMENTS, true ) ) {
				return $default;
			}
		}

		$type = function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production';

		return in_array( $type, self::ENVIRONMENTS, true ) ? $type : 'production';
	}

	/**
	 * Test-only `EORB_TEST_FORCE_ENVIRONMENT`, honoured with `EORB_TEST_MOCKS` on a `local`
	 * environment type (settings-schema.md constants, R64g).
	 */
	private function forced(): ?string {
		$forced = ( $this->constant )( 'EORB_TEST_FORCE_ENVIRONMENT' );
		if ( ! is_string( $forced ) || ! in_array( $forced, self::ENVIRONMENTS, true ) ) {
			return null;
		}
		if ( true !== ( $this->constant )( 'EORB_TEST_MOCKS' ) || ! function_exists( 'wp_get_environment_type' ) || 'local' !== wp_get_environment_type() ) {
			return null;
		}

		return $forced;
	}

	/**
	 * Split an address into its compared parts.
	 *
	 * @param string $url       Address.
	 * @param bool   $strip_www Whether a leading `www.` is dropped (the identity key).
	 * @return array{scheme: string, host: string, port: string, path: string}
	 */
	private static function parts( string $url, bool $strip_www ): array {
		$url    = trim( $url );
		$scheme = '';
		if ( 1 === preg_match( '#^([a-z][a-z0-9+.-]*)://#i', $url, $match ) ) {
			$scheme = strtolower( $match[1] );
			$url    = substr( $url, strlen( $match[0] ) );
		}
		$url = (string) preg_replace( '/[?#].*$/s', '', $url );

		$slash = strpos( $url, '/' );
		$auth  = false === $slash ? $url : substr( $url, 0, $slash );
		$path  = false === $slash ? '' : substr( $url, $slash );

		$at = strrpos( $auth, '@' );
		if ( false !== $at ) {
			$auth = substr( $auth, $at + 1 );
		}

		$host = strtolower( $auth );
		$port = '';
		if ( 1 === preg_match( '/^(.*):(\d+)$/', $host, $match ) ) {
			$host = $match[1];
			$port = ':' . $match[2];
		}
		if ( in_array( $port, array( ':80', ':443' ), true ) ) {
			$port = '';
		}
		if ( $strip_www && 0 === strpos( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}

		$path = rtrim( $path, '/' );

		return array(
			'scheme' => $scheme,
			'host'   => $host,
			'port'   => $port,
			'path'   => $path,
		);
	}
}
