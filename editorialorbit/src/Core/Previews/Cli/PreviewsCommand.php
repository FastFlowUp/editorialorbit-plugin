<?php
/**
 * `wp editorialorbit previews cleanup` (codebase.md §5, EO-WF-034).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Previews\Cli;

use EditorialOrbit\Core\Cli\Command;
use EditorialOrbit\Core\Previews\PreviewCopies;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the preview cleanup now, as the hourly job does.
 */
final class PreviewsCommand extends Command {

	/**
	 * Copies.
	 *
	 * @var PreviewCopies
	 */
	private PreviewCopies $copies;

	/**
	 * Build the command.
	 *
	 * @param PreviewCopies $copies Copies.
	 */
	public function __construct( PreviewCopies $copies ) {
		$this->copies = $copies;
	}

	/**
	 * Delete preview copies 24 hours after their last preview, and leftover copies older than 48 hours.
	 *
	 * ## EXAMPLES
	 *
	 *     wp editorialorbit previews cleanup
	 *
	 * @param array<int, string>   $args       Positional arguments (none).
	 * @param array<string, mixed> $assoc_args Flags (none).
	 */
	public function cleanup( array $args, array $assoc_args ): void {
		unset( $args, $assoc_args );

		$result = $this->copies->cleanup();

		$this->success( sprintf( 'Deleted %1$d preview copies and %2$d leftover copies.', $result['copies'], $result['orphans'] ) );
	}
}
