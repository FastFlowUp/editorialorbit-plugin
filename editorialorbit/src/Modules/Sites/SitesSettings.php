<?php
/**
 * The main site's part of `eorb_settings_sites` (settings-schema.md §12).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites;

use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\Base64Url;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\KeyPair;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\SecretBox;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Version;
use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Keys this class owns: `master_id` (UUID, R330), `master_keys` `{key_id, public_key, secret_key}`
 * (the secret encrypted with SecretBox, `eo1:…`), `defaults`, `paused`, `waiting`,
 * `min_connector_core`. The site side of the same option (`pairing`, `used_codes`,
 * `share_author_emails`, …) belongs to connector-core and is never touched here.
 *
 * @phpstan-type Defaults array{default_status: string, media_mode: string, canonical: string}
 * @phpstan-type Paused array{on: bool, by: int, at: string|null, reason: string}
 */
class SitesSettings {

	public const OPTION = 'eorb_settings_sites';

	public const STATUSES    = array( 'draft', 'pending', 'publish' );
	public const MEDIA_MODES = array( 'sideload', 'link' );
	public const CANONICALS  = array( 'self', 'master', 'custom' );

	/**
	 * Keys decrypted in this request.
	 *
	 * @var KeyPair|null
	 */
	private ?KeyPair $keys = null;

	/**
	 * The stored option.
	 *
	 * @return array<string, mixed>
	 */
	public function all(): array {
		$stored = get_option( self::OPTION, array() );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Change some keys (others are kept).
	 *
	 * @param array<string, mixed> $changes Keys and values.
	 */
	public function update( array $changes ): void {
		update_option( self::OPTION, array_merge( $this->all(), $changes ), false );
	}

	/**
	 * The main site's UUID, made on first use.
	 */
	public function master_id(): string {
		$id = $this->all()['master_id'] ?? '';
		if ( is_string( $id ) && 1 === preg_match( '/^[0-9a-f-]{36}$/', $id ) ) {
			return $id;
		}

		$id = wp_generate_uuid4();
		$this->update( array( 'master_id' => $id ) );

		return $id;
	}

	/**
	 * The main site's identity for pairing codes.
	 *
	 * @return array{master_id: string, master_url: string, master_name: string, api: string}
	 */
	public function identity(): array {
		$name = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );

		return array(
			'master_id'   => $this->master_id(),
			'master_url'  => home_url( '/' ),
			'master_name' => mb_substr( '' === trim( $name ) ? (string) wp_parse_url( home_url(), PHP_URL_HOST ) : $name, 0, 200 ),
			'api'         => rest_url(),
		);
	}

	/**
	 * Whether the keys can be stored safely (strong salts or `EORB_ENCRYPTION_KEY`).
	 */
	public function can_store_keys(): bool {
		return null !== SecretBox::from_wordpress();
	}

	/**
	 * The main site's key pair, made and stored (encrypted) on first use.
	 *
	 * @throws RuntimeException `eorb_weak_salts` when the secret can't be stored safely.
	 */
	public function master_keys(): KeyPair {
		if ( null !== $this->keys ) {
			return $this->keys;
		}

		$box = SecretBox::from_wordpress();
		if ( null === $box ) {
			throw new RuntimeException( 'eorb_weak_salts' );
		}

		$stored = $this->all()['master_keys'] ?? null;
		if ( is_array( $stored ) && is_string( $stored['secret_key'] ?? null ) ) {
			$secret = $box->decrypt( $stored['secret_key'] );
			if ( null !== $secret && SODIUM_CRYPTO_SIGN_SECRETKEYBYTES === strlen( $secret ) ) {
				$this->keys = KeyPair::from_secret_key( $secret );
				return $this->keys;
			}
		}

		// No keys yet, or they no longer decrypt (new salts): new keys. Paired sites must pair again.
		$keys = KeyPair::generate();
		$this->update(
			array(
				'master_keys' => array(
					'key_id'     => $keys->id(),
					'public_key' => Base64Url::encode( $keys->public_key ),
					'secret_key' => $box->encrypt( $keys->secret_key ),
				),
			)
		);
		$this->keys = $keys;

		return $keys;
	}

	/**
	 * Lowest connector-core version this main site accepts (`min_connector_core`).
	 */
	public function min_connector_core(): string {
		$min = $this->all()['min_connector_core'] ?? '';

		return is_string( $min ) && 1 === preg_match( '/^\d+\.\d+\.\d+$/', $min ) ? $min : Version::VERSION;
	}

	/**
	 * Defaults for new sites (EO-HUB-009, EO-SET-013).
	 *
	 * @return Defaults
	 */
	public function defaults(): array {
		$stored = $this->all()['defaults'] ?? array();
		$stored = is_array( $stored ) ? $stored : array();

		return array(
			'default_status' => self::pick( $stored['default_status'] ?? null, self::STATUSES, 'publish' ),
			'media_mode'     => self::pick( $stored['media_mode'] ?? null, self::MEDIA_MODES, 'sideload' ),
			'canonical'      => self::pick( $stored['canonical'] ?? null, self::CANONICALS, 'self' ),
		);
	}

	/**
	 * "Pause all publishing" (EO-HUB-016).
	 *
	 * @return Paused
	 */
	public function paused(): array {
		$stored = $this->all()['paused'] ?? array();
		$stored = is_array( $stored ) ? $stored : array();

		return array(
			'on'     => true === ( $stored['on'] ?? false ),
			'by'     => (int) ( $stored['by'] ?? 0 ),
			'at'     => is_string( $stored['at'] ?? null ) ? $stored['at'] : null,
			'reason' => is_string( $stored['reason'] ?? null ) ? $stored['reason'] : '',
		);
	}

	/**
	 * Whether publishing is paused.
	 */
	public function is_paused(): bool {
		return $this->paused()['on'];
	}

	/**
	 * Target IDs held while paused, in the order they were held.
	 *
	 * @return list<int>
	 */
	public function waiting(): array {
		$stored = $this->all()['waiting'] ?? array();

		return is_array( $stored ) ? array_values( array_unique( array_filter( array_map( 'intval', $stored ) ) ) ) : array();
	}

	/**
	 * Hold a push while paused.
	 *
	 * @param int $target_id Target.
	 */
	public function add_waiting( int $target_id ): void {
		$waiting = $this->waiting();
		if ( ! in_array( $target_id, $waiting, true ) ) {
			$waiting[] = $target_id;
			$this->update( array( 'waiting' => $waiting ) );
		}
	}

	/**
	 * Replace the held pushes.
	 *
	 * @param array $target_ids Targets.
	 * @phpstan-param list<int> $target_ids
	 */
	public function set_waiting( array $target_ids ): void {
		$this->update( array( 'waiting' => array_values( $target_ids ) ) );
	}

	/**
	 * One of the allowed values, else the default.
	 *
	 * @param mixed  $value   Stored value.
	 * @param array  $allowed Allowed values.
	 * @phpstan-param list<string> $allowed
	 * @param string $fallback Default.
	 */
	public static function pick( $value, array $allowed, string $fallback ): string {
		return is_string( $value ) && in_array( $value, $allowed, true ) ? $value : $fallback;
	}
}
