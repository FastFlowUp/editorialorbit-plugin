<?php
/**
 * Encryption at rest and derived keys for single sign-on (security.md §2).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Support;

use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\SecretBox;
use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * The OIDC client secret and the site's SAML private keys are stored encrypted with the plugin's
 * SecretBox (`eo1:`). Keyed hashes (provisioning keys, RelayState) use a key derived with HKDF
 * and a purpose string, so no key is ever stored.
 */
final class Keys {

	public const INFO_SCIM  = 'editorialorbit/scim/v1';
	public const INFO_RELAY = 'editorialorbit/sso-relay/v1';

	/**
	 * Whether values can be stored encrypted (strong salts or `EORB_ENCRYPTION_KEY`).
	 */
	public static function available(): bool {
		return null !== SecretBox::from_wordpress();
	}

	/**
	 * Encrypt.
	 *
	 * @param string $plain Plain value.
	 * @throws RuntimeException `eorb_weak_salts` when it can't be stored safely.
	 */
	public static function encrypt( string $plain ): string {
		$box = SecretBox::from_wordpress();
		if ( null === $box ) {
			throw new RuntimeException( 'eorb_weak_salts' );
		}

		return $box->encrypt( $plain );
	}

	/**
	 * Decrypt; null when empty or it no longer opens.
	 *
	 * @param string|null $stored Stored value.
	 */
	public static function decrypt( ?string $stored ): ?string {
		if ( null === $stored || '' === $stored ) {
			return null;
		}
		$box = SecretBox::from_wordpress();

		return null === $box ? null : $box->decrypt( $stored );
	}

	/**
	 * The last 4 characters of a stored encrypted value, or ''.
	 *
	 * @param string|null $stored Stored value.
	 */
	public static function last4( ?string $stored ): string {
		$plain = self::decrypt( $stored );

		return null === $plain ? '' : substr( $plain, -4 );
	}

	/**
	 * A 32-byte key for one purpose.
	 *
	 * @param string $info Purpose (`INFO_*`).
	 */
	public static function derived_key( string $info ): string {
		$material = '';
		if ( defined( 'EORB_ENCRYPTION_KEY' ) && is_string( constant( 'EORB_ENCRYPTION_KEY' ) ) ) {
			$material = (string) constant( 'EORB_ENCRYPTION_KEY' );
		}
		$material .= wp_salt( 'auth' ) . wp_salt( 'secure_auth' );

		return hash_hkdf( 'sha256', $material, 32, $info );
	}

	/**
	 * HMAC-SHA256 (hex) of a value with a purpose key.
	 *
	 * @param string $value Value.
	 * @param string $info  Purpose.
	 */
	public static function hmac( string $value, string $info ): string {
		return hash_hmac( 'sha256', $value, self::derived_key( $info ) );
	}
}
