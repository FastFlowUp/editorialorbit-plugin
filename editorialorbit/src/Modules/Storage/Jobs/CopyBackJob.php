<?php
/**
 * `eorb_copy_back_batch`: download bucket-only files back to the server (EO-STO-009, R16).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Storage\Jobs;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Settings\ModuleSwitcher;
use EditorialOrbit\Modules\Library\Assets\AssetMetaRepository;
use EditorialOrbit\Modules\Storage\Offload\OffloadService;
use EditorialOrbit\Providers\Contracts\ProviderException;

defined( 'ABSPATH' ) || exit;

/**
 * Picks `offloaded` attachments with `local_present = 0`, 25 per batch. Files already on disk
 * with the object's size are skipped. With `then_disable_module`, Storage & CDN turns off when
 * the run is done. Progress is in `eorb_state_storage_copyback`.
 */
class CopyBackJob extends BatchJob {

	public const HOOK   = 'eorb_copy_back_batch';
	public const OPTION = 'eorb_state_storage_copyback';

	/**
	 * Build it.
	 *
	 * @param JobScheduler        $jobs      Jobs.
	 * @param AssetMetaRepository $assets    Asset meta.
	 * @param OffloadService      $offload   Offload.
	 * @param Container           $container Container (the module switcher).
	 */
	public function __construct( JobScheduler $jobs, private AssetMetaRepository $assets, private OffloadService $offload, private Container $container ) {
		parent::__construct( $jobs );
	}

	/**
	 * Start, optionally turning the module off at the end.
	 *
	 * @param bool $then_disable_module Turn Storage & CDN off when done.
	 * @return array<string, mixed> Status.
	 */
	public function start( bool $then_disable_module = false ): array {
		$this->begin( array( 'then_disable_module' => $then_disable_module ) );

		return $this->status();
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
		return $this->assets->local_only_after( $after_id, $limit );
	}

	/**
	 * Total to do.
	 */
	protected function remaining_total(): int {
		return $this->assets->count_local_only();
	}

	/**
	 * Copy one back.
	 *
	 * @param int $id Attachment.
	 */
	protected function process( int $id ): bool {
		try {
			return $this->offload->copy_back( $id );
		} catch ( ProviderException $e ) {
			return false;
		}
	}

	/**
	 * Turn the module off when asked and nothing is left in the bucket only.
	 *
	 * @param array<string, mixed> $state Final state.
	 */
	protected function finished( array $state ): void {
		if ( empty( $state['then_disable_module'] ) || $this->assets->count_local_only() > 0 || ! $this->container->has( ModuleSwitcher::class ) ) {
			return;
		}

		$this->container->get( ModuleSwitcher::class )->change( array( 'storage' => false ), true, 0, ModuleSwitcher::SOURCE_CLI );
	}
}
