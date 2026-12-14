<?php
/**
 * Preview copies on this site (R38, R47d, EO-WF-034).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Previews;

use Closure;
use EditorialOrbit\Support\Dates;
use EditorialOrbit\Support\Json;
use RuntimeException;
use WP_Error;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * A preview copy is a real post with status `eorb-preview`, the same post type, author, terms
 * and featured image as the task's post, and post meta `_eorb_preview_of_task`. There is at
 * most one per task on this site (`eorb_preview_copies.site_id = 0`); previewing again updates
 * it in place. It never carries `_eorb_task_id`, so it is never a task's linked post, and the
 * linked post is never touched. Copies are deleted 24 hours after their last preview, and any
 * `eorb-preview` post without a live row is deleted once it is 48 hours old.
 *
 * Knows nothing about tasks or editor content: the Workflows editor hands it the post fields.
 *
 * @phpstan-type CopyFields array{post_type: string, post_title: string, post_content: string, post_excerpt?: string, post_author?: int, terms?: array<string, list<int>>, thumbnail_id?: int|null, content_hash?: string|null}
 */
class PreviewCopies {

	/**
	 * Post meta linking a copy to its task (data-model.md §5).
	 */
	public const META = '_eorb_preview_of_task';

	/**
	 * A copy goes this long after its last preview.
	 */
	public const KEEP_SECONDS = DAY_IN_SECONDS;

	/**
	 * A copy without a live row goes once it is this old.
	 */
	public const ORPHAN_SECONDS = 2 * DAY_IN_SECONDS;

	private const BATCH = 100;

	/**
	 * Rows.
	 *
	 * @var PreviewRepository
	 */
	private PreviewRepository $repository;

	/**
	 * Current Unix time.
	 *
	 * @var Closure(): int
	 */
	private Closure $clock;

	/**
	 * Build the service.
	 *
	 * @param PreviewRepository $repository Rows.
	 * @param Closure|null      $clock      Returns the Unix time; `time()` when null.
	 * @phpstan-param (Closure(): int)|null $clock
	 */
	public function __construct( PreviewRepository $repository, ?Closure $clock = null ) {
		$this->repository = $repository;
		$this->clock      = $clock ?? static fn(): int => time();
	}

	/**
	 * Set the clock (tests).
	 *
	 * @param Closure $clock Returns the Unix time.
	 * @phpstan-param Closure(): int $clock
	 */
	public function set_clock( Closure $clock ): void {
		$this->clock = $clock;
	}

	/**
	 * Whether a post is a preview copy.
	 *
	 * @param mixed $post Post.
	 */
	public static function is_copy( $post ): bool {
		return $post instanceof WP_Post && PreviewRepository::STATUS === $post->post_status;
	}

	/**
	 * Create or refresh the task's copy on this site.
	 *
	 * @param int   $task_id Task.
	 * @param array $fields  Post fields of the copy.
	 * @phpstan-param CopyFields $fields
	 * @return array{post_id: int, created: bool}
	 * @throws RuntimeException When WordPress refuses the post.
	 */
	public function save( int $task_id, array $fields ): array {
		$now      = ( $this->clock )();
		$now_db   = gmdate( Dates::DB_FORMAT, $now );
		$existing = $this->existing_post( $task_id );

		$data = array(
			'post_type'      => $fields['post_type'],
			'post_status'    => PreviewRepository::STATUS,
			'post_title'     => $fields['post_title'],
			'post_content'   => $fields['post_content'],
			'post_excerpt'   => $fields['post_excerpt'] ?? '',
			'post_name'      => 'eorb-preview-' . $task_id,
			'comment_status' => 'closed',
			'ping_status'    => 'closed',
		);
		if ( isset( $fields['post_author'] ) && $fields['post_author'] > 0 ) {
			$data['post_author'] = $fields['post_author'];
		}

		if ( null === $existing ) {
			$result = wp_insert_post( wp_slash( $data ), true );
		} else {
			$data['ID'] = $existing;
			$result     = wp_update_post( wp_slash( $data ), true );
		}

		if ( $result instanceof WP_Error ) {
			throw new RuntimeException( esc_html( $result->get_error_message() ) );
		}
		$post_id = $result;

		$this->set_terms( $post_id, $fields['post_type'], $fields['terms'] ?? array() );

		$thumbnail = $fields['thumbnail_id'] ?? null;
		if ( null !== $thumbnail && $thumbnail > 0 ) {
			set_post_thumbnail( $post_id, $thumbnail );
		} else {
			delete_post_thumbnail( $post_id );
		}

		$hash = $fields['content_hash'] ?? null;
		update_post_meta(
			$post_id,
			self::META,
			wp_slash(
				Json::encode(
					array(
						'master_id'         => 0,
						'task_id'           => $task_id,
						'content_hash'      => $hash,
						'last_previewed_at' => Dates::to_iso( $now_db ),
					)
				)
			)
		);

		$this->repository->save( $task_id, 0, $post_id, $hash, $now_db, gmdate( Dates::DB_FORMAT, $now + self::KEEP_SECONDS ) );

		$created = null === $existing;

		/**
		 * Fires after a preview copy was created or refreshed on this site (hooks.md).
		 *
		 * @param int  $post_id The copy.
		 * @param int  $task_id Its task.
		 * @param bool $created Whether it was created (false: updated in place).
		 */
		do_action( 'eorb_preview_copy_saved', $post_id, $task_id, $created );

		return array(
			'post_id' => $post_id,
			'created' => $created,
		);
	}

	/**
	 * The task of a copy, from its live row.
	 *
	 * @param int $post_id Copy post.
	 */
	public function task_of( int $post_id ): ?int {
		$row = $this->repository->find_by_post( $post_id );

		return null === $row ? null : $row['task_id'];
	}

	/**
	 * Job `eorb_preview_cleanup` and `wp editorialorbit previews cleanup`: delete copies 24 h after
	 * their last preview (with their revisions), then `eorb-preview` posts older than 48 h
	 * without a live row. Idempotent.
	 *
	 * @return array{copies: int, orphans: int}
	 */
	public function cleanup(): array {
		$now     = ( $this->clock )();
		$now_db  = gmdate( Dates::DB_FORMAT, $now );
		$copies  = 0;
		$orphans = 0;

		do {
			$rows = $this->repository->due( $now_db, self::BATCH );
			foreach ( $rows as $row ) {
				if ( null !== $row['remote_post_id'] && $this->delete_copy( $row['remote_post_id'] ) ) {
					++$copies;
				}
				$this->repository->mark_deleted( $row['id'], $now_db );
			}
			$found = count( $rows );
		} while ( self::BATCH === $found );

		$before = gmdate( Dates::DB_FORMAT, $now - self::ORPHAN_SECONDS );
		do {
			$ids     = $this->repository->orphan_post_ids( $before, self::BATCH );
			$deleted = 0;
			foreach ( $ids as $id ) {
				if ( $this->delete_copy( $id ) ) {
					++$deleted;
				}
			}
			$orphans += $deleted;
			$found    = count( $ids );
		} while ( self::BATCH === $found && $deleted > 0 );

		return array(
			'copies'  => $copies,
			'orphans' => $orphans,
		);
	}

	/**
	 * The live copy of a task, when its post still exists as a copy.
	 *
	 * @param int $task_id Task.
	 */
	private function existing_post( int $task_id ): ?int {
		$row = $this->repository->find( $task_id, 0 );
		if ( null === $row || null === $row['remote_post_id'] ) {
			return null;
		}

		return self::is_copy( get_post( $row['remote_post_id'] ) ) ? $row['remote_post_id'] : null;
	}

	/**
	 * Delete a copy permanently with its revisions; never any other post.
	 *
	 * @param int $post_id Post.
	 */
	private function delete_copy( int $post_id ): bool {
		if ( ! self::is_copy( get_post( $post_id ) ) ) {
			return false;
		}

		return wp_delete_post( $post_id, true ) instanceof WP_Post;
	}

	/**
	 * Give the copy the post's terms, in every taxonomy of its post type.
	 *
	 * @param int                      $post_id   Copy.
	 * @param string                   $post_type Its post type.
	 * @param array<string, list<int>> $terms    Taxonomy => term IDs.
	 */
	private function set_terms( int $post_id, string $post_type, array $terms ): void {
		foreach ( get_object_taxonomies( $post_type ) as $taxonomy ) {
			$ids = array_values( array_filter( array_map( 'intval', $terms[ $taxonomy ] ?? array() ), static fn( int $id ): bool => $id > 0 ) );
			wp_set_object_terms( $post_id, $ids, $taxonomy );
		}
	}
}
