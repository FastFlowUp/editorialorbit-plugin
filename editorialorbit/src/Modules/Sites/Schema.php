<?php
/**
 * The Sites tables on the main site (data-model.md "Sites tables", M2-T33).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites;

use EditorialOrbit\Core\Database\DatabaseException;
use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Five tables, created by dbDelta the first time the Sites module is switched on, with their own
 * version option `eorb_sites_db_version`. `eorb_integration_errors` and `eorb_preview_copies` are
 * the free plugin's (Migration0001). `eorb_sites.api_url` (the site's REST root, sent at pairing)
 * is a column the data model didn't list (R330).
 */
final class Schema extends Repository {

	public const VERSION        = 2;
	public const VERSION_OPTION = 'eorb_sites_db_version';

	/**
	 * Table bodies, keyed by unprefixed name.
	 *
	 * @return array<string, string>
	 */
	public static function bodies(): array {
		return array(
			'eorb_sites'            => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  url varchar(191) NOT NULL,
  name varchar(191) NOT NULL DEFAULT '',
  environment varchar(10) NOT NULL DEFAULT 'production',
  is_local tinyint(1) unsigned NOT NULL DEFAULT 0,
  icon_url varchar(2048) NULL DEFAULT NULL,
  api_url varchar(2048) NULL DEFAULT NULL,
  site_uuid char(36) NULL DEFAULT NULL,
  key_id char(16) NULL DEFAULT NULL,
  public_key char(64) NULL DEFAULT NULL,
  connector_version varchar(20) NOT NULL DEFAULT '',
  protocol_version smallint(5) unsigned NOT NULL DEFAULT 1,
  status varchar(16) NOT NULL DEFAULT 'pending',
  seo_plugin varchar(12) NULL DEFAULT NULL,
  capabilities longtext NULL,
  settings longtext NULL,
  health longtext NULL,
  last_seen_at datetime NULL DEFAULT NULL,
  last_sync_at datetime NULL DEFAULT NULL,
  paired_at datetime NULL DEFAULT NULL,
  revoked_at datetime NULL DEFAULT NULL,
  locale varchar(20) NULL DEFAULT NULL,
  environment_reported varchar(12) NULL DEFAULT NULL,
  install_id char(36) NULL DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY url (url),
  UNIQUE KEY key_id (key_id),
  KEY status (status)
SQL
			,
			'eorb_site_term_maps'   => <<<'SQL'
  site_id bigint(20) unsigned NOT NULL,
  term_taxonomy_id bigint(20) unsigned NOT NULL,
  remote_taxonomy varchar(32) NOT NULL,
  remote_term_id bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (site_id,term_taxonomy_id,remote_taxonomy)
SQL
			,
			'eorb_site_author_maps' => <<<'SQL'
  site_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  remote_user_id bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (site_id,user_id)
SQL
			,
			'eorb_publish_targets'  => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  task_id bigint(20) unsigned NOT NULL,
  target_type varchar(8) NOT NULL DEFAULT 'site',
  site_id bigint(20) unsigned NULL DEFAULT NULL,
  feed_id bigint(20) unsigned NULL DEFAULT NULL,
  overrides longtext NULL,
  seo_overrides longtext NULL,
  status varchar(20) NOT NULL DEFAULT 'draft',
  remote_id bigint(20) unsigned NULL DEFAULT NULL,
  remote_url varchar(2048) NULL DEFAULT NULL,
  permalink varchar(2048) NULL DEFAULT NULL,
  sync_from_master tinyint(1) unsigned NOT NULL DEFAULT 1,
  drift_state varchar(10) NOT NULL DEFAULT 'none',
  drift_detail longtext NULL,
  drift_detected_at datetime NULL DEFAULT NULL,
  published_at datetime NULL DEFAULT NULL,
  removed_at datetime NULL DEFAULT NULL,
  canonical varchar(10) NOT NULL DEFAULT 'self',
  scheduled_at datetime NULL DEFAULT NULL,
  content_hash char(64) NULL DEFAULT NULL,
  last_pushed_at datetime NULL DEFAULT NULL,
  last_error text NULL,
  locale varchar(20) NULL DEFAULT NULL,
  translation_group bigint(20) unsigned NULL DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY task_site (task_id,site_id),
  UNIQUE KEY task_feed (task_id,feed_id),
  KEY site_status (site_id,status),
  KEY feed_status (feed_id,status)
SQL
			,
			'eorb_sync_events'      => <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  site_id bigint(20) unsigned NOT NULL,
  target_id bigint(20) unsigned NULL DEFAULT NULL,
  direction varchar(4) NOT NULL,
  event varchar(32) NOT NULL,
  event_id char(36) NOT NULL,
  payload longtext NULL,
  status varchar(10) NOT NULL DEFAULT 'pending',
  attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
  error text NULL,
  created_at datetime NOT NULL,
  processed_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY event_id (event_id),
  KEY site_status (site_id,status)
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

		$from    = (int) get_option( self::VERSION_OPTION, 0 );
		$collate = $this->db->get_charset_collate();
		$sql     = array();
		foreach ( self::bodies() as $name => $body ) {
			$sql[] = "CREATE TABLE {$this->db->prefix}{$name} (\n{$body}\n) {$collate};";
		}

		$this->db->last_error = '';
		dbDelta( $sql );

		$missing = $this->missing();
		if ( array() !== $missing ) {
			throw new DatabaseException( esc_html( sprintf( 'Sites tables not created: %s. %s', implode( ', ', $missing ), $this->db->last_error ) ) );
		}

		if ( $from < 2 ) {
			$this->upgrade_canonical_values();
		}

		update_option( self::VERSION_OPTION, self::VERSION, false );
	}

	/**
	 * Version 2 (R562): a task's "Original page address" takes the values of the site setting
	 * (settings-schema.md: `self`, `master`, `custom`), so a stored `source` becomes `master`.
	 * Idempotent.
	 *
	 * @return int Rows changed.
	 */
	public function upgrade_canonical_values(): int {
		$done = $this->db->query( (string) $this->db->prepare( 'UPDATE %i SET canonical = %s WHERE canonical = %s', $this->table( 'publish_targets' ), 'master', 'source' ) );

		return is_int( $done ) ? $done : 0;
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
