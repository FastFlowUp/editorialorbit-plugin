<?php
/**
 * `eorb_bulk_offload_batch`: move existing media to the bucket, 25 at a time (EO-STO-006).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Storage\Jobs;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Modules\Library\Assets\AssetMetaRepository;
use EditorialOrbit\Modules\Storage\Offload\OffloadService;

defined( 'ABSPATH' ) || exit;

/**
 * Picks attachments with no row, `none` or `failed` after `after_id`; offloaded ones are skipped.
 * Progress is in `eorb_state_storage_bulk`.
 */
class BulkOffloadJob extends BatchJob {

	public const HOOK   = 'eorb_bulk_offload_batch';
	public const OPTION = 'eorb_state_storage_bulk';

	/**
	 * Build it.
	 *
	 * @param JobScheduler        $jobs    Jobs.
	 * @param AssetMetaRepository $assets  Asset meta.
	 * @param OffloadService      $offload Offload.
	 */
	public function __construct( JobScheduler $jobs, private AssetMetaRepository $assets, private OffloadService $offload ) {
		parent::__construct( $jobs );
	}

	/**
	 * Hook.
	 */
	protected function hook(): string {
		return self::HOOK;
	}

	/**
	 * Option.
	 */
	protected function option(): string {
		return self::OPTION;
	}

	/**
	 * Candidates.
	 *
	 * @param int $after_id Cursor.
	 * @param int $limit    Batch.
	 * @return list<int>
	 */
	protected function candidates( int $after_id, int $limit ): array {
		return $this->assets->offload_candidates_after( $after_id, $limit );
	}

	/**
	 * Total to do.
	 */
	protected function remaining_total(): int {
		return $this->assets->count_offload_candidates();
	}

	/**
	 * Offload one; a failure follows the per-attachment retry rules.
	 *
	 * @param int $id Attachment.
	 */
	protected function process( int $id ): bool {
		return 'offloaded' === $this->offload->offload( $id, 1 );
	}
}
