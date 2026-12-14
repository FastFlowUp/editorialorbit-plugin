<?php
/**
 * Rows of `eorb_auth_tokens` (data-model.md §3.48).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Tokens;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this repository is the only place that reads and writes eorb_auth_tokens; rows are single-use secrets, never cached.

/**
 * Invites (Free) and sign-in links (Pro). Only the key's hash is stored. A token is used by one
 * conditional `UPDATE` that changes exactly one row, so two requests can't both use it.
 *
 * @phpstan-type TokenRow array{id: int, user_id: int, purpose: string, token_hash: string, created_by: int|null, created_at: string, expires_at: string, used_at: string|null, revoked_at: string|null}
 */
class TokenRepository extends Repository {

	/**
	 * Purpose of an invite.
	 */
	public const PURPOSE_INVITE = 'invite';

	/**
	 * Purpose of an emailed sign-in link (Pro).
	 */
	public const PURPOSE_SIGN_IN_LINK = 'sign_in_link';

	/**
	 * Store a new token and revoke the user's earlier open tokens of the same purpose.
	 *
	 * @param int         $user_id    Who it's for.
	 * @param string      $purpose    `invite` or `sign_in_link`.
	 * @param string      $token_hash Hash of the key.
	 * @param string      $expires_at UTC datetime.
	 * @param int|null    $created_by Who made it.
	 * @param string|null $ip_hash    Salted hash of the requester's address.
	 * @param string|null $agent      Requester's browser, shortened.
	 * @return int The row ID.
	 */
	public function create( int $user_id, string $purpose, string $token_hash, string $expires_at, ?int $created_by = null, ?string $ip_hash = null, ?string $agent = null ): int {
		$this->revoke_open( $user_id, $purpose );

		return $this->insert_row(
			'auth_tokens',
			array(
				'user_id'         => $user_id,
				'purpose'         => $purpose,
				'token_hash'      => $token_hash,
				'created_by'      => $created_by,
				'created_at'      => $this->now(),
				'expires_at'      => $expires_at,
				'request_ip_hash' => $ip_hash,
				'request_agent'   => null === $agent ? null : mb_substr( $agent, 0, 120 ),
			),
			array( '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * The row with a hash, or null.
	 *
	 * @param string $token_hash Hash of the key.
	 * @return TokenRow|null
	 */
	public function find_by_hash( string $token_hash ): ?array {
		$row = $this->db->get_row(
			$this->db->prepare( 'SELECT * FROM %i WHERE token_hash = %s LIMIT 1', $this->table( 'auth_tokens' ), $token_hash ),
			ARRAY_A
		);

		return is_array( $row ) ? self::row( $row ) : null;
	}

	/**
	 * The user's newest token of a purpose that is still open (not used, revoked or expired).
	 *
	 * @param int    $user_id User.
	 * @param string $purpose Purpose.
	 * @return TokenRow|null
	 */
	public function latest_open( int $user_id, string $purpose ): ?array {
		$row = $this->db->get_row(
			$this->db->prepare(
				'SELECT * FROM %i WHERE user_id = %d AND purpose = %s AND used_at IS NULL AND revoked_at IS NULL AND expires_at > %s ORDER BY id DESC LIMIT 1',
				$this->table( 'auth_tokens' ),
				$user_id,
				$purpose,
				$this->now()
			),
			ARRAY_A
		);

		return is_array( $row ) ? self::row( $row ) : null;
	}

	/**
	 * Use a token: exactly one row changes, or it was used, revoked or expired meanwhile.
	 *
	 * @param int $id Row ID.
	 * @return bool Whether this call used it.
	 */
	public function use_token( int $id ): bool {
		$now     = $this->now();
		$changed = $this->db->query(
			(string) $this->db->prepare(
				'UPDATE %i SET used_at = %s WHERE id = %d AND used_at IS NULL AND revoked_at IS NULL AND expires_at > %s',
				$this->table( 'auth_tokens' ),
				$now,
				$id,
				$now
			)
		);

		return 1 === $changed;
	}

	/**
	 * Revoke the user's open tokens of a purpose (a new link, a resend, a first sign-in).
	 *
	 * @param int    $user_id User.
	 * @param string $purpose Purpose.
	 * @return int Rows revoked.
	 */
	public function revoke_open( int $user_id, string $purpose ): int {
		$changed = $this->db->query(
			(string) $this->db->prepare(
				'UPDATE %i SET revoked_at = %s WHERE user_id = %d AND purpose = %s AND used_at IS NULL AND revoked_at IS NULL',
				$this->table( 'auth_tokens' ),
				$this->now(),
				$user_id,
				$purpose
			)
		);

		return is_int( $changed ) ? $changed : 0;
	}

	/**
	 * Delete every token of a user (`delete_user`).
	 *
	 * @param int $user_id User.
	 */
	public function delete_for_user( int $user_id ): void {
		$this->db->query( (string) $this->db->prepare( 'DELETE FROM %i WHERE user_id = %d', $this->table( 'auth_tokens' ), $user_id ) );
	}

	/**
	 * Delete up to `$limit` rows that expired before a time.
	 *
	 * @param string $before UTC datetime.
	 * @param int    $limit  Rows per batch.
	 * @return int Rows deleted.
	 */
	public function delete_expired_before( string $before, int $limit ): int {
		$deleted = $this->db->query(
			(string) $this->db->prepare( 'DELETE FROM %i WHERE expires_at < %s ORDER BY id LIMIT %d', $this->table( 'auth_tokens' ), $before, $limit )
		);

		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Typed row.
	 *
	 * @param array<string, mixed> $row Database row.
	 * @return TokenRow
	 */
	private static function row( array $row ): array {
		return array(
			'id'         => (int) $row['id'],
			'user_id'    => (int) $row['user_id'],
			'purpose'    => (string) $row['purpose'],
			'token_hash' => (string) $row['token_hash'],
			'created_by' => null === $row['created_by'] ? null : (int) $row['created_by'],
			'created_at' => (string) $row['created_at'],
			'expires_at' => (string) $row['expires_at'],
			'used_at'    => null === $row['used_at'] ? null : (string) $row['used_at'],
			'revoked_at' => null === $row['revoked_at'] ? null : (string) $row['revoked_at'],
		);
	}
}
