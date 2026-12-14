<?php
/**
 * `wp editorialorbit tasks backfill` (R230, EO-WF-018) and `tasks get` (EO-CORE-016, R700),
 * codebase.md §8.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Tasks\Cli;

use Closure;
use EditorialOrbit\Core\Cli\Command;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskBackfill;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use InvalidArgumentException;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Creates tasks for unpublished posts that existed before EditorialOrbit. Registered with the
 * Workflows module (only when WP-CLI runs).
 */
final class TasksCommand extends Command {

	/**
	 * Default posts per batch.
	 */
	public const BATCH = 100;

	/**
	 * Largest batch.
	 */
	public const BATCH_MAX = 1000;

	/**
	 * Returns the backfill (resolved when the command runs).
	 *
	 * @var Closure(): TaskBackfill
	 */
	private Closure $backfill;

	/**
	 * Returns the task repository (resolved when the command runs).
	 *
	 * @var Closure(): TaskRepository|null
	 */
	private ?Closure $tasks;

	/**
	 * Build the command.
	 *
	 * @param Closure      $backfill Returns the backfill.
	 * @param Closure|null $tasks    Returns the task repository.
	 * @phpstan-param Closure(): TaskBackfill $backfill
	 * @phpstan-param (Closure(): TaskRepository)|null $tasks
	 */
	public function __construct( Closure $backfill, ?Closure $tasks = null ) {
		$this->backfill = $backfill;
		$this->tasks    = $tasks;
	}

	/**
	 * Fields `tasks get` prints, in order.
	 */
	public const GET_FIELDS = array( 'id', 'title', 'status', 'post_type', 'post_id', 'campaign_id', 'assignee_id', 'planned_at', 'due_at', 'published_at', 'origin', 'locale', 'translation_group', 'created_at', 'updated_at' );

	/**
	 * Print one task, archived or not, with its locale and translation group (EO-CORE-016).
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Task ID.
	 *
	 * [--fields=<fields>]
	 * : Comma-separated fields. Default: all.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp editorialorbit tasks get 42 --format=json
	 *     wp editorialorbit tasks get 42 --fields=id,locale,translation_group
	 *
	 * @param array<int, string>   $args       `<id>`.
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function get( array $args, array $assoc_args ): void {
		$id   = isset( $args[0] ) && ctype_digit( $args[0] ) ? (int) $args[0] : 0;
		$task = null === $this->tasks || $id <= 0 ? null : ( $this->tasks )()->get( $id );
		if ( null === $task ) {
			$this->fail( 'No task with that ID.' );
			return;
		}

		$this->print_items( $assoc_args, array( self::row( $task ) ), self::fields( $assoc_args ) );
	}

	/**
	 * The fields asked for (`--fields`), known ones only, in the asked order.
	 *
	 * @param array<string, mixed> $assoc_args Flags.
	 * @return list<string>
	 */
	public static function fields( array $assoc_args ): array {
		if ( ! isset( $assoc_args['fields'] ) || ! is_string( $assoc_args['fields'] ) ) {
			return self::GET_FIELDS;
		}
		$asked = array_values( array_intersect( array_map( 'trim', explode( ',', $assoc_args['fields'] ) ), self::GET_FIELDS ) );

		return array() === $asked ? self::GET_FIELDS : $asked;
	}

	/**
	 * One task as a CLI row.
	 *
	 * @param Task $task Task.
	 * @return array<string, string|int|null>
	 */
	public static function row( Task $task ): array {
		return array(
			'id'                => $task->id,
			'title'             => $task->title,
			'status'            => $task->status,
			'post_type'         => $task->post_type,
			'post_id'           => $task->post_id,
			'campaign_id'       => $task->campaign_id,
			'assignee_id'       => $task->assignee_id,
			'planned_at'        => $task->planned_at,
			'due_at'            => $task->due_at,
			'published_at'      => $task->published_at,
			'origin'            => $task->origin,
			'locale'            => $task->locale,
			'translation_group' => $task->translation_group,
			'created_at'        => $task->created_at,
			'updated_at'        => $task->updated_at,
		);
	}

	/**
	 * Create tasks for unpublished posts of gated types that have none. Published, scheduled
	 * and private posts are left alone. Each post gets its task as if it were saved: its
	 * workflow starts and its text opens in the editor.
	 *
	 * ## OPTIONS
	 *
	 * [--post-type=<type>]
	 * : Only this post type (it must go through approval). Default: every gated type.
	 *
	 * [--batch=<n>]
	 * : Posts per batch (1 to 1000).
	 * ---
	 * default: 100
	 * ---
	 *
	 * [--dry-run]
	 * : Count the posts without creating any task.
	 *
	 * [--format=<format>]
	 * : Output format of the counts.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp editorialorbit tasks backfill --dry-run
	 *     wp editorialorbit tasks backfill --post-type=post --batch=50 --user=admin
	 *
	 * @param array<int, string>   $args       Positional arguments (none).
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function backfill( array $args, array $assoc_args ): void {
		unset( $args );

		$backfill  = ( $this->backfill )();
		$post_type = isset( $assoc_args['post-type'] ) && is_string( $assoc_args['post-type'] ) ? sanitize_key( $assoc_args['post-type'] ) : null;
		$batch     = isset( $assoc_args['batch'] ) && is_numeric( $assoc_args['batch'] ) ? (int) $assoc_args['batch'] : self::BATCH;
		if ( $batch < 1 || $batch > self::BATCH_MAX ) {
			$this->fail( sprintf( 'Give a --batch from 1 to %d.', self::BATCH_MAX ) );
			return;
		}

		try {
			$types = $backfill->types( $post_type );
		} catch ( InvalidArgumentException $error ) {
			$this->fail( $error->getMessage() );
			return;
		}
		if ( array() === $types ) {
			$this->success( 'No post type goes through approval, so there is nothing to do.' );
			return;
		}

		$counts    = $backfill->counts( $types );
		$published = array_sum( array_column( $counts, 'published' ) );

		if ( ! empty( $assoc_args['dry-run'] ) ) {
			$this->print_items( $assoc_args, $counts, array( 'post_type', 'unpublished', 'published' ) );
			$this->success( sprintf( 'Dry run: %1$d unpublished posts would get a task; %2$d published posts are left alone.', array_sum( array_column( $counts, 'unpublished' ) ), $published ) );
			return;
		}

		$totals = self::run( $backfill, $types, $batch, static fn( string $line ) => WP_CLI::log( $line ) );

		$this->print_items(
			$assoc_args,
			array(
				array(
					'created'   => $totals['created'],
					'skipped'   => $totals['skipped'],
					'published' => $published,
					'batches'   => $totals['batches'],
				),
			),
			array( 'created', 'skipped', 'published', 'batches' )
		);
		$this->success( sprintf( 'Created %1$d tasks; skipped %2$d posts; left %3$d published posts alone.', $totals['created'], $totals['skipped'], $published ) );
	}

	/**
	 * Run batches until no post is left.
	 *
	 * @param TaskBackfill $backfill The backfill.
	 * @param string[]     $types    Post types.
	 * @param int          $batch    Batch size.
	 * @param callable     $progress Called with a line after each batch.
	 * @return array{created: int, skipped: int, batches: int}
	 * @phpstan-param (callable(string): void)|null $progress
	 */
	public static function run( TaskBackfill $backfill, array $types, int $batch, ?callable $progress = null ): array {
		$totals = array(
			'created' => 0,
			'skipped' => 0,
			'batches' => 0,
		);
		$after  = 0;

		do {
			$result = $backfill->run_batch( $types, $after, $batch );
			if ( 0 === $result['posts'] ) {
				break;
			}

			++$totals['batches'];
			$totals['created'] += $result['created'];
			$totals['skipped'] += $result['skipped'];
			$after              = $result['last_id'];

			if ( null !== $progress ) {
				$progress( sprintf( 'Batch %1$d: %2$d tasks created, %3$d posts skipped.', $totals['batches'], $result['created'], $result['skipped'] ) );
			}
			if ( function_exists( 'wp_cache_flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
		} while ( $result['posts'] >= $batch );

		return $totals;
	}
}
