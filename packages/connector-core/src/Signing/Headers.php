<?php
/**
 * Header names of the connector protocol (connector-protocol.md §4).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Signing;

defined( 'ABSPATH' ) || exit;

/**
 * Names and a case-insensitive reader that accepts `X-EO-Nonce`, `x-eo-nonce` and WordPress's
 * `x_eo_nonce` forms.
 */
final class Headers {

	public const PROTOCOL  = 'X-EO-Protocol';
	public const KEY_ID    = 'X-EO-Key-Id';
	public const TIMESTAMP = 'X-EO-Timestamp';
	public const NONCE     = 'X-EO-Nonce';
	public const CONTENT   = 'X-EO-Content-SHA256';
	public const SIGNATURE = 'X-EO-Signature';

	/**
	 * Sent by a connected site on every signed request and response (clone rule, EO-HUB-017).
	 */
	public const SITE_UUID = 'X-EO-Site-UUID';
	public const SITE_URL  = 'X-EO-Site-Url';

	/**
	 * Sent by the main site: the lowest connector-core it accepts (EO-HUB-005). Informational, not signed.
	 */
	public const MIN_CONNECTOR_CORE = 'X-EO-Min-Connector-Core';

	/**
	 * The sender's environment (`production`, `staging`, `development`, `local`; EO-HUB-019).
	 * Signed through the canonical string's `env:` line whenever it is sent (instances.md §5).
	 */
	public const ENVIRONMENT = 'X-EO-Environment';

	/**
	 * The main site's install ID (EO-CORE-019, EO-HUB-020). Informational, not signed.
	 */
	public const INSTALL_ID = 'X-EO-Install-Id';

	/**
	 * The six headers every signed message carries.
	 *
	 * @var list<string>
	 */
	public const SIGNED = array( self::PROTOCOL, self::KEY_ID, self::TIMESTAMP, self::NONCE, self::CONTENT, self::SIGNATURE );

	/**
	 * Read one header from a name => value map, ignoring case and `-`/`_`.
	 *
	 * @param array<mixed> $headers Headers; values may be strings or lists of strings.
	 * @param string       $name    Header name.
	 */
	public static function get( array $headers, string $name ): ?string {
		$want = self::key( $name );
		foreach ( $headers as $key => $value ) {
			if ( ! is_string( $key ) || self::key( $key ) !== $want ) {
				continue;
			}
			if ( is_array( $value ) ) {
				$value = array_values( $value )[0] ?? null;
			}

			return is_scalar( $value ) ? trim( (string) $value ) : null;
		}

		return null;
	}

	/**
	 * Comparable form of a header name.
	 *
	 * @param string $name Name.
	 */
	private static function key( string $name ): string {
		return str_replace( '_', '-', strtolower( $name ) );
	}
}
