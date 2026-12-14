<?php
/**
 * The agent tables A1–A3 (data-model.md "Agent tables", M5-T29).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents\Schema;

use EditorialOrbit\Core\Database\DatabaseException;
use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON to agents, never as HTML.

/**
 * Created by dbDelta the first time Agent access is switched on, with its own version option
 * `eorb_agents_db_version`. Switching the module off keeps the tables (EO-CORE-002).
 */
final class AgentsSchema extends Repository {

	public const VERSION        = 1;
	public const VERSION_OPTION = 'eorb_agents_db_version';

	/**
	 * Table bodies, keyed by unprefixed name.
	 *
	 * @return array<string, string>
	 */
	public static function bodies(): array {
		return array(
			'eorb_agent_clients' => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  name varchar(100) NOT NULL,
  auth_type varchar(12) NOT NULL,
  client_id varchar(191) NULL DEFAULT NULL,
  app_password_uuid char(36) NULL DEFAULT NULL,
  redirect_uris longtext NULL,
  software_id varchar(191) NULL DEFAULT NULL,
  abilities longtext NULL,
  status varchar(10) NOT NULL DEFAULT 'active',
  last_used_at datetime NULL DEFAULT NULL,
  created_at datetime NOT NULL,
  revoked_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY client_user (client_id,user_id),
  KEY user_id (user_id),
  KEY app_password_uuid (app_password_uuid),
  KEY status (status)
SQL
			,
			'eorb_agent_tokens'  => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  agent_client_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  kind varchar(8) NOT NULL,
  token_hash char(64) NOT NULL,
  family_id char(32) NULL DEFAULT NULL,
  code_challenge varchar(128) NULL DEFAULT NULL,
  redirect_uri varchar(2048) NULL DEFAULT NULL,
  resource varchar(2048) NOT NULL DEFAULT '',
  abilities longtext NULL,
  expires_at datetime NOT NULL,
  used_at datetime NULL DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY token_hash (token_hash),
  KEY client_kind (agent_client_id,kind),
  KEY family_id (family_id),
  KEY expires_at (expires_at)
SQL
			,
			'eorb_agent_calls'   => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  agent_client_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  ability varchar(64) NOT NULL,
  channel varchar(10) NOT NULL DEFAULT 'mcp',
  result varchar(12) NOT NULL,
  error_code varchar(64) NULL DEFAULT NULL,
  duration_ms int(10) unsigned NOT NULL DEFAULT 0,
  task_id bigint(20) unsigned NULL DEFAULT NULL,
  session_id char(32) NULL DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY client_time (agent_client_id,created_at),
  KEY created_at (created_at)
SQL
			,
		);
	}

	/**
	 * Whether the tables are at the current version.
	 */
	public function is_current(): bool {
		return self::VERSION <= (int) get_option( self::VERSION_OPTION, 0 );
	}

	/**
	 * Create or upgrade the tables (dbDelta never drops anything) and record the version.
	 *
	 * @throws DatabaseException When a table is still missing afterwards.
	 */
	public function install(): void {
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		$collate = $this->db->get_charset_collate();
		$sql     = array();
		foreach ( self::bodies() as $name => $body ) {
			$sql[] = "CREATE TABLE {$this->db->prefix}{$name} (\n{$body}\n) {$collate};";
		}

		$this->db->last_error = '';
		dbDelta( $sql );

		$missing = $this->missing();
		if ( array() !== $missing ) {
			throw new DatabaseException( esc_html( sprintf( 'Agent tables not created: %s. %s', implode( ', ', $missing ), $this->db->last_error ) ) );
		}

		update_option( self::VERSION_OPTION, self::VERSION, false );
	}

	/**
	 * Tables of this schema that don't exist.
	 *
	 * @return list<string>
	 */
	public function missing(): array {
		$missing = array();
		foreach ( array_keys( self::bodies() ) as $name ) {
			$table = $this->db->prefix . $name;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema check.
			if ( $table !== $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $table ) ) ) ) {
				$missing[] = $name;
			}
		}

		return $missing;
	}

	/**
	 * Drop the tables and the version option (uninstall with "delete data").
	 */
	public function drop(): void {
		foreach ( array_keys( self::bodies() ) as $name ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall.
			$this->db->query( 'DROP TABLE IF EXISTS ' . $this->db->prefix . $name ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name built from constants.
		}
		delete_option( self::VERSION_OPTION );
	}
}
