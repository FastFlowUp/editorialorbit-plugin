<?php
/**
 * `eorb_preview_cleanup`: hourly deletion of old preview copies (jobs.md, EO-WF-034).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Previews\Jobs;

use EditorialOrbit\Core\Previews\PreviewCopies;

defined( 'ABSPATH' ) || exit;

/**
 * Deletes this site's copies 24 hours after their last preview and `eorb-preview` posts older
 * than 48 hours without a row. Rows of connected sites (`site_id > 0`) are the Sites module's (M2).
 */
class PreviewCleanupJob {

	public const HOOK     = 'eorb_preview_cleanup';
	public const INTERVAL = HOUR_IN_SECONDS;

	/**
	 * Copies.
	 *
	 * @var PreviewCopies
	 */
	private PreviewCopies $copies;

	/**
	 * Build the job.
	 *
	 * @param PreviewCopies $copies Copies.
	 */
	public function __construct( PreviewCopies $copies ) {
		$this->copies = $copies;
	}

	/**
	 * Run the cleanup.
	 *
	 * @param array<string, mixed> $payload Empty (`{}`).
	 * @return array{copies: int, orphans: int}
	 */
	public function run( array $payload = array() ): array {
		unset( $payload );

		return $this->copies->cleanup();
	}
}
