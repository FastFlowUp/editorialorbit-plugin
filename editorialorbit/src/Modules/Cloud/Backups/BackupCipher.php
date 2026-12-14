<?php
/**
 * The backup file format and key (M8-T21, EO-CLD-030; security.md §2, R682).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Cloud\Backups;

use EditorialOrbit\Modules\Cloud\CloudSettings;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\SecretBox;
use RuntimeException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are fixed text, never HTML output.

/**
 * A backup is `EOB1` + the key's 16-hex fingerprint + a 24-byte nonce + XChaCha20-Poly1305 of the
 * gzipped JSON export, with `EOB1{fingerprint}` as additional data. The 32-byte key is made once,
 * kept in `eorb_cloud.backup_key` encrypted with the site's SecretBox (the WordPress salts or
 * `EORB_ENCRYPTION_KEY`), and never sent to the cloud, so the cloud can't read a backup. An
 * administrator can copy the key (Backups › Backup key) to restore on a rebuilt site.
 */
class BackupCipher {

	public const MAGIC = 'EOB1';

	/**
	 * Build it.
	 *
	 * @param CloudSettings $settings Settings.
	 */
	public function __construct( private CloudSettings $settings ) {
	}

	/**
	 * This site's backup key (32 bytes), made the first time.
	 *
	 * @throws RuntimeException When keys can't be stored (no unique salts).
	 */
	public function key(): string {
		$box = SecretBox::from_wordpress();
		if ( null === $box ) {
			throw new RuntimeException( 'This site can’t store keys safely. Add unique salts or EORB_ENCRYPTION_KEY to wp-config.php.' );
		}
		$stored = $this->settings->get( 'backup_key' );
		if ( is_string( $stored ) && '' !== $stored ) {
			$key = $box->decrypt( $stored );
			if ( is_string( $key ) && SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES === strlen( $key ) ) {
				return $key;
			}
			throw new RuntimeException( 'The backup key can’t be read (the site’s salts changed). Paste the key you saved to restore older backups.' );
		}
		$key = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES );
		$this->settings->update( array( 'backup_key' => $box->encrypt( $key ) ) );

		return $key;
	}

	/**
	 * First 16 hex of SHA-256 of a key: which key opens a backup (safe to share).
	 *
	 * @param string $key Key (32 bytes).
	 */
	public static function fingerprint( string $key ): string {
		return substr( hash( 'sha256', 'eorb-backup-key:' . $key ), 0, 16 );
	}

	/**
	 * The key as text an administrator can keep (`eobk_` + base64url).
	 *
	 * @param string $key Key.
	 */
	public static function export_key( string $key ): string {
		return 'eobk_' . rtrim( strtr( base64_encode( $key ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- a key shown to its owner.
	}

	/**
	 * A key pasted back, or null.
	 *
	 * @param string $text Text.
	 */
	public static function import_key( string $text ): ?string {
		$text = trim( $text );
		if ( 1 !== preg_match( '/^eobk_([A-Za-z0-9_-]{43})$/', $text, $m ) ) {
			return null;
		}
		$key = base64_decode( strtr( $m[1], '-_', '+/' ) . '=', true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- a pasted key.

		return is_string( $key ) && 32 === strlen( $key ) ? $key : null;
	}

	/**
	 * Encrypt an export.
	 *
	 * @param array<string, mixed> $export Export.
	 * @param string               $key    Key.
	 * @throws RuntimeException When it can't be encoded.
	 */
	public static function seal( array $export, string $key ): string {
		$json = wp_json_encode( $export );
		$gz   = false === $json ? false : gzencode( $json, 6 );
		if ( false === $gz ) {
			throw new RuntimeException( 'The export couldn’t be encoded.' );
		}
		$head  = self::MAGIC . self::fingerprint( $key );
		$nonce = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );

		return $head . $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $gz, $head, $nonce, $key );
	}

	/**
	 * The fingerprint of the key a backup needs, or null when it isn't one.
	 *
	 * @param string $blob Backup.
	 */
	public static function needs( string $blob ): ?string {
		return self::MAGIC === substr( $blob, 0, 4 ) && 1 === preg_match( '/^[0-9a-f]{16}$/', substr( $blob, 4, 16 ) ) ? substr( $blob, 4, 16 ) : null;
	}

	/**
	 * Decrypt a backup.
	 *
	 * @param string $blob Backup.
	 * @param string $key  Key.
	 * @return array<string, mixed>
	 * @throws RuntimeException With a plain reason.
	 */
	public static function open( string $blob, string $key ): array {
		$fingerprint = self::needs( $blob );
		if ( null === $fingerprint ) {
			throw new RuntimeException( 'This isn’t an EditorialOrbit backup.' );
		}
		if ( ! hash_equals( $fingerprint, self::fingerprint( $key ) ) ) {
			throw new RuntimeException( 'This backup was made with another backup key. Paste that site’s backup key to restore it.' );
		}
		$head  = substr( $blob, 0, 20 );
		$nonce = substr( $blob, 20, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
		$body  = substr( $blob, 20 + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
		$gz    = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( $body, $head, $nonce, $key );
		if ( false === $gz ) {
			throw new RuntimeException( 'The backup is damaged or was changed after it was made.' );
		}
		$json = gzdecode( $gz );
		$data = false === $json ? null : json_decode( $json, true );
		if ( ! is_array( $data ) || ! is_array( $data['tables'] ?? null ) ) {
			throw new RuntimeException( 'The backup’s content can’t be read.' );
		}

		return $data;
	}
}
