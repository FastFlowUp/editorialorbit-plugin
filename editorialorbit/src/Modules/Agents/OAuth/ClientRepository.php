<?php
/**
 * SQL for `eorb_agent_clients` (data-model.md A1).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents\OAuth;

use EditorialOrbit\Core\Database\Repository;
use EditorialOrbit\Modules\Agents\AgentClient;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * Connected agents (app passwords and OAuth) and OAuth registrations nobody allowed yet
 * (`user_id = 0`, status `pending`).
 */
class ClientRepository extends Repository {

	/**
	 * One row.
	 *
	 * @param int $id Row ID.
	 */
	public function find( int $id ): ?AgentClient {
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table( 'agent_clients' ), $id ), ARRAY_A );

		return is_array( $row ) ? AgentClient::from_row( $row ) : null;
	}

	/**
	 * The registration (`user_id = 0`) of an OAuth client ID.
	 *
	 * @param string $client_id Client ID.
	 */
	public function registration( string $client_id ): ?AgentClient {
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE client_id = %s AND user_id = 0', $this->table( 'agent_clients' ), $client_id ), ARRAY_A );

		return is_array( $row ) ? AgentClient::from_row( $row ) : null;
	}

	/**
	 * A person's connection for an OAuth client ID.
	 *
	 * @param string $client_id Client ID.
	 * @param int    $user_id   Person.
	 */
	public function for_user( string $client_id, int $user_id ): ?AgentClient {
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE client_id = %s AND user_id = %d', $this->table( 'agent_clients' ), $client_id, $user_id ), ARRAY_A );

		return is_array( $row ) ? AgentClient::from_row( $row ) : null;
	}

	/**
	 * The connection of an application password.
	 *
	 * @param string $uuid Application password UUID.
	 */
	public function by_app_password( string $uuid ): ?AgentClient {
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE app_password_uuid = %s ORDER BY id DESC LIMIT 1', $this->table( 'agent_clients' ), $uuid ), ARRAY_A );

		return is_array( $row ) ? AgentClient::from_row( $row ) : null;
	}

	/**
	 * Connections (not registrations), newest first.
	 *
	 * @param int|null    $user_id Only this person's.
	 * @param string|null $status  Only this status.
	 * @return list<AgentClient>
	 */
	public function connections( ?int $user_id = null, ?string $status = null ): array {
		$sql  = 'SELECT * FROM %i WHERE user_id > 0';
		$args = array( $this->table( 'agent_clients' ) );
		if ( null !== $user_id ) {
			$sql   .= ' AND user_id = %d';
			$args[] = $user_id;
		}
		if ( null !== $status ) {
			$sql   .= ' AND status = %s';
			$args[] = $status;
		}
		$sql .= ' ORDER BY id DESC LIMIT 500';

		$rows = $this->db->get_results( $this->db->prepare( $sql, ...$args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- built from fixed fragments.

		return array_map( array( AgentClient::class, 'from_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Add a row.
	 *
	 * @param array<string, mixed> $data Columns: user_id, name, auth_type, and the optional ones.
	 */
	public function insert( array $data ): int {
		return $this->insert_row(
			'agent_clients',
			array(
				'user_id'           => (int) ( $data['user_id'] ?? 0 ),
				'name'              => mb_substr( (string) ( $data['name'] ?? '' ), 0, 100 ),
				'auth_type'         => (string) ( $data['auth_type'] ?? AgentClient::AUTH_OAUTH ),
				'client_id'         => isset( $data['client_id'] ) ? (string) $data['client_id'] : null,
				'app_password_uuid' => isset( $data['app_password_uuid'] ) ? (string) $data['app_password_uuid'] : null,
				'redirect_uris'     => isset( $data['redirect_uris'] ) ? Json::encode( array_values( (array) $data['redirect_uris'] ) ) : null,
				'software_id'       => isset( $data['software_id'] ) ? mb_substr( (string) $data['software_id'], 0, 191 ) : null,
				'abilities'         => isset( $data['abilities'] ) && is_array( $data['abilities'] ) ? Json::encode( array_values( $data['abilities'] ) ) : null,
				'status'            => (string) ( $data['status'] ?? AgentClient::STATUS_ACTIVE ),
				'created_at'        => $this->now(),
			)
		);
	}

	/**
	 * Change columns of one row.
	 *
	 * @param int                  $id   Row ID.
	 * @param array<string, mixed> $data Columns (abilities as a list or null).
	 */
	public function update( int $id, array $data ): void {
		if ( array_key_exists( 'abilities', $data ) ) {
			$data['abilities'] = is_array( $data['abilities'] ) ? Json::encode( array_values( $data['abilities'] ) ) : null;
		}
		if ( array_key_exists( 'redirect_uris', $data ) ) {
			$data['redirect_uris'] = Json::encode( array_values( (array) $data['redirect_uris'] ) );
		}
		$this->db->update( $this->table( 'agent_clients' ), $data, array( 'id' => $id ) );
	}

	/**
	 * Record a call's time.
	 *
	 * @param int $id Row ID.
	 */
	public function touch( int $id ): void {
		$this->db->update( $this->table( 'agent_clients' ), array( 'last_used_at' => $this->now() ), array( 'id' => $id ) );
	}

	/**
	 * Delete one row.
	 *
	 * @param int $id Row ID.
	 */
	public function delete( int $id ): void {
		$this->db->delete( $this->table( 'agent_clients' ), array( 'id' => $id ) );
	}

	/**
	 * Registrations nobody allowed within a day (jobs.md `eorb_agent_tokens_prune`).
	 *
	 * @param string $before UTC time.
	 * @return int Deleted.
	 */
	public function delete_unused_registrations( string $before ): int {
		$table = $this->table( 'agent_clients' );
		$done  = $this->db->query(
			(string) $this->db->prepare(
				'DELETE r FROM %i r LEFT JOIN %i c ON c.client_id = r.client_id AND c.user_id > 0 WHERE r.user_id = 0 AND r.created_at < %s AND c.id IS NULL',
				$table,
				$table,
				$before
			)
		);

		return is_int( $done ) ? $done : 0;
	}

	/**
	 * Active OAuth connections not used since a time (90 days, EO-AGT-012).
	 *
	 * @param string $before UTC time.
	 * @return list<AgentClient>
	 */
	public function idle_oauth( string $before ): array {
		$rows = $this->db->get_results(
			$this->db->prepare(
				'SELECT * FROM %i WHERE user_id > 0 AND auth_type = %s AND status = %s AND COALESCE(last_used_at, created_at) < %s LIMIT 500',
				$this->table( 'agent_clients' ),
				AgentClient::AUTH_OAUTH,
				AgentClient::STATUS_ACTIVE,
				$before
			),
			ARRAY_A
		);

		return array_map( array( AgentClient::class, 'from_row' ), is_array( $rows ) ? $rows : array() );
	}
}
