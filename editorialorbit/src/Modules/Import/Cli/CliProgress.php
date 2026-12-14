<?php
/**
 * A WP-CLI progress bar per import phase (EO-IMP-004: progress per entity).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import\Cli;

use WP_CLI\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Wraps `WP_CLI\Utils\make_progress_bar()`: one bar per phase, ticked by batch.
 */
final class CliProgress {

	/**
	 * The bar (`cli\progress\Bar` or `WP_CLI\NoOp`).
	 *
	 * @var mixed
	 */
	private $bar = null;

	/**
	 * Records ticked so far.
	 *
	 * @var int
	 */
	private int $done = 0;

	/**
	 * Advance to `$done` of `$total`.
	 *
	 * @param string $phase Phase.
	 * @param int    $done  Records done.
	 * @param int    $total Records in the phase.
	 */
	public function tick( string $phase, int $done, int $total ): void {
		if ( null === $this->bar ) {
			$this->bar  = Utils\make_progress_bar( $phase, $total );
			$this->done = 0;
		}
		$step = max( 0, $done - $this->done );
		if ( $step > 0 && is_object( $this->bar ) && method_exists( $this->bar, 'tick' ) ) {
			$this->bar->tick( $step );
		}
		$this->done = $done;
	}

	/**
	 * Close the current bar.
	 */
	public function finish(): void {
		if ( is_object( $this->bar ) && method_exists( $this->bar, 'finish' ) ) {
			$this->bar->finish();
		}
		$this->bar = null;
	}
}
