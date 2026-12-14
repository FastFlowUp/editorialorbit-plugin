<?php
/**
 * SQL for `eorb_agent_tokens`: authorization codes, access and refresh tokens, stored as sha256
 * hashes only (data-model.md A2, EO-AGT-007).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents\OAuth;

use EditorialOrbit\Core\Database\Repository;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * Lookups go by hash, then `hash_equals`. A raw token never touches the database.
 *
 * @phpstan-type TokenRow array{id: int, agent_client_id: int, user_id: int, kind: string, family_id: string|null, code_challenge: string|null, redirect_uri: string|null, resource: string, abilities: list<string>|null, expires_at: string, used_at: string|null, created_at: string}
 */
class TokenRepository extends Repository {

	public const KIND_CODE    = 'code';
	public const KIND_ACCESS  = 'access';
	public const KIND_REFRESH = 'refresh';

	private const ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

	/**
	 * A random base62 string.
	 *
	 * @param int $length Characters.
	 */
	public static function random( int $length ): string {
		$out = '';
		foreach ( str_split( random_bytes( max( 1, $length * 2 ) ) ) as $char ) {
			$byte = ord( $char );
			if ( $byte < 248 ) { // 248 = 62 × 4: no modulo bias.
				$out .= self::ALPHABET[ $byte % 62 ];
			}
			if ( strlen( $out ) === $length ) {
				break;
			}
		}

		return strlen( $out ) < $length ? $out . self::random( $length - strlen( $out ) ) : $out;
	}

	/**
	 * The stored hash of a token.
	 *
	 * @param string $token Raw token.
	 */
	public static function hash( string $token ): string {
		return hash( 'sha256', $token );
	}

	/**
	 * Store a new token and return the raw value (the only time it exists).
	 *
	 * @param string               $kind            `code`, `access` or `refresh`.
	 * @param int                  $agent_client_id Connection.
	 * @param int                  $user_id         Person.
	 * @param int                  $ttl             Seconds it lives.
	 * @param array<string, mixed> $extra           `family_id`, `code_challenge`, `redirect_uri`, `resource`, `abilities`.
	 */
	public function issue( string $kind, int $agent_client_id, int $user_id, int $ttl, array $extra = array() ): string {
		$prefix = array(
			self::KIND_CODE    => 'eoz_',
			self::KIND_ACCESS  => 'eoa_',
			self::KIND_REFRESH => 'eor_',
		)[ $kind ] ?? 'eot_';
		$token  = $prefix . self::random( 40 );

		$this->insert_row(
			'agent_tokens',
			array(
				'agent_client_id' => $agent_client_id,
				'user_id'         => $user_id,
				'kind'            => $kind,
				'token_hash'      => self::hash( $token ),
				'family_id'       => isset( $extra['family_id'] ) ? (string) $extra['family_id'] : null,
				'code_challenge'  => isset( $extra['code_challenge'] ) ? (string) $extra['code_challenge'] : null,
				'redirect_uri'    => isset( $extra['redirect_uri'] ) ? (string) $extra['redirect_uri'] : null,
				'resource'        => (string) ( $extra['resource'] ?? '' ),
				'abilities'       => isset( $extra['abilities'] ) && is_array( $extra['abilities'] ) ? Json::encode( array_values( $extra['abilities'] ) ) : null,
				'expires_at'      => gmdate( 'Y-m-d H:i:s', time() + $ttl ),
				'created_at'      => $this->now(),
			)
		);

		return $token;
	}

	/**
	 * A stored token of a kind by its raw value, used or not, expired or not.
	 *
	 * @param string $kind  Kind.
	 * @param string $token Raw token.
	 * @phpstan-return TokenRow|null
	 */
	public function find( string $kind, string $token ): ?array {
		$hash = self::hash( $token );
		$row  = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE token_hash = %s AND kind = %s', $this->table( 'agent_tokens' ), $hash, $kind ), ARRAY_A );
		if ( ! is_array( $row ) || ! hash_equals( (string) $row['token_hash'], $hash ) ) {
			return null;
		}
		$abilities = Json::decode_or( isset( $row['abilities'] ) ? (string) $row['abilities'] : null, null );

		return array(
			'id'              => (int) $row['id'],
			'agent_client_id' => (int) $row['agent_client_id'],
			'user_id'         => (int) $row['user_id'],
			'kind'            => (string) $row['kind'],
			'family_id'       => isset( $row['family_id'] ) ? (string) $row['family_id'] : null,
			'code_challenge'  => isset( $row['code_challenge'] ) ? (string) $row['code_challenge'] : null,
			'redirect_uri'    => isset( $row['redirect_uri'] ) ? (string) $row['redirect_uri'] : null,
			'resource'        => (string) $row['resource'],
			'abilities'       => is_array( $abilities ) ? array_values( array_map( 'strval', $abilities ) ) : null,
			'expires_at'      => (string) $row['expires_at'],
			'used_at'         => isset( $row['used_at'] ) ? (string) $row['used_at'] : null,
			'created_at'      => (string) $row['created_at'],
		);
	}

	/**
	 * Mark a token used; false when another request used it first (single use).
	 *
	 * @param int $id Token row.
	 */
	public function mark_used( int $id ): bool {
		$done = $this->db->query( (string) $this->db->prepare( 'UPDATE %i SET used_at = %s WHERE id = %d AND used_at IS NULL', $this->table( 'agent_tokens' ), $this->now(), $id ) );

		return 1 === $done;
	}

	/**
	 * Delete every token of a family (refresh reuse, code reuse).
	 *
	 * @param string $family_id Family.
	 */
	public function revoke_family( string $family_id ): int {
		$done = $this->db->query( (string) $this->db->prepare( 'DELETE FROM %i WHERE family_id = %s', $this->table( 'agent_tokens' ), $family_id ) );

		return is_int( $done ) ? $done : 0;
	}

	/**
	 * Delete one token.
	 *
	 * @param int $id Row.
	 */
	public function delete( int $id ): void {
		$this->db->delete( $this->table( 'agent_tokens' ), array( 'id' => $id ) );
	}

	/**
	 * Delete every token of a connection (Disconnect, expiry).
	 *
	 * @param int $agent_client_id Connection.
	 */
	public function delete_for_client( int $agent_client_id ): int {
		$done = $this->db->query( (string) $this->db->prepare( 'DELETE FROM %i WHERE agent_client_id = %d', $this->table( 'agent_tokens' ), $agent_client_id ) );

		return is_int( $done ) ? $done : 0;
	}

	/**
	 * Delete tokens past expiry (codes and access tokens; refresh tokens past theirs).
	 *
	 * @param string $now UTC time.
	 */
	public function delete_expired( string $now ): int {
		$done = $this->db->query( (string) $this->db->prepare( 'DELETE FROM %i WHERE expires_at < %s LIMIT 5000', $this->table( 'agent_tokens' ), $now ) );

		return is_int( $done ) ? $done : 0;
	}
}
