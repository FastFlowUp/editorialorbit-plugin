<?php
/**
 * The `posts` export: posts and their tasks as CSV or WXR (EO-PLAN-042, `POST /posts/export`).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Transfer;

use EditorialOrbit\Core\Exports\ExportType;
use EditorialOrbit\Core\Exports\FileFormat;
use EditorialOrbit\Core\Exports\ParamColumns;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use WP_Post;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Written by `eorb_export_csv` in batches of 200 posts, oldest ID first, as the person who
 * asked may read them. Parameters: `format` (`csv` or `wxr`), `columns[]` (CSV), `post_type[]`,
 * `status[]`, `from`, `to` (published date, inclusive), `category` (term ID), `campaign`
 * (campaign ID, with its sub-campaigns).
 */
final class PostsExport implements ExportType, ParamColumns, FileFormat {

	/**
	 * `eorb_exports.type`.
	 */
	public const TYPE = 'posts';

	/**
	 * Who may export (Settings › Import & export).
	 */
	public const CAPABILITY = 'eorb_manage_settings';

	/**
	 * Posts per run.
	 */
	public const BATCH = 200;

	/**
	 * Statuses never exported.
	 *
	 * @var list<string>
	 */
	private const SKIPPED_STATUSES = array( 'trash', 'auto-draft', 'inherit', 'eorb-preview' );

	/**
	 * Build the type.
	 *
	 * @param PostColumns    $columns Columns.
	 * @param TaskRepository $tasks   Tasks (campaign filter).
	 */
	public function __construct( private PostColumns $columns, private TaskRepository $tasks ) {}

	/**
	 * {@inheritDoc}
	 */
	public function capability(): string {
		return self::CAPABILITY;
	}

	/**
	 * {@inheritDoc}
	 */
	public function columns(): array {
		return $this->columns->headers( $this->columns->clean( array() ) );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $params The stored export parameters.
	 */
	public function columns_for( array $params ): array {
		return $this->columns->headers( $this->columns->clean( $params['columns'] ?? array() ) );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $params The stored export parameters.
	 */
	public function file_name( array $params ): string {
		return 'posts-' . gmdate( 'Y-m-d' ) . '.' . $this->extension( $params );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $params The stored export parameters.
	 */
	public function extension( array $params ): string {
		return 'wxr' === ( $params['format'] ?? 'csv' ) ? 'xml' : 'csv';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $params The stored export parameters.
	 */
	public function batch_size( array $params ): int {
		return self::BATCH;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $params The stored export parameters.
	 */
	public function open( array $params ): string {
		return WxrWriter::open();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $params The stored export parameters.
	 */
	public function close( array $params ): string {
		return WxrWriter::close();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $params The stored export parameters.
	 * @param string|null          $cursor  Page number of the next batch.
	 * @param int                  $limit   Most rows.
	 * @param int                  $user_id Who asked.
	 */
	public function rows( array $params, ?string $cursor, int $limit, int $user_id ): array {
		$page  = null === $cursor ? 1 : max( 1, (int) $cursor );
		$query = new WP_Query( $this->query_args( $params, $page, $limit ) );
		$wxr   = 'xml' === $this->extension( $params );
		$keys  = $this->columns->clean( $params['columns'] ?? array() );
		$rows  = array();

		foreach ( $query->posts as $post ) {
			if ( ! $post instanceof WP_Post || ! user_can( $user_id, 'read_post', $post->ID ) ) {
				continue;
			}
			if ( $wxr ) {
				$rows[] = array( WxrWriter::item( $post, $this->extra_meta( $post ) ) );
				continue;
			}
			$cells  = $this->columns->values( $post, $keys );
			$rows[] = array_map( static fn( string $key ): string => $cells[ $key ] ?? '', $keys );
		}

		return array(
			'rows'   => $rows,
			'cursor' => count( $query->posts ) < $limit ? null : (string) ( $page + 1 ),
		);
	}

	/**
	 * How many posts match (for the "N posts" line before exporting).
	 *
	 * @param array<string, mixed> $params Filters.
	 */
	public function count( array $params ): int {
		$args                  = $this->query_args( $params, 1, 1 );
		$args['no_found_rows'] = false;
		$args['fields']        = 'ids';
		$query                 = new WP_Query( $args );

		return (int) $query->found_posts;
	}

	/**
	 * The query for one page.
	 *
	 * @param array<string, mixed> $params Filters.
	 * @param int                  $page   Page.
	 * @param int                  $limit  Posts per page.
	 * @return array<string, mixed>
	 */
	public function query_args( array $params, int $page, int $limit ): array {
		$types = array_values( array_filter( (array) ( $params['post_type'] ?? array() ), static fn( $type ): bool => is_string( $type ) && post_type_exists( $type ) ) );
		$all   = array_values( array_diff( array_keys( get_post_stati() ), self::SKIPPED_STATUSES ) );
		$stati = array_values( array_intersect( array_filter( (array) ( $params['status'] ?? array() ), 'is_string' ), $all ) );

		$args = array(
			'post_type'           => array() === $types ? array( 'post' ) : $types,
			'post_status'         => array() === $stati ? $all : $stati,
			'posts_per_page'      => $limit,
			'paged'               => $page,
			'orderby'             => 'ID',
			'order'               => 'ASC',
			'ignore_sticky_posts' => true,
			'no_found_rows'       => true,
			'suppress_filters'    => false,
		);

		$range = array( 'inclusive' => true );
		foreach ( array(
			'from' => 'after',
			'to'   => 'before',
		) as $param => $edge ) {
			$value = isset( $params[ $param ] ) && is_string( $params[ $param ] ) ? $params[ $param ] : '';
			if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
				$range[ $edge ] = $value;
			}
		}
		if ( count( $range ) > 1 ) {
			$args['date_query'] = array( $range );
		}

		$category = isset( $params['category'] ) && is_numeric( $params['category'] ) ? (int) $params['category'] : 0;
		if ( $category > 0 ) {
			$args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- the screen's category filter.
				array(
					'taxonomy' => 'category',
					'field'    => 'term_id',
					'terms'    => array( $category ),
				),
			);
		}

		$campaign = isset( $params['campaign'] ) && is_numeric( $params['campaign'] ) ? (int) $params['campaign'] : 0;
		if ( $campaign > 0 ) {
			$args['post__in'] = $this->campaign_posts( $campaign );
		}

		return $args;
	}

	/**
	 * The posts of a campaign's tasks (with its sub-campaigns); `[0]` when there are none.
	 *
	 * @param int $campaign_id Campaign.
	 * @return list<int>
	 */
	private function campaign_posts( int $campaign_id ): array {
		$campaigns = $this->columns->campaigns();
		$campaign  = null === $campaigns ? null : $campaigns->get( $campaign_id );
		if ( null === $campaigns || null === $campaign ) {
			return array( 0 );
		}

		$ids   = array_merge( array( $campaign_id ), $campaigns->descendant_ids( $campaign ) );
		$posts = array();
		foreach ( $this->tasks->get_many( $campaigns->task_ids( $ids ) ) as $task ) {
			if ( null !== $task->post_id ) {
				$posts[] = $task->post_id;
			}
		}

		return array() === $posts ? array( 0 ) : array_values( array_unique( $posts ) );
	}

	/**
	 * EditorialOrbit's extras as post meta for WXR: custom fields under their keys, the
	 * campaign and the external key.
	 *
	 * @param WP_Post $post Post.
	 * @return array<string, string>
	 */
	private function extra_meta( WP_Post $post ): array {
		$keys = array( 'campaign', 'external_key' );
		foreach ( array_keys( $this->columns->fields() ) as $key ) {
			$keys[] = 'field:' . $key;
		}

		$values = $this->columns->values( $post, $keys );
		$out    = array();
		foreach ( $values as $key => $value ) {
			if ( 'campaign' === $key ) {
				$out['_eorb_campaign'] = $value;
			} elseif ( 'external_key' === $key ) {
				$out[ PostColumns::EXTERNAL_KEY_META ] = $value;
			} else {
				$out[ substr( $key, 6 ) ] = $value;
			}
		}

		return $out;
	}
}
