<?php
/**
 * The three single sign-on tables (data-model.md "SSO tables", M6-T02).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Schema;

use EditorialOrbit\Core\Database\DatabaseException;
use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Created by dbDelta the first time the Single sign-on module is switched on, with the version
 * option `eorb_sso_db_version`. On multisite each site has its own tables; network connections
 * (R55b) are rows with `scope = network` in the main site's `{base_prefix}eorb_sso_connections`.
 */
final class SsoSchema extends Repository {

	public const VERSION        = 1;
	public const VERSION_OPTION = 'eorb_sso_db_version';

	/**
	 * Table bodies, keyed by unprefixed name.
	 *
	 * @return array<string, string>
	 */
	public static function bodies(): array {
		return array(
			'eorb_sso_connections' => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  slug varchar(60) NOT NULL,
  scope varchar(8) NOT NULL DEFAULT 'site',
  name varchar(100) NOT NULL,
  protocol varchar(10) NOT NULL,
  preset varchar(20) NOT NULL DEFAULT 'generic_saml',
  status varchar(10) NOT NULL DEFAULT 'draft',
  button_label varchar(100) NULL,
  position int(11) NOT NULL DEFAULT 0,
  idp_entity_id varchar(255) NULL,
  idp_sso_url text NULL,
  idp_slo_url text NULL,
  idp_certificates longtext NULL,
  metadata_url text NULL,
  metadata_hash char(64) NULL,
  metadata_refreshed_at datetime NULL DEFAULT NULL,
  metadata_failures tinyint(3) unsigned NOT NULL DEFAULT 0,
  sp_certificates longtext NULL,
  oidc_client_id varchar(255) NULL,
  oidc_client_secret text NULL,
  oidc_config longtext NULL,
  oidc_scopes varchar(255) NOT NULL DEFAULT 'openid email profile',
  options longtext NULL,
  attribute_map longtext NULL,
  group_rules longtext NULL,
  jit_enabled tinyint(1) unsigned NOT NULL DEFAULT 1,
  default_role varchar(60) NOT NULL DEFAULT 'contributor',
  allowed_domains longtext NULL,
  email_domains longtext NULL,
  sync_roles tinyint(1) unsigned NOT NULL DEFAULT 1,
  scim_enabled tinyint(1) unsigned NOT NULL DEFAULT 0,
  last_test_at datetime NULL DEFAULT NULL,
  last_test_result varchar(10) NULL,
  last_login_at datetime NULL DEFAULT NULL,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  deleted_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY slug (slug),
  KEY status (status,deleted_at)
SQL
			,
			'eorb_scim_tokens'     => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  connection_id bigint(20) unsigned NOT NULL,
  name varchar(100) NULL,
  token_hash char(64) NOT NULL,
  last4 char(4) NOT NULL,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  last_used_at datetime NULL DEFAULT NULL,
  last_used_ip varchar(45) NULL,
  revoked_at datetime NULL DEFAULT NULL,
  revoked_by bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY token_hash (token_hash),
  KEY connection_id (connection_id,revoked_at)
SQL
			,
			'eorb_identity_links'  => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  connection_id bigint(20) unsigned NOT NULL,
  object_type varchar(10) NOT NULL,
  external_id varchar(191) NOT NULL,
  scim_id char(36) NULL,
  scim_external_id varchar(191) NULL,
  user_name varchar(191) NULL,
  local_id bigint(20) unsigned NOT NULL DEFAULT 0,
  display_name varchar(191) NULL,
  email varchar(191) NULL,
  source varchar(10) NOT NULL,
  active tinyint(1) unsigned NOT NULL DEFAULT 1,
  attributes longtext NULL,
  last_login_at datetime NULL DEFAULT NULL,
  provisioned_at datetime NULL DEFAULT NULL,
  deactivated_at datetime NULL DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY link (connection_id,object_type,external_id,local_id),
  KEY local (object_type,local_id),
  KEY scim_id (scim_id),
  KEY user_name (connection_id,user_name)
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
	 * Create or upgrade the tables and record the version.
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
			throw new DatabaseException( esc_html( sprintf( 'Single sign-on tables not created: %s. %s', implode( ', ', $missing ), $this->db->last_error ) ) );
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
