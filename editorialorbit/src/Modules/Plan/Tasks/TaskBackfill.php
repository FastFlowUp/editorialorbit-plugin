<?php
/**
 * Tasks for unpublished posts that existed before EditorialOrbit (R230, EO-WF-018).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Tasks;

use InvalidArgumentException;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Gives every unpublished post of a gated type that has no task its task, in batches, through
 * the same path as a save (GatedPostTasks::after_insert_post() → PostLinker::ensure_task()), so
 * each gets its workflow run and its post text in the editor (R229). Published, scheduled and
 * private posts are left alone. Runs only when someone runs `wp editorialorbit tasks backfill`.
 */
class TaskBackfill {

	/**
	 * Statuses counted as published (left alone, R230).
	 *
	 * @var list<string>
	 */
	public const PUBLISHED_STATUSES = array( 'publish', 'future', 'private' );

	/**
	 * Build the backfill.
	 *
	 * @param TaskMaintenanceRepository $repository Posts without a task.
	 * @param PostLinker                $linker     Gated types.
	 * @param GatedPostTasks            $gated      The save path that creates the task.
	 * @param TaskRepository            $tasks      Tasks.
	 */
	public function __construct( private TaskMaintenanceRepository $repository, private PostLinker $linker, private GatedPostTasks $gated, private TaskRepository $tasks ) {}

	/**
	 * The post types to fill: every gated type, or the one asked for.
	 *
	 * @param string|null $post_type One post type, or null for all gated types.
	 * @return list<string>
	 * @throws InvalidArgumentException When the type isn't gated.
	 */
	public function types( ?string $post_type ): array {
		$gated = $this->linker->gated_post_types();
		if ( null === $post_type || '' === $post_type ) {
			return $gated;
		}
		if ( ! in_array( $post_type, $gated, true ) ) {
			throw new InvalidArgumentException( sprintf( '"%s" doesn\'t go through approval, so its posts get no tasks.', esc_html( $post_type ) ) );
		}

		return array( $post_type );
	}

	/**
	 * Per type: unpublished posts that would get a task, and published posts left alone.
	 *
	 * @param string[] $types Post types.
	 * @return list<array{post_type: string, unpublished: int, published: int}>
	 */
	public function counts( array $types ): array {
		$rows = array();
		foreach ( $types as $type ) {
			$rows[] = array(
				'post_type'   => $type,
				'unpublished' => $this->repository->count_without_task( array( $type ), array() ),
				'published'   => $this->repository->count_without_task( array( $type ), self::PUBLISHED_STATUSES ),
			);
		}

		return $rows;
	}

	/**
	 * Create the tasks of one batch of posts after a post ID.
	 *
	 * @param string[] $types    Post types.
	 * @param int      $after_id Cursor.
	 * @param int      $limit    Batch size.
	 * @return array{posts: int, created: int, skipped: int, last_id: int}
	 */
	public function run_batch( array $types, int $after_id, int $limit ): array {
		$ids    = $this->repository->posts_without_task( $types, array(), $after_id, $limit );
		$result = array(
			'posts'   => count( $ids ),
			'created' => 0,
			'skipped' => 0,
			'last_id' => array() === $ids ? $after_id : (int) end( $ids ),
		);

		foreach ( $ids as $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post instanceof WP_Post ) {
				++$result['skipped'];
				continue;
			}

			$this->gated->after_insert_post( $post_id, $post );
			$this->tasks->forget();
			if ( null !== $this->tasks->find_by_post( $post_id ) ) {
				++$result['created'];
			} else {
				++$result['skipped'];
			}
		}

		return $result;
	}
}
