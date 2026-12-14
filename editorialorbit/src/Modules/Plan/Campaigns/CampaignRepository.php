<?php
/**
 * Campaigns and their task links (`eorb_campaigns`, `eorb_task_campaigns`).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Campaigns;

use EditorialOrbit\Core\Capabilities\Lookups\CampaignFacts;
use EditorialOrbit\Core\Capabilities\Lookups\CampaignLookup;
use EditorialOrbit\Core\Database\DatabaseException;
use EditorialOrbit\Core\Database\ReadMemo;
use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * The only SQL for campaigns, including the campaign columns of `eorb_tasks`
 * (`campaign_id`, primary campaign) and the linked campaigns. Also answers CampaignLookup for
 * the `eorb_view_campaign` meta capability (capabilities.md §3).
 *
 * @phpstan-type TaskRow array{task_id: int, campaign_id: int, status: string, overdue: bool, planned_at?: string|null, published_at?: string|null}
 */
class CampaignRepository extends Repository implements CampaignLookup {

	/**
	 * Column formats for writes.
	 *
	 * @var array<string, string>
	 */
	private const COLUMNS = array(
		'parent_id'           => '%d',
		'path'                => '%s',
		'depth'               => '%d',
		'title'               => '%s',
		'description'         => '%s',
		'color'               => '%s',
		'start_date'          => '%s',
		'end_date'            => '%s',
		'owner_id'            => '%d',
		'status'              => '%s',
		'completed_at'        => '%s',
		'health'              => '%s',
		'health_manual'       => '%d',
		'health_note'         => '%s',
		'health_updated_at'   => '%s',
		'inherit_from_parent' => '%d',
		'members'             => '%s',
		'template_id'         => '%d',
		'created_by'          => '%d',
		'created_at'          => '%s',
		'updated_at'          => '%s',
		'deleted_at'          => '%s',
	);

	/**
	 * Rows read in this request, by ID (soft-deleted ones included).
	 *
	 * @var array<int, Campaign|null>
	 */
	private array $cache = array();

	/**
	 * Facts for `eorb_view_campaign`: the owner and the effective members (effective_members()).
	 * A campaign with no members list is open to everyone with `eorb_view_plan`, so every role
	 * counts as a member (R89).
	 *
	 * @param int $id Campaign ID.
	 */
	public function find( int $id ): ?CampaignFacts {
		$campaign = $this->get( $id );
		if ( null === $campaign ) {
			return null;
		}

		$members = $this->effective_members( $campaign );
		if ( null === $members ) {
			return new CampaignFacts( $campaign->id, $campaign->owner_id, array(), array_keys( wp_roles()->get_names() ) );
		}

		return new CampaignFacts( $campaign->id, $campaign->owner_id, $members['users'], $members['roles'] );
	}

	/**
	 * The campaign whose members and labels apply (EO-PLAN-024): the campaign itself when it
	 * doesn't inherit or is top level, else the nearest ancestor that doesn't inherit (or the
	 * top-level one).
	 *
	 * @param Campaign $campaign Campaign.
	 */
	public function inheritance_source( Campaign $campaign ): Campaign {
		$source = $campaign;
		$guard  = 0;
		while ( $source->inherit_from_parent && null !== $source->parent_id && $guard < Campaign::MAX_DEPTH + 1 ) {
			$parent_campaign = $this->get( $source->parent_id );
			if ( null === $parent_campaign ) {
				break;
			}
			$source = $parent_campaign;
			++$guard;
		}

		return $source;
	}

	/**
	 * Who can see and edit the campaign after inheritance; null = not restricted (R89).
	 *
	 * @param Campaign $campaign Campaign.
	 * @return array{users: list<int>, roles: list<string>}|null
	 */
	public function effective_members( Campaign $campaign ): ?array {
		$members = $this->inheritance_source( $campaign )->members;
		if ( null === $members ) {
			return null;
		}

		/**
		 * Filters a campaign's members after inheritance (EO-PLAN-024). Not called for
		 * campaigns open to everyone with `eorb_view_plan` (no members list).
		 *
		 * @param array{users: list<int>, roles: list<string>} $members  Users and roles.
		 * @param Campaign                                     $campaign The campaign.
		 */
		$filtered = apply_filters( 'eorb_campaign_members', $members, $campaign );
		if ( ! is_array( $filtered ) ) {
			return $members;
		}

		return Campaign::members_from( (string) wp_json_encode( $filtered ) );
	}

	/**
	 * One campaign.
	 *
	 * @param int  $id           Campaign ID.
	 * @param bool $with_deleted Also return a soft-deleted campaign.
	 */
	public function get( int $id, bool $with_deleted = false ): ?Campaign {
		if ( $id <= 0 ) {
			return null;
		}

		if ( ! array_key_exists( $id, $this->cache ) ) {
			$this->prime_hinted();
		}

		if ( ! array_key_exists( $id, $this->cache ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single-row read, cached per request above.
			$row                = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table( 'campaigns' ), $id ), ARRAY_A );
			$this->cache[ $id ] = is_array( $row ) ? Campaign::from_row( $row ) : null;
		}

		$campaign = $this->cache[ $id ];
		if ( null === $campaign || ( ! $with_deleted && $campaign->is_deleted() ) ) {
			return null;
		}

		return $campaign;
	}

	/**
	 * A task list is being read (ReadMemo hint `campaigns`): read its campaigns and their
	 * parents, up to the nesting limit, in one query per level instead of one per campaign.
	 */
	private function prime_hinted(): void {
		if ( ! ReadMemo::active() ) {
			return;
		}

		$ids = ReadMemo::hinted( 'campaigns' );
		for ( $level = 0; $level <= Campaign::MAX_DEPTH && array() !== $ids; $level++ ) {
			$ids = array_values( array_filter( $ids, fn( int $id ): bool => ! array_key_exists( $id, $this->cache ) ) );
			if ( array() === $ids ) {
				return;
			}
			$this->get_many( $ids );
			$parents = array();
			foreach ( $ids as $id ) {
				$campaign = $this->cache[ $id ] ?? null;
				if ( null !== $campaign && null !== $campaign->parent_id ) {
					$parents[] = $campaign->parent_id;
				}
			}
			$ids = array_values( array_unique( $parents ) );
		}
	}

	/**
	 * Live campaigns by ID, in the order asked.
	 *
	 * @param int[] $ids IDs.
	 * @return list<Campaign>
	 */
	public function get_many( array $ids ): array {
		$ids     = self::clean_ids( $ids );
		$missing = array_values( array_filter( $ids, fn( int $id ): bool => ! array_key_exists( $id, $this->cache ) ) );

		if ( array() !== $missing ) {
			$placeholders = implode( ',', array_fill( 0, count( $missing ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built above.
			$rows = $this->db->get_results( $this->db->prepare( "SELECT * FROM %i WHERE id IN ($placeholders)", array_merge( array( $this->table( 'campaigns' ) ), $missing ) ), ARRAY_A );
			foreach ( $missing as $id ) {
				$this->cache[ $id ] = null;
			}
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$this->cache[ (int) $row['id'] ] = Campaign::from_row( $row );
			}
		}

		$out = array();
		foreach ( $ids as $id ) {
			$campaign = $this->cache[ $id ] ?? null;
			if ( null !== $campaign && ! $campaign->is_deleted() ) {
				$out[] = $campaign;
			}
		}

		return $out;
	}

	/**
	 * Every live campaign (campaign lists are small: tree, filters, roll-ups).
	 *
	 * @return list<Campaign>
	 */
	public function all_live(): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one list read.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE deleted_at IS NULL ORDER BY path ASC, title ASC, id ASC', $this->table( 'campaigns' ) ), ARRAY_A );

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$campaign                     = Campaign::from_row( $row );
			$this->cache[ $campaign->id ] = $campaign;
			$out[]                        = $campaign;
		}

		return $out;
	}

	/**
	 * IDs of the live campaigns matching the list filters, ordered by start date then title.
	 *
	 * @param string   $status `active`, `completed` or `all`.
	 * @param int|null $parent_id Null for any; 0 for top level; an ID for its direct children.
	 * @param string   $search Text in the title ('' for all).
	 * @return list<int>
	 */
	public function search_ids( string $status, ?int $parent_id, string $search ): array {
		$where = array( 'deleted_at IS NULL' );
		$args  = array( $this->table( 'campaigns' ) );

		if ( 'all' !== $status ) {
			$where[] = 'status = %s';
			$args[]  = $status;
		}
		if ( 0 === $parent_id ) {
			$where[] = 'parent_id IS NULL';
		} elseif ( null !== $parent_id ) {
			$where[] = 'parent_id = %d';
			$args[]  = $parent_id;
		}
		if ( '' !== $search ) {
			$where[] = 'title LIKE %s';
			$args[]  = '%' . $this->db->esc_like( $search ) . '%';
		}

		$sql = 'SELECT id FROM %i WHERE ' . implode( ' AND ', $where ) . ' ORDER BY start_date IS NULL, start_date ASC, title ASC, id ASC';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the WHERE parts are fixed strings with placeholders.
		$ids = $this->db->get_col( $this->db->prepare( $sql, $args ) );

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Insert a campaign, then write its path (`{parent path}{id}/`) and depth.
	 *
	 * @param array<string, string|int|null> $data   Column => value.
	 * @param Campaign|null                  $parent_campaign Parent campaign.
	 * @throws DatabaseException When a write fails.
	 */
	public function insert( array $data, ?Campaign $parent_campaign ): int {
		$now  = $this->now();
		$data = array_intersect_key( $data, self::COLUMNS );
		$data = array_merge(
			$data,
			array(
				'parent_id'  => null === $parent_campaign ? null : $parent_campaign->id,
				'depth'      => null === $parent_campaign ? 0 : $parent_campaign->depth + 1,
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		$data = array_filter( $data, static fn( $value ): bool => null !== $value );

		$id = $this->insert_row( 'campaigns', $data, $this->formats( $data ) );
		$this->update( $id, array( 'path' => ( null === $parent_campaign ? '/' : $parent_campaign->path ) . $id . '/' ), false );

		return $id;
	}

	/**
	 * Update columns (null writes NULL).
	 *
	 * @param int                            $id      Campaign ID.
	 * @param array<string, string|int|null> $changes Column => value.
	 * @param bool                           $touch   Also set `updated_at`.
	 * @throws DatabaseException When the update fails.
	 */
	public function update( int $id, array $changes, bool $touch = true ): void {
		$changes = array_intersect_key( $changes, self::COLUMNS );
		if ( $touch && ! isset( $changes['updated_at'] ) ) {
			$changes['updated_at'] = $this->now();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- single-row write.
		$result = $this->db->update( $this->table( 'campaigns' ), $changes, array( 'id' => $id ), $this->formats( $changes ), array( '%d' ) );
		unset( $this->cache[ $id ] );

		if ( false === $result ) {
			throw new DatabaseException( esc_html( sprintf( 'Update of campaign %d failed: %s', $id, $this->db->last_error ) ) );
		}
	}

	/**
	 * IDs of the live descendants of a campaign (not the campaign itself), shallowest first.
	 *
	 * @param Campaign $campaign Campaign.
	 * @return list<int>
	 */
	public function descendant_ids( Campaign $campaign ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- subtree read on the path index.
		$ids = $this->db->get_col(
			$this->db->prepare(
				'SELECT id FROM %i WHERE deleted_at IS NULL AND path LIKE %s AND id <> %d ORDER BY depth ASC, id ASC',
				$this->table( 'campaigns' ),
				$this->db->esc_like( $campaign->path ) . '%',
				$campaign->id
			)
		);

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Live child counts by parent ID.
	 *
	 * @param int[] $ids Parent IDs.
	 * @return array<int, int>
	 */
	public function child_counts( array $ids ): array {
		$ids = self::clean_ids( $ids );
		if ( array() === $ids ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built above.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT parent_id, COUNT(*) AS n FROM %i WHERE deleted_at IS NULL AND parent_id IN ($placeholders) GROUP BY parent_id", array_merge( array( $this->table( 'campaigns' ) ), $ids ) ), ARRAY_A );

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (int) $row['parent_id'] ] = (int) $row['n'];
		}

		return $out;
	}

	/**
	 * Soft-delete campaigns.
	 *
	 * @param int[] $ids Campaign IDs.
	 * @throws DatabaseException When the write fails.
	 */
	public function soft_delete( array $ids ): void {
		$ids = self::clean_ids( $ids );
		if ( array() === $ids ) {
			return;
		}

		$now          = $this->now();
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built above.
		$result = $this->db->query( (string) $this->db->prepare( "UPDATE %i SET deleted_at = %s, updated_at = %s WHERE id IN ($placeholders) AND deleted_at IS NULL", array_merge( array( $this->table( 'campaigns' ), $now, $now ), $ids ) ) );

		foreach ( $ids as $id ) {
			unset( $this->cache[ $id ] );
		}

		if ( false === $result ) {
			throw new DatabaseException( esc_html( 'Campaign delete failed: ' . $this->db->last_error ) );
		}
	}

	/**
	 * Move a campaign's sub-campaigns up one level: its children take its parent, and every
	 * descendant's path and depth are rewritten in one statement (EO-PLAN-023).
	 *
	 * @param Campaign      $campaign The campaign being deleted.
	 * @param Campaign|null $parent_campaign   Its parent (null = top level).
	 * @return list<int> IDs of the direct children moved up.
	 * @throws DatabaseException When a write fails.
	 */
	public function move_children_up( Campaign $campaign, ?Campaign $parent_campaign ): array {
		$table    = $this->table( 'campaigns' );
		$children = $this->direct_child_ids( $campaign->id );
		if ( array() === $children ) {
			return array();
		}

		$new_prefix = null === $parent_campaign ? '/' : $parent_campaign->path;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- subtree rewrite on the path index.
		$rewrite = $this->db->query(
			(string) $this->db->prepare(
				'UPDATE %i SET path = CONCAT(%s, SUBSTRING(path, %d)), depth = depth - 1, updated_at = %s WHERE path LIKE %s AND id <> %d',
				$table,
				$new_prefix,
				strlen( $campaign->path ) + 1,
				$this->now(),
				$this->db->esc_like( $campaign->path ) . '%',
				$campaign->id
			)
		);

		if ( null === $parent_campaign ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- re-parent the direct children.
			$reparent = $this->db->query( (string) $this->db->prepare( 'UPDATE %i SET parent_id = NULL WHERE parent_id = %d', $table, $campaign->id ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- re-parent the direct children.
			$reparent = $this->db->query( (string) $this->db->prepare( 'UPDATE %i SET parent_id = %d WHERE parent_id = %d', $table, $parent_campaign->id, $campaign->id ) );
		}

		$this->cache = array();

		if ( false === $rewrite || false === $reparent ) {
			throw new DatabaseException( esc_html( 'Moving sub-campaigns up failed: ' . $this->db->last_error ) );
		}

		return $children;
	}

	/**
	 * Move a campaign and its whole subtree under a new parent (or to the top level) in one
	 * statement, so the campaign's parent, and every path and depth below it, change together
	 * (EO-PLAN-022, data-model.md §3.3). Soft-deleted rows under it are rewritten too, so their
	 * paths stay true.
	 *
	 * @param Campaign      $campaign        The campaign to move.
	 * @param Campaign|null $parent_campaign The new parent (null = top level).
	 * @return int How many descendants moved with it.
	 * @throws DatabaseException When the write fails.
	 */
	public function move_subtree( Campaign $campaign, ?Campaign $parent_campaign ): int {
		$old_prefix = substr( $campaign->path, 0, -1 * strlen( $campaign->id . '/' ) );
		$new_prefix = null === $parent_campaign ? '/' : $parent_campaign->path;
		$new_depth  = null === $parent_campaign ? 0 : $parent_campaign->depth + 1;
		$moved      = count( $this->descendant_ids( $campaign ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- subtree rewrite on the path index, one statement.
		$result = $this->db->query(
			(string) $this->db->prepare(
				'UPDATE %i SET path = CONCAT(%s, SUBSTRING(path, %d)), depth = CAST(depth AS SIGNED) + %d, parent_id = CASE WHEN id = %d THEN NULLIF(%d, 0) ELSE parent_id END, updated_at = %s WHERE path LIKE %s',
				$this->table( 'campaigns' ),
				$new_prefix,
				strlen( $old_prefix ) + 1,
				$new_depth - $campaign->depth,
				$campaign->id,
				null === $parent_campaign ? 0 : $parent_campaign->id,
				$this->now(),
				$this->db->esc_like( $campaign->path ) . '%'
			)
		);

		$this->cache = array();

		if ( false === $result ) {
			throw new DatabaseException( esc_html( 'Moving the campaign failed: ' . $this->db->last_error ) );
		}

		return $moved;
	}

	/**
	 * The deepest live campaign in a subtree (the campaign itself when it has none below it).
	 *
	 * @param Campaign $campaign Top of the subtree.
	 */
	public function deepest_in( Campaign $campaign ): Campaign {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one row on the path index.
		$row = $this->db->get_row(
			$this->db->prepare(
				'SELECT * FROM %i WHERE deleted_at IS NULL AND path LIKE %s ORDER BY depth DESC, id ASC LIMIT 1',
				$this->table( 'campaigns' ),
				$this->db->esc_like( $campaign->path ) . '%'
			),
			ARRAY_A
		);

		return is_array( $row ) ? Campaign::from_row( $row ) : $campaign;
	}

	/**
	 * Remove every task link to these campaigns: primary (`eorb_tasks.campaign_id` → NULL) and
	 * linked rows. Tasks themselves are never deleted (EO-PLAN-011).
	 *
	 * @param int[] $ids Campaign IDs.
	 * @return list<int> IDs of the tasks that lost a link.
	 * @throws DatabaseException When a write fails.
	 */
	public function unlink_tasks( array $ids ): array {
		$ids = self::clean_ids( $ids );
		if ( array() === $ids ) {
			return array();
		}

		$task_ids     = $this->task_ids( $ids );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built above.
		$primary = $this->db->query( (string) $this->db->prepare( "UPDATE %i SET campaign_id = NULL, updated_at = %s WHERE campaign_id IN ($placeholders)", array_merge( array( $this->table( 'tasks' ), $this->now() ), $ids ) ) );
		$linked  = $this->db->query( (string) $this->db->prepare( "DELETE FROM %i WHERE campaign_id IN ($placeholders)", array_merge( array( $this->table( 'task_campaigns' ) ), $ids ) ) );
		// phpcs:enable

		if ( false === $primary || false === $linked ) {
			throw new DatabaseException( esc_html( 'Unlinking tasks failed: ' . $this->db->last_error ) );
		}

		return $task_ids;
	}

	/**
	 * Distinct IDs of the live tasks linked (primary or linked) to any of these campaigns.
	 *
	 * @param int[] $campaign_ids Campaign IDs.
	 * @return list<int>
	 */
	public function task_ids( array $campaign_ids ): array {
		return array_values( array_unique( array_map( static fn( array $row ): int => $row['task_id'], $this->task_rows( $campaign_ids ) ) ) );
	}

	/**
	 * One row per (live task, campaign) link for these campaigns, with the task's status,
	 * whether it is overdue (the same rule as the Plan `overdue` filter), and its planned and
	 * published times (UTC) for the on-time rate.
	 *
	 * @param int[] $campaign_ids Campaign IDs.
	 * @return list<TaskRow>
	 */
	public function task_rows( array $campaign_ids ): array {
		$campaign_ids = self::clean_ids( $campaign_ids );
		if ( array() === $campaign_ids ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $campaign_ids ), '%d' ) );
		$sql          = "SELECT x.task_id, x.campaign_id, t.status, (t.is_overdue = 1 OR (t.due_at IS NOT NULL AND t.due_at < %s AND t.status <> 'published')) AS overdue, t.planned_at, t.published_at
			FROM (
				SELECT id AS task_id, campaign_id FROM %i WHERE campaign_id IN ($placeholders)
				UNION
				SELECT task_id, campaign_id FROM %i WHERE campaign_id IN ($placeholders)
			) x
			INNER JOIN %i t ON t.id = x.task_id
			WHERE t.archived_at IS NULL
			ORDER BY x.task_id ASC";
		$args         = array_merge(
			array( $this->now(), $this->table( 'tasks' ) ),
			$campaign_ids,
			array( $this->table( 'task_campaigns' ) ),
			$campaign_ids,
			array( $this->table( 'tasks' ) )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- placeholders built above.
		$rows = $this->db->get_results( $this->db->prepare( $sql, $args ), ARRAY_A );

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'task_id'      => (int) $row['task_id'],
				'campaign_id'  => (int) $row['campaign_id'],
				'status'       => (string) $row['status'],
				'overdue'      => (bool) (int) $row['overdue'],
				'planned_at'   => self::datetime_or_null( $row['planned_at'] ?? null ),
				'published_at' => self::datetime_or_null( $row['published_at'] ?? null ),
			);
		}

		return $out;
	}

	/**
	 * Linked (secondary) campaign IDs of tasks.
	 *
	 * @param int[] $task_ids Task IDs.
	 * @return array<int, list<int>> Task ID => campaign IDs.
	 */
	public function linked_ids( array $task_ids ): array {
		$task_ids = self::clean_ids( $task_ids );
		if ( array() === $task_ids ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $task_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built above.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT task_id, campaign_id FROM %i WHERE task_id IN ($placeholders) ORDER BY created_at ASC, campaign_id ASC", array_merge( array( $this->table( 'task_campaigns' ) ), $task_ids ) ), ARRAY_A );

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (int) $row['task_id'] ][] = (int) $row['campaign_id'];
		}

		return $out;
	}

	/**
	 * Replace a task's linked campaigns.
	 *
	 * @param int   $task_id      Task ID.
	 * @param int[] $campaign_ids Campaign IDs.
	 * @throws DatabaseException When a write fails.
	 */
	public function set_linked( int $task_id, array $campaign_ids ): void {
		$campaign_ids = self::clean_ids( $campaign_ids );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one task's rows.
		$result = $this->db->query( (string) $this->db->prepare( 'DELETE FROM %i WHERE task_id = %d', $this->table( 'task_campaigns' ), $task_id ) );
		if ( false === $result ) {
			throw new DatabaseException( esc_html( 'Linked campaigns delete failed: ' . $this->db->last_error ) );
		}

		$now = $this->now();
		foreach ( $campaign_ids as $campaign_id ) {
			$this->insert_row(
				'task_campaigns',
				array(
					'task_id'     => $task_id,
					'campaign_id' => $campaign_id,
					'created_at'  => $now,
				),
				array( '%d', '%d', '%s' )
			);
		}
	}

	/**
	 * Forget cached rows.
	 */
	public function forget(): void {
		$this->cache = array();
	}

	/**
	 * A stored UTC date-time, or null when empty.
	 *
	 * @param mixed $value Column value.
	 */
	private static function datetime_or_null( $value ): ?string {
		$value = is_string( $value ) ? $value : '';

		return '' === $value || str_starts_with( $value, '0000-00-00' ) ? null : $value;
	}

	/**
	 * Live direct child IDs.
	 *
	 * @param int $id Parent ID.
	 * @return list<int>
	 */
	private function direct_child_ids( int $id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- children read.
		$ids = $this->db->get_col( $this->db->prepare( 'SELECT id FROM %i WHERE parent_id = %d AND deleted_at IS NULL ORDER BY id ASC', $this->table( 'campaigns' ), $id ) );

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Formats for columns.
	 *
	 * @param array<string, mixed> $data Column => value.
	 * @return list<string>
	 */
	private function formats( array $data ): array {
		$out = array();
		foreach ( array_keys( $data ) as $column ) {
			$out[] = self::COLUMNS[ $column ] ?? '%s';
		}

		return $out;
	}

	/**
	 * Positive unique integers.
	 *
	 * @param array<mixed> $ids Raw IDs.
	 * @return list<int>
	 */
	private static function clean_ids( array $ids ): array {
		$out = array();
		foreach ( $ids as $id ) {
			if ( is_numeric( $id ) && (int) $id > 0 ) {
				$out[] = (int) $id;
			}
		}

		return array_values( array_unique( $out ) );
	}
}
