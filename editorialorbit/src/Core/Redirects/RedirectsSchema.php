<?php
/**
 * The redirects table (data-model.md "Redirects table", EO-CORE-022, M9-T04).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Redirects;

use EditorialOrbit\Core\Database\DatabaseException;
use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * `eorb_redirects` has its own version option, `eorb_redirects_db_version` (R905), like the
 * Sites, SSO and Agents tables: it is created on activation, on `admin_init` when the version
 * is behind, on `wp_initialize_site`, and before the first write. The front end never creates
 * it: with no table (version 0) the matcher does nothing.
 */
final class RedirectsSchema extends Repository {

	public const VERSION        = 1;
	public const VERSION_OPTION = 'eorb_redirects_db_version';
	public const TABLE          = 'eorb_redirects';

	/**
	 * The table body.
	 */
	public static function body(): string {
		return <<<'SQL'
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  source_path varchar(2048) NOT NULL,
  source_hash char(32) NOT NULL,
  ignore_query tinyint(1) unsigned NOT NULL DEFAULT 0,
  ignore_slash tinyint(1) unsigned NOT NULL DEFAULT 1,
  target_type varchar(8) NOT NULL DEFAULT 'url',
  target_url varchar(2048) NOT NULL DEFAULT '',
  target_post_id bigint(20) unsigned NULL DEFAULT NULL,
  target_hash char(32) NOT NULL DEFAULT '',
  status_code smallint(3) unsigned NOT NULL DEFAULT 301,
  enabled tinyint(1) unsigned NOT NULL DEFAULT 1,
  origin varchar(12) NOT NULL DEFAULT 'manual',
  note varchar(255) NOT NULL DEFAULT '',
  target_missing tinyint(1) unsigned NOT NULL DEFAULT 0,
  hits bigint(20) unsigned NOT NULL DEFAULT 0,
  last_hit_at datetime NULL DEFAULT NULL,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY source_hash (source_hash),
  KEY target_post_id (target_post_id),
  KEY target_hash (target_hash),
  KEY enabled_origin (enabled,origin),
  KEY created_at (created_at)
SQL;
	}

	/**
	 * Whether the table is at the current version.
	 */
	public static function is_current(): bool {
		return self::VERSION <= (int) get_option( self::VERSION_OPTION, 0 );
	}

	/**
	 * Create the table when the version is behind. Safe to call often.
	 *
	 * @throws DatabaseException When the table can't be created.
	 */
	public function maybe_install(): void {
		if ( ! self::is_current() ) {
			$this->install();
		}
	}

	/**
	 * Create or upgrade the table (dbDelta never drops anything) and record the version.
	 *
	 * @throws DatabaseException When the table is still missing afterwards.
	 */
	public function install(): void {
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		$table                = $this->db->prefix . self::TABLE;
		$this->db->last_error = '';
		dbDelta( "CREATE TABLE {$table} (\n" . self::body() . "\n) " . $this->db->get_charset_collate() . ';' );

		if ( ! $this->exists() ) {
			throw new DatabaseException( esc_html( sprintf( 'Redirects table not created. %s', $this->db->last_error ) ) );
		}

		update_option( self::VERSION_OPTION, self::VERSION, true );
	}

	/**
	 * Whether the table exists.
	 */
	public function exists(): bool {
		$table = $this->db->prefix . self::TABLE;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema check.
		return $table === $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $table ) ) );
	}

	/**
	 * Drop the table and its options (uninstall with "delete data").
	 */
	public function drop(): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall.
		$this->db->query( (string) $this->db->prepare( 'DROP TABLE IF EXISTS %i', $this->db->prefix . self::TABLE ) );
		delete_option( self::VERSION_OPTION );
		delete_option( RedirectsRepository::STATE_OPTION );
		delete_option( RedirectsSettings::OPTION );
		delete_option( RedirectImportJob::OPTION );
		delete_option( RedirectImportJob::LOCK_OPTION );
	}
}
