<?php
/**
 * `wp editorialorbit images`: Optimise existing images from the command line (EO-IMG-014).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Images\Cli;

use EditorialOrbit\Modules\Images\Bulk\BulkOptimiser;
use EditorialOrbit\Modules\Images\ImageRepository;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the same per-image work as the background job, in the foreground with a progress bar.
 */
final class ImagesCommand {

	/**
	 * `(): BulkOptimiser`.
	 *
	 * @var \Closure
	 */
	private \Closure $bulk;

	/**
	 * `(): ImageRepository`.
	 *
	 * @var \Closure
	 */
	private \Closure $images;

	/**
	 * Build the command.
	 *
	 * @param \Closure $bulk   `(): BulkOptimiser`.
	 * @param \Closure $images `(): ImageRepository`.
	 */
	public function __construct( \Closure $bulk, \Closure $images ) {
		$this->bulk   = $bulk;
		$this->images = $images;
	}

	/**
	 * Optimise existing images with the current settings.
	 *
	 * ## OPTIONS
	 *
	 * [--ids=<ids>]
	 * : Comma-separated attachment IDs. Default: every image.
	 *
	 * [--again]
	 * : Also optimise images done with older settings.
	 *
	 * [--dry-run]
	 * : List what would change; write nothing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp editorialorbit images optimise --dry-run
	 *     wp editorialorbit images optimise --ids=12,13
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Flags.
	 */
	public function optimise( array $args, array $assoc_args ): void {
		unset( $args );
		$bulk = ( $this->bulk )();
		$repo = ( $this->images )();
		if ( ! $bulk instanceof BulkOptimiser || ! $repo instanceof ImageRepository ) {
			WP_CLI::error( 'Image optimisation isn\'t running.' );
		}

		$again   = isset( $assoc_args['again'] );
		$dry_run = isset( $assoc_args['dry-run'] );

		if ( isset( $assoc_args['ids'] ) ) {
			$ids = array_values( array_filter( array_map( 'intval', explode( ',', (string) $assoc_args['ids'] ) ) ) );
			sort( $ids );
		} else {
			$ids   = array();
			$after = 0;
			do {
				$batch = $repo->ids_after( $after, 500 );
				$ids   = array_merge( $ids, $batch );
				$after = array() === $batch ? $after : (int) end( $batch );
				$full  = 500 === count( $batch );
			} while ( $full );
		}

		$state          = BulkOptimiser::state();
		$state['state'] = 'running';
		$state['again'] = $again;
		$state['total'] = count( $ids );
		foreach ( array( 'done', 'skipped', 'failed', 'saved_bytes', 'before_bytes', 'after_id' ) as $key ) {
			$state[ $key ] = 0;
		}
		$state['seconds'] = 0.0;
		$state['latest']  = array();

		$progress = \WP_CLI\Utils\make_progress_bar( $dry_run ? 'Checking images' : 'Optimising images', count( $ids ) );
		foreach ( array_chunk( $ids, BulkOptimiser::BATCH ) as $chunk ) {
			$before = $state['done'] + $state['skipped'] + $state['failed'];
			$state  = $bulk->batch( $state, $chunk, 0, 'cli', $dry_run );
			$after  = $state['done'] + $state['skipped'] + $state['failed'];
			for ( $i = $before; $i < $after; $i++ ) {
				$progress->tick(); // @phpstan-ignore-line -- wp-cli's progress bar class isn't in the stubs.
			}
		}
		$progress->finish(); // @phpstan-ignore-line -- wp-cli's progress bar class isn't in the stubs.

		if ( $dry_run ) {
			WP_CLI::success( sprintf( '%d images would be optimised, %d skipped. Nothing was written.', $state['done'], $state['skipped'] ) );
			return;
		}

		WP_CLI::success( sprintf( '%d optimised, %d skipped, %d failed. Saved %s.', $state['done'], $state['skipped'], $state['failed'], size_format( $state['saved_bytes'] ) ) );
	}
}
