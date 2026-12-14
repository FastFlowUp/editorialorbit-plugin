<?php
/**
 * Base for the report repositories: turns ReportFilters into SQL conditions.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Reports;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Every condition is built with placeholders and returned with its arguments, so the caller
 * prepares one statement. Aliases: `t` = `eorb_tasks` (may be NULL in a LEFT JOIN), `p` =
 * `wp_posts` (may be NULL for a task without a post).
 */
abstract class ReportsRepository extends Repository {

	/**
	 * Campaign IDs a filter covers, with their sub-campaigns when asked (EO-PLAN-020).
	 *
	 * @param array<int, int> $ids         Campaign IDs.
	 * @param bool            $include_sub Whether sub-campaigns count.
	 * @return list<int>
	 */
	public function campaign_scope( array $ids, bool $include_sub ): array {
		if ( array() === $ids || ! $include_sub ) {
			return $ids;
		}

		$likes = array();
		$args  = array( $this->table( 'campaigns' ) );
		foreach ( $ids as $id ) {
			$likes[] = 'path LIKE %s';
			$args[]  = '%/' . (int) $id . '/%';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- placeholders built above.
		$found = $this->db->get_col( $this->db->prepare( 'SELECT id FROM %i WHERE deleted_at IS NULL AND (' . implode( ' OR ', $likes ) . ')', $args ) );

		return array_values( array_unique( array_merge( $ids, array_map( 'intval', $found ) ) ) );
	}

	/**
	 * SQL conditions (joined with AND) for the content filters, without the date range.
	 *
	 * @param ReportFilters $filters Filters.
	 * @param string        $t       Tasks alias.
	 * @param string        $p       Posts alias.
	 * @return array{0: string, 1: list<string|int>} Condition (`1=1` when empty) and its arguments.
	 */
	protected function scope_sql( ReportFilters $filters, string $t = 't', string $p = 'p' ): array {
		$where = array();
		$args  = array();

		if ( array() !== $filters->post_types ) {
			$where[] = "COALESCE({$p}.post_type, {$t}.post_type) IN (" . self::placeholders( $filters->post_types, '%s' ) . ')';
			$args    = array_merge( $args, $filters->post_types );
		}

		if ( array() !== $filters->authors ) {
			$where[] = "COALESCE({$p}.post_author, {$t}.assignee_id, {$t}.created_by) IN (" . self::placeholders( $filters->authors ) . ')';
			$args    = array_merge( $args, $filters->authors );
		}

		if ( array() !== $filters->workflows ) {
			$where[] = "EXISTS (SELECT 1 FROM %i wr WHERE wr.task_id = {$t}.id AND wr.workflow_id IN (" . self::placeholders( $filters->workflows ) . '))';
			$args    = array_merge( $args, array( $this->table( 'workflow_runs' ) ), $filters->workflows );
		}

		if ( array() !== $filters->labels ) {
			$in      = self::placeholders( $filters->labels );
			$where[] = "(EXISTS (SELECT 1 FROM %i ot WHERE ot.object_type = 'task' AND ot.object_id = {$t}.id AND ot.term_taxonomy_id IN ({$in}))"
				. " OR EXISTS (SELECT 1 FROM %i ltr WHERE ltr.object_id = {$p}.ID AND ltr.term_taxonomy_id IN ({$in})))";
			$args    = array_merge( $args, array( $this->table( 'object_terms' ) ), $filters->labels, array( $this->db->term_relationships ), $filters->labels );
		}

		$campaigns = $this->campaign_scope( $filters->campaigns, $filters->include_sub_campaigns );
		if ( array() !== $campaigns ) {
			$in      = self::placeholders( $campaigns );
			$where[] = "({$t}.campaign_id IN ({$in}) OR EXISTS (SELECT 1 FROM %i tc WHERE tc.task_id = {$t}.id AND tc.campaign_id IN ({$in})))";
			$args    = array_merge( $args, $campaigns, array( $this->table( 'task_campaigns' ) ), $campaigns );
		}

		foreach ( array(
			'category' => $filters->categories,
			'post_tag' => $filters->tags,
		) as $taxonomy => $term_ids ) {
			if ( array() === $term_ids ) {
				continue;
			}
			$alias   = 'category' === $taxonomy ? 'ctr' : 'gtr';
			$where[] = "EXISTS (SELECT 1 FROM %i {$alias} INNER JOIN %i {$alias}x ON {$alias}x.term_taxonomy_id = {$alias}.term_taxonomy_id WHERE {$alias}.object_id = {$p}.ID AND {$alias}x.taxonomy = %s AND {$alias}x.term_id IN (" . self::placeholders( $term_ids ) . '))';
			$args    = array_merge( $args, array( $this->db->term_relationships, $this->db->term_taxonomy, $taxonomy ), $term_ids );
		}

		if ( null !== $filters->word_count_min || null !== $filters->word_count_max ) {
			$where[] = "EXISTS (SELECT 1 FROM %i wc WHERE wc.task_id = {$t}.id AND wc.word_count BETWEEN %d AND %d)";
			$args    = array_merge( $args, array( $this->table( 'contents' ), (int) ( $filters->word_count_min ?? 0 ), (int) ( $filters->word_count_max ?? 4294967295 ) ) );
		}

		if ( null !== $filters->ai_assisted ) {
			$where[] = "COALESCE({$t}.ai_assisted, 0) = %d";
			$args[]  = $filters->ai_assisted ? 1 : 0;
		}

		if ( null !== $filters->published_from ) {
			$where[] = "{$p}.post_date >= %s";
			$args[]  = $filters->published_from . ' 00:00:00';
		}
		if ( null !== $filters->published_to ) {
			$where[] = "{$p}.post_date < %s";
			$args[]  = ReportFilters::shift( $filters->published_to, 1 ) . ' 00:00:00';
		}

		return array( array() === $where ? '1=1' : implode( ' AND ', $where ), $args );
	}

	/**
	 * `%d, %d, …` for a list.
	 *
	 * @param array<int, mixed> $values      Values.
	 * @param string            $placeholder Placeholder.
	 */
	protected static function placeholders( array $values, string $placeholder = '%d' ): string {
		return implode( ', ', array_fill( 0, max( 1, count( $values ) ), $placeholder ) );
	}
}
