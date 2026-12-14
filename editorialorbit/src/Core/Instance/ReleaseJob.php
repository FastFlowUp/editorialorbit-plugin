<?php
/**
 * `eorb_safe_mode_release`: runs the held work in its original order once safe mode ends
 * (jobs.md §2, instances.md §4).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Instance;

use ActionScheduler;
use ActionScheduler_Action;
use ActionScheduler_Store;
use EditorialOrbit\Core\Jobs\JobScheduler;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Queued (async, unique) by "This is the new home", "Use as staging" and an address that came
 * back by itself. Each held action still pending is cancelled and queued again now, oldest
 * first, so it runs in the order it was first held; ones that already ran are skipped.
 */
class ReleaseJob {

	public const HOOK = 'eorb_safe_mode_release';

	/**
	 * The identity.
	 *
	 * @var InstanceService
	 */
	private InstanceService $service;

	/**
	 * Build the job.
	 *
	 * @param InstanceService $service The identity.
	 */
	public function __construct( InstanceService $service ) {
		$this->service = $service;
	}

	/**
	 * Hook the job.
	 */
	public function register(): void {
		add_action( self::HOOK, array( $this, 'handle' ) );
	}

	/**
	 * Queue the release (once).
	 */
	public static function queue(): void {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}

		$run = static function (): void {
			as_enqueue_async_action( self::HOOK, array( array() ), JobScheduler::group( 'core' ), true );
		};

		if ( did_action( 'action_scheduler_init' ) ) {
			$run();
		} else {
			add_action( 'action_scheduler_init', $run );
		}
	}

	/**
	 * The job's hook callback.
	 */
	public function handle(): void {
		$this->run();
	}

	/**
	 * Run the job.
	 *
	 * @return int How many held actions were queued again.
	 */
	public function run(): int {
		if ( $this->service->in_safe_mode() || ! class_exists( ActionScheduler::class ) ) {
			return 0;
		}

		$store    = ActionScheduler::store();
		$released = 0;
		foreach ( $this->service->take_held() as $entry ) {
			$id = isset( $entry['id'] ) ? (int) $entry['id'] : 0;
			if ( $id <= 0 ) {
				continue;
			}

			try {
				if ( ActionScheduler_Store::STATUS_PENDING !== $store->get_status( (string) $id ) ) {
					continue;
				}
				$action = $store->fetch_action( (string) $id );
				if ( ! $action instanceof ActionScheduler_Action ) {
					continue;
				}
				$store->cancel_action( (string) $id );
				as_enqueue_async_action( (string) $action->get_hook(), $action->get_args(), (string) $action->get_group() );
				++$released;
			} catch ( Throwable $error ) {
				continue;
			}
		}

		return $released;
	}
}
