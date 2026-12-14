<?php
/**
 * What the main site's storage must provide to connector-core.
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Master;

use EditorialOrbit\ConnectorCore\Crypto\KeyPair;

defined( 'ABSPATH' ) || exit;

/**
 * Pro's Sites module implements this over `eorb_sites` and `eorb_settings_sites.master_keys`
 * (M2-T33, M2-T34); the mock main site in `tests/mocks/master/` implements it in memory.
 */
interface MasterStore {

	/**
	 * The main site's key pair.
	 */
	public function master_keys(): KeyPair;

	/**
	 * The main site's identity: `master_id` (UUID), `master_url`, `master_name`, `api` (its REST root).
	 *
	 * @return array{master_id: string, master_url: string, master_name: string, api: string}
	 */
	public function master_identity(): array;

	/**
	 * Lowest connector-core version the main site accepts (`eorb_settings_sites.min_connector_core`), or null.
	 */
	public function min_connector_core(): ?string;

	/**
	 * Remember an issued pairing code's nonce until it expires.
	 *
	 * @param string $nonce   Code nonce.
	 * @param int    $expires Unix expiry.
	 * @param mixed  $site_id The site row the code belongs to.
	 */
	public function add_code( string $nonce, int $expires, mixed $site_id ): void;

	/**
	 * An issued code: `{site_id, expires, used}`, or null when unknown.
	 *
	 * @param string $nonce Code nonce.
	 * @return array{site_id: mixed, expires: int, used: bool}|null
	 */
	public function find_code( string $nonce ): ?array;

	/**
	 * Mark a code used; false when it already was (the check and the write must be atomic).
	 *
	 * @param string $nonce Code nonce.
	 */
	public function spend_code( string $nonce ): bool;

	/**
	 * Store the site that completed pairing (replacing an earlier key for the same row).
	 *
	 * @param mixed                $site_id    The code's site row.
	 * @param array<string, mixed> $site       The validated pair/complete body.
	 * @param string               $public_key The site's public key (raw).
	 * @return string|int `hub_id` sent back to the site.
	 */
	public function complete_site( mixed $site_id, array $site, string $public_key ): string|int;

	/**
	 * Public key of an active site by key ID, or null.
	 *
	 * @param string $key_id Key ID.
	 */
	public function site_key( string $key_id ): ?string;

	/**
	 * A site revoked its pairing.
	 *
	 * @param string $key_id Its key ID.
	 * @param string $reason Reason it gave.
	 */
	public function revoke_site( string $key_id, string $reason ): void;
}
