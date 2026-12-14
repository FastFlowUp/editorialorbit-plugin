<?php
/**
 * Reads and writes `eorb_sso_connections`.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Connections;

use EditorialOrbit\Core\Database\DatabaseException;
use EditorialOrbit\Core\Database\Repository;
use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Site connections live in this site's table. A repository built with `$network = true` reads
 * and writes the main site's table (`{base_prefix}eorb_sso_connections`) and only rows with
 * `scope = network` (R55b, EO-SSO-017).
 */
class ConnectionRepository extends Repository {

	/**
	 * JSON columns.
	 */
	public const JSON_COLUMNS = array( 'idp_certificates', 'sp_certificates', 'oidc_config', 'options', 'attribute_map', 'group_rules', 'allowed_domains', 'email_domains' );

	/**
	 * Columns a caller may write.
	 */
	public const COLUMNS = array(
		'slug',
		'scope',
		'name',
		'protocol',
		'preset',
		'status',
		'button_label',
		'position',
		'idp_entity_id',
		'idp_sso_url',
		'idp_slo_url',
		'idp_certificates',
		'metadata_url',
		'metadata_hash',
		'metadata_refreshed_at',
		'metadata_failures',
		'sp_certificates',
		'oidc_client_id',
		'oidc_client_secret',
		'oidc_config',
		'oidc_scopes',
		'options',
		'attribute_map',
		'group_rules',
		'jit_enabled',
		'default_role',
		'allowed_domains',
		'email_domains',
		'sync_roles',
		'scim_enabled',
		'last_test_at',
		'last_test_result',
		'last_login_at',
		'created_by',
		'deleted_at',
	);

	/**
	 * Whether this repository works on the network's connections.
	 *
	 * @var bool
	 */
	private bool $network;

	/**
	 * Build.
	 *
	 * @param bool      $network Network connections (main site's table, `scope = network`).
	 * @param wpdb|null $db      Database.
	 */
	public function __construct( bool $network = false, ?wpdb $db = null ) {
		parent::__construct( $db );
		$this->network = $network;
	}

	/**
	 * Whether this is the network repository.
	 */
	public function is_network(): bool {
		return $this->network;
	}

	/**
	 * Table name.
	 */
	private function connections_table(): string {
		return ( $this->network ? $this->db->base_prefix : $this->db->prefix ) . 'eorb_sso_connections';
	}

	/**
	 * The scope this repository reads.
	 */
	private function scope(): string {
		return $this->network ? 'network' : 'site';
	}

	/**
	 * One connection by ID (deleted ones too).
	 *
	 * @param int $id ID.
	 */
	public function find( int $id ): ?Connection {
		$table = $this->connections_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- repository; table name from the prefix.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE id = %d AND scope = %s', $table, $id, $this->scope() ), ARRAY_A );

		return is_array( $row ) ? new Connection( $row ) : null;
	}

	/**
	 * One connection by slug (not deleted).
	 *
	 * @param string $slug Slug.
	 */
	public function find_by_slug( string $slug ): ?Connection {
		$table = $this->connections_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- repository.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE slug = %s AND deleted_at IS NULL AND scope = %s', $table, $slug, $this->scope() ), ARRAY_A );

		return is_array( $row ) ? new Connection( $row ) : null;
	}

	/**
	 * Whether a slug is taken (deleted rows included: slugs are never reused).
	 *
	 * @param string $slug Slug.
	 */
	public function slug_taken( string $slug ): bool {
		$table = $this->connections_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- repository.
		return null !== $this->db->get_var( $this->db->prepare( 'SELECT id FROM %i WHERE slug = %s', $table, $slug ) );
	}

	/**
	 * Every connection that isn't deleted, in button order.
	 *
	 * @return list<Connection>
	 */
	public function all(): array {
		$table = $this->connections_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- repository.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE deleted_at IS NULL AND scope = %s ORDER BY position ASC, id ASC', $table, $this->scope() ), ARRAY_A );

		return array_map( static fn( array $row ): Connection => new Connection( $row ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Active connections in button order.
	 *
	 * @return list<Connection>
	 */
	public function active(): array {
		return array_values( array_filter( $this->all(), static fn( Connection $c ): bool => $c->is_active() ) );
	}

	/**
	 * Insert a connection.
	 *
	 * @param array<string, mixed> $data Columns.
	 * @throws DatabaseException When the insert fails.
	 */
	public function insert( array $data ): int {
		$now                 = $this->now();
		$row                 = $this->encode( $data );
		$row['scope']        = $this->network ? 'network' : 'site';
		$row['created_at']   = $now;
		$row['updated_at']   = $now;
		$row['created_by'] ??= get_current_user_id();

		$result = $this->db->insert( $this->connections_table(), $row );
		if ( false === $result ) {
			throw new DatabaseException( esc_html( 'Insert into sso_connections failed: ' . $this->db->last_error ) );
		}

		return (int) $this->db->insert_id;
	}

	/**
	 * Change columns.
	 *
	 * @param int                  $id   ID.
	 * @param array<string, mixed> $data Columns.
	 */
	public function update( int $id, array $data ): void {
		$row = $this->encode( $data );
		unset( $row['scope'] );
		if ( array() === $row ) {
			return;
		}
		$row['updated_at'] = $this->now();
		$this->db->update( $this->connections_table(), $row, array( 'id' => $id ) );
	}

	/**
	 * Soft delete (links stay, inactive).
	 *
	 * @param int $id ID.
	 */
	public function soft_delete( int $id ): void {
		$this->update(
			$id,
			array(
				'deleted_at' => $this->now(),
				'status'     => 'off',
			)
		);
	}

	/**
	 * Keep known columns, JSON-encode arrays.
	 *
	 * @param array<string, mixed> $data Columns.
	 * @return array<string, string|int|float|null>
	 */
	private function encode( array $data ): array {
		$row = array();
		foreach ( $data as $key => $value ) {
			if ( ! in_array( $key, self::COLUMNS, true ) ) {
				continue;
			}
			if ( in_array( $key, self::JSON_COLUMNS, true ) ) {
				$row[ $key ] = null === $value ? null : (string) wp_json_encode( $value );
				continue;
			}
			if ( is_bool( $value ) ) {
				$value = $value ? 1 : 0;
			}
			$row[ $key ] = is_scalar( $value ) || null === $value ? $value : (string) wp_json_encode( $value );
		}

		return $row;
	}
}
