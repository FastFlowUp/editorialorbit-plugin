<?php
/**
 * Reads and writes for the delete-all-data uninstall (EO-CORE-011).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Finds what EditorialOrbit stored outside its own tables, by prefix: `eorb_` options,
 * transients and meta keys, `_eorb_` hidden meta keys, `eorb-*` post statuses and the
 * `editorialorbit-*` Action Scheduler groups. Only Uninstaller uses it.
 */
class UninstallRepository extends Repository {

	/**
	 * The preview-copy post status (data-model.md §4).
	 */
	public const PREVIEW_STATUS = 'eorb-preview';

	/**
	 * Action Scheduler group prefix (jobs.md §1).
	 */
	private const GROUP_PREFIX = 'editorialorbit-';

	/**
	 * Option names on this site: `eorb_*`, and transients and site transients named `eorb_*`
	 * (single-site WordPress keeps site transients in the options table too).
	 *
	 * @return list<string>
	 */
	public function option_names(): array {
		return $this->names( $this->db->options, 'option_name', array( '', '_transient_', '_transient_timeout_', '_site_transient_', '_site_transient_timeout_' ) );
	}

	/**
	 * Network option names of the current network (multisite): `eorb_*` and site transients.
	 *
	 * @return list<string>
	 */
	public function network_option_names(): array {
		if ( ! is_multisite() ) {
			return array();
		}

		$like  = array();
		$args  = array( $this->db->sitemeta, get_current_network_id() );
		$where = array();
		foreach ( array( '', '_site_transient_', '_site_transient_timeout_' ) as $prefix ) {
			$where[] = 'meta_key LIKE %s';
			$like[]  = $this->db->esc_like( $prefix . 'eorb_' ) . '%';
		}
		array_push( $args, ...$like );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- uninstall; every value is a placeholder.
		$names = $this->db->get_col( $this->db->prepare( 'SELECT DISTINCT meta_key FROM %i WHERE site_id = %d AND (' . implode( ' OR ', $where ) . ')', ...$args ) );

		return array_values( array_map( 'strval', $names ) );
	}

	/**
	 * Meta keys of one meta table that start with `eorb_` or `_eorb_`, or with a per-site
	 * prefix (user options are stored as `{blog_prefix}eorb_*`).
	 *
	 * @param string             $type     `post`, `term`, `comment` or `user`.
	 * @param array<int, string> $prefixes Key prefixes before `eorb_`, e.g. `''`, `'_'`, `'wp_2_'`.
	 * @return list<string>
	 */
	public function meta_keys( string $type, array $prefixes ): array {
		$table = _get_meta_table( $type );
		if ( false === $table ) {
			return array();
		}

		return $this->names( $table, 'meta_key', $prefixes );
	}

	/**
	 * IDs of preview copies (`eorb-preview` posts), a batch at a time.
	 *
	 * @param int $limit Most IDs.
	 * @return list<int>
	 */
	public function preview_post_ids( int $limit ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall.
		$ids = $this->db->get_col( $this->db->prepare( 'SELECT ID FROM %i WHERE post_status = %s ORDER BY ID LIMIT %d', $this->db->posts, self::PREVIEW_STATUS, $limit ) );

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Move every post in an EditorialOrbit status (`eorb-*`, not preview copies) to `draft`.
	 * Content is kept.
	 *
	 * @return list<int> IDs of the posts changed.
	 */
	public function reset_post_statuses(): array {
		$like = $this->db->esc_like( 'eorb-' ) . '%';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall.
		$ids = $this->db->get_col( $this->db->prepare( 'SELECT ID FROM %i WHERE post_status LIKE %s AND post_status <> %s', $this->db->posts, $like, self::PREVIEW_STATUS ) );
		$ids = array_values( array_map( 'intval', $ids ) );

		if ( array() !== $ids ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall; caches are cleaned by the caller.
			$this->db->query( (string) $this->db->prepare( "UPDATE %i SET post_status = 'draft' WHERE post_status LIKE %s AND post_status <> %s", $this->db->posts, $like, self::PREVIEW_STATUS ) );
		}

		return $ids;
	}

	/**
	 * Delete every Action Scheduler action, log and group of the EditorialOrbit groups on this
	 * site. Works whether or not Action Scheduler is loaded (it isn't while a plugin is deleted).
	 *
	 * @return int Actions deleted.
	 */
	public function delete_jobs(): int {
		$actions = $this->db->prefix . 'actionscheduler_actions';
		$groups  = $this->db->prefix . 'actionscheduler_groups';
		$logs    = $this->db->prefix . 'actionscheduler_logs';

		if ( ! $this->table_exists( $actions ) || ! $this->table_exists( $groups ) ) {
			return 0;
		}

		$like = $this->db->esc_like( self::GROUP_PREFIX ) . '%';

		if ( $this->table_exists( $logs ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall.
			$this->db->query( (string) $this->db->prepare( 'DELETE l FROM %i l INNER JOIN %i a ON a.action_id = l.action_id INNER JOIN %i g ON g.group_id = a.group_id WHERE g.slug LIKE %s', $logs, $actions, $groups, $like ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall.
		$deleted = $this->db->query( (string) $this->db->prepare( 'DELETE a FROM %i a INNER JOIN %i g ON g.group_id = a.group_id WHERE g.slug LIKE %s', $actions, $groups, $like ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall.
		$this->db->query( (string) $this->db->prepare( 'DELETE FROM %i WHERE slug LIKE %s', $groups, $like ) );

		// Action Scheduler keeps group IDs in the object cache for 10 minutes; ours are gone now.
		if ( wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( 'action_scheduler_groups' );
		}

		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Whether this site has EditorialOrbit data (a schema version or settings).
	 */
	public function has_data(): bool {
		return false !== get_option( Migrator::VERSION_OPTION, false ) || false !== get_option( 'eorb_settings_general', false );
	}

	/**
	 * Distinct values of a name column that start with `{prefix}eorb_` for any of the prefixes.
	 *
	 * @param string             $table    Table.
	 * @param string             $column   Column.
	 * @param array<int, string> $prefixes Prefixes before `eorb_`.
	 * @return list<string>
	 */
	private function names( string $table, string $column, array $prefixes ): array {
		if ( array() === $prefixes ) {
			return array();
		}

		$where = array();
		$args  = array( $column, $table );
		foreach ( $prefixes as $prefix ) {
			$where[] = '%i LIKE %s';
			array_push( $args, $column, $this->db->esc_like( $prefix . 'eorb_' ) . '%' );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- uninstall; every value is a placeholder.
		$names = $this->db->get_col( $this->db->prepare( 'SELECT DISTINCT %i FROM %i WHERE ' . implode( ' OR ', $where ), ...$args ) );

		return array_values( array_map( 'strval', $names ) );
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Full table name.
	 */
	private function table_exists( string $table ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall.
		return $table === $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $table ) ) );
	}
}
