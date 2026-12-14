<?php
/**
 * `wp editorialorbit storage offload|status|copy-back` (EO-STO-006, EO-STO-009).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Storage\Cli;

use EditorialOrbit\Core\Cli\Command;
use EditorialOrbit\Modules\Storage\Jobs\BulkOffloadJob;
use EditorialOrbit\Modules\Storage\Jobs\CopyBackJob;
use EditorialOrbit\Modules\Storage\Rest\StorageController;
use EditorialOrbit\Modules\Storage\StorageService;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the same batch jobs as the screen, synchronously.
 */
final class StorageCommand extends Command {

	/**
	 * Build it.
	 *
	 * @param BulkOffloadJob    $bulk       Bulk offload.
	 * @param CopyBackJob       $copy_back  Copy back.
	 * @param StorageController $controller Status shape.
	 */
	public function __construct( private BulkOffloadJob $bulk, private CopyBackJob $copy_back, private StorageController $controller ) {}

	/**
	 * Move existing media to the bucket.
	 *
	 * ## OPTIONS
	 *
	 * [--batch=<number>]
	 * : Files per batch.
	 * ---
	 * default: 25
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp editorialorbit storage offload --batch=100
	 *
	 * @param array<int, string>   $args       Positional arguments (none).
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function offload( array $args, array $assoc_args ): void {
		unset( $args );
		if ( ! StorageService::test_passed() ) {
			$this->fail( __( 'Run Test connection first.', 'editorialorbit' ) );
			return;
		}

		$status = $this->bulk->run_all( max( 1, (int) ( $assoc_args['batch'] ?? 25 ) ) );
		/* translators: 1: files moved, 2: files that failed. */
		$this->success( sprintf( __( 'Moved %1$d files to storage; %2$d couldn\'t be moved.', 'editorialorbit' ), $status['done'], $status['failed'] ) );
	}

	/**
	 * Copy bucket-only files back to this server.
	 *
	 * ## OPTIONS
	 *
	 * [--batch=<number>]
	 * : Files per batch.
	 * ---
	 * default: 25
	 * ---
	 *
	 * @subcommand copy-back
	 *
	 * @param array<int, string>   $args       Positional arguments (none).
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function copy_back( array $args, array $assoc_args ): void {
		unset( $args );
		$status = $this->copy_back->run_all( max( 1, (int) ( $assoc_args['batch'] ?? 25 ) ) );
		/* translators: 1: files copied, 2: files that failed. */
		$this->success( sprintf( __( 'Copied %1$d files back; %2$d couldn\'t be copied.', 'editorialorbit' ), $status['done'], $status['failed'] ) );
	}

	/**
	 * Show offload totals and job progress.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * @param array<int, string>   $args       Positional arguments (none).
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function status( array $args, array $assoc_args ): void {
		unset( $args );
		$status = $this->controller->status_data();
		$items  = array(
			array(
				'configured' => $status['configured'] ? 'yes' : 'no',
				'paused'     => $status['paused'] ? 'yes' : 'no',
				'files'      => $status['totals']['attachments'],
				'offloaded'  => $status['totals']['offloaded'],
				'failed'     => $status['totals']['failed'],
				'local_only' => $status['totals']['local_only'],
				'bulk'       => $status['bulk']['state'],
				'copy_back'  => $status['copy_back']['state'],
			),
		);

		$this->print_items( $assoc_args, $items, array_keys( $items[0] ) );
	}
}
