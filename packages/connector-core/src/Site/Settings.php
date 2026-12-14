<?php
/**
 * The site side of `eorb_settings_sites` (settings-schema.md §12).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Site;

use EditorialOrbit\ConnectorCore\Crypto\Base64Url;
use EditorialOrbit\ConnectorCore\Crypto\KeyPair;
use EditorialOrbit\ConnectorCore\Crypto\SecretBox;

defined( 'ABSPATH' ) || exit;

/**
 * One option (not autoloaded), the same name the full plugin uses. Keys written here:
 * `role` (`site`), `pairing` (below), `share_author_emails`, `accept_staging_master`,
 * `used_codes` (hashes of the last 20 spent pairing-code nonces).
 *
 * `pairing`: `{master_id, master_url, master_name, master_api, master_key_id, master_public_key
 * (base64url), hub_id, hub_key_id, hub_secret_key (SecretBox, `eo1:…`), site_uuid,
 * acts_as_user_id, paired_at, protocol_version, min_connector_core, last_contact_at}`.
 * A pairing whose secret key no longer decrypts (salts or `EORB_ENCRYPTION_KEY` changed) counts
 * as unpaired: the site can't sign, so it must pair again.
 */
final class Settings {

	public const OPTION = 'eorb_settings_sites';

	public const MAX_USED_CODES = 20;

	/**
	 * Decrypted keys of this request.
	 *
	 * @var KeyPair|null
	 */
	private ?KeyPair $keys = null;

	/**
	 * The whole option.
	 *
	 * @return array<string, mixed>
	 */
	public function all(): array {
		$value = get_option( self::OPTION, array() );

		return is_array( $value ) ? $value : array();
	}

	/**
	 * One key.
	 *
	 * @param string $key     Key.
	 * @param mixed  $fallback Value when absent.
	 */
	public function get( string $key, mixed $fallback = null ): mixed {
		$all = $this->all();

		return array_key_exists( $key, $all ) ? $all[ $key ] : $fallback;
	}

	/**
	 * Set one key.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 */
	public function set( string $key, mixed $value ): void {
		$all         = $this->all();
		$all[ $key ] = $value;
		if ( ! isset( $all['role'] ) ) {
			$all['role'] = 'site';
		}
		update_option( self::OPTION, $all, false );
	}

	/**
	 * The stored pairing without its secret, or null.
	 *
	 * @return array<string, mixed>|null
	 */
	public function pairing(): ?array {
		$pairing = $this->get( 'pairing' );
		if ( ! is_array( $pairing ) || ! is_string( $pairing['master_key_id'] ?? null ) ) {
			return null;
		}
		unset( $pairing['hub_secret_key'] );

		return $pairing;
	}

	/**
	 * Whether the site is paired and can sign.
	 */
	public function is_paired(): bool {
		return null !== $this->pairing() && null !== $this->hub_keys() && null !== $this->master_public_key();
	}

	/**
	 * The site's key pair, decrypted; null when unpaired or undecryptable.
	 */
	public function hub_keys(): ?KeyPair {
		if ( null !== $this->keys ) {
			return $this->keys;
		}

		$pairing = $this->get( 'pairing' );
		$stored  = is_array( $pairing ) ? ( $pairing['hub_secret_key'] ?? null ) : null;
		$box     = SecretBox::from_wordpress();
		if ( ! is_string( $stored ) || null === $box ) {
			return null;
		}

		$secret = $box->decrypt( $stored );
		if ( null === $secret || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $secret ) ) {
			return null;
		}

		$this->keys = KeyPair::from_secret_key( $secret );

		return $this->keys;
	}

	/**
	 * The main site's public key (raw bytes).
	 */
	public function master_public_key(): ?string {
		$pairing = $this->pairing();
		$key     = is_array( $pairing ) && is_string( $pairing['master_public_key'] ?? null ) ? Base64Url::decode( $pairing['master_public_key'] ) : null;

		return null !== $key && SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES === strlen( $key ) ? $key : null;
	}

	/**
	 * Store a new pairing (replaces any earlier one and its keys).
	 *
	 * @param array<string, mixed> $pairing Public fields.
	 * @param KeyPair              $keys    The site's new key pair.
	 * @return bool False when secrets can't be stored (weak salts).
	 */
	public function save_pairing( array $pairing, KeyPair $keys ): bool {
		$box = SecretBox::from_wordpress();
		if ( null === $box ) {
			return false;
		}

		$pairing['hub_key_id']     = $keys->id();
		$pairing['hub_secret_key'] = $box->encrypt( $keys->secret_key );

		$this->keys = null;
		$this->set( 'pairing', $pairing );
		$this->keys = $keys;

		return true;
	}

	/**
	 * Update public pairing fields (never the keys).
	 *
	 * @param array<string, mixed> $changes Fields.
	 */
	public function update_pairing( array $changes ): void {
		$pairing = $this->get( 'pairing' );
		if ( ! is_array( $pairing ) ) {
			return;
		}
		unset( $changes['hub_secret_key'], $changes['hub_key_id'], $changes['master_public_key'], $changes['master_key_id'] );

		$this->set( 'pairing', array_merge( $pairing, $changes ) );
	}

	/**
	 * Forget the pairing and its keys.
	 */
	public function delete_pairing(): void {
		$all = $this->all();
		unset( $all['pairing'] );
		$this->keys = null;
		update_option( self::OPTION, $all, false );
	}

	/**
	 * Remember a spent pairing code.
	 *
	 * @param string $nonce_hash PairingCode::nonce_hash().
	 */
	public function remember_code( string $nonce_hash ): void {
		$used   = $this->used_codes();
		$used[] = $nonce_hash;
		$this->set( 'used_codes', array_slice( array_values( array_unique( $used ) ), -self::MAX_USED_CODES ) );
	}

	/**
	 * Whether a pairing code was already spent here.
	 *
	 * @param string $nonce_hash PairingCode::nonce_hash().
	 */
	public function code_used( string $nonce_hash ): bool {
		return in_array( $nonce_hash, $this->used_codes(), true );
	}

	/**
	 * Note that the main site was in touch (written at most once a minute).
	 *
	 * @param int $now Unix time.
	 */
	public function touch_contact( int $now ): void {
		$pairing = $this->pairing();
		$last    = is_array( $pairing ) && is_string( $pairing['last_contact_at'] ?? null ) ? strtotime( $pairing['last_contact_at'] ) : false;
		if ( null === $pairing || ( false !== $last && $now - $last < 60 ) ) {
			return;
		}
		$this->update_pairing( array( 'last_contact_at' => gmdate( 'Y-m-d\TH:i:s\Z', $now ) ) );
	}

	/**
	 * Whether author emails may go to the main site (EO-HUB-005).
	 */
	public function share_author_emails(): bool {
		return true === $this->get( 'share_author_emails', false );
	}

	/**
	 * Whether this site accepts content from a staging or development main site (EO-HUB-019:
	 * "Accept content from a staging main site", off by default).
	 */
	public function accept_staging_master(): bool {
		return true === $this->get( 'accept_staging_master', false );
	}

	/**
	 * Spent code hashes.
	 *
	 * @return list<string>
	 */
	private function used_codes(): array {
		$used = $this->get( 'used_codes', array() );

		return is_array( $used ) ? array_values( array_filter( $used, 'is_string' ) ) : array();
	}
}
