<?php
/**
 * `wp editorialorbit analytics …` (jobs.md, EO-ANA-004, EO-ANA-024).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Cli;

use Closure;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Modules\Analytics\Decay\DecayScanner;
use EditorialOrbit\Modules\Analytics\Sync\SyncService;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Runs a sync or the losing-traffic scan now, in this process.
 */
final class AnalyticsCommand {

	/**
	 * Build the command.
	 *
	 * @param Closure $container Returns the container.
	 * @phpstan-param Closure(): Container $container
	 */
	public function __construct( private Closure $container ) {}

	/**
	 * Fetch Google Analytics and Search Console data now.
	 *
	 * ## OPTIONS
	 *
	 * [--source=<source>]
	 * : `ga4`, `gsc` or `both`.
	 * ---
	 * default: both
	 * ---
	 *
	 * @param array<int, string>    $args  Positional.
	 * @param array<string, string> $assoc Options.
	 */
	public function sync( array $args, array $assoc ): void {
		unset( $args );
		$sync    = ( $this->container )()->get( SyncService::class );
		$source  = $assoc['source'] ?? 'both';
		$sources = 'both' === $source ? SyncService::SOURCES : array( $source );
		foreach ( $sources as $one ) {
			if ( ! in_array( $one, SyncService::SOURCES, true ) ) {
				WP_CLI::error( 'Use --source=ga4, gsc or both.' );
			}
			$run = $sync->run_inline( $one, 'manual' );
			if ( null === $run ) {
				WP_CLI::warning( sprintf( '%s: not started (not set up, waiting for a reconnect, or already running).', $one ) );
				continue;
			}
			WP_CLI::success( sprintf( '%s: run %s finished.', $one, $run ) );
		}
	}

	/**
	 * Run the losing-traffic scan now.
	 *
	 * @param array<int, string>    $args  Positional.
	 * @param array<string, string> $assoc Options.
	 */
	public function scan( array $args, array $assoc ): void {
		unset( $args, $assoc );
		$result = ( $this->container )()->get( DecayScanner::class )->scan( null, 'manual' );
		if ( 'not_enough_data' === $result['status'] ) {
			WP_CLI::warning( 'Not enough data yet: the scan needs at least 8 weeks of numbers.' );
			return;
		}
		WP_CLI::success( sprintf( 'Scanned %d posts; %d losing traffic, %d new.', $result['scanned'], $result['flagged'], count( $result['new'] ) ) );
	}
}
