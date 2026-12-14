<?php
/**
 * Optimise existing images in the background (images.md §10, EO-IMG-014).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Images\Bulk;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Modules\Images\ImageRepository;
use EditorialOrbit\Modules\Images\ImagesSettings;
use EditorialOrbit\Modules\Images\ImageState;
use EditorialOrbit\Modules\Images\Optimiser;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * `eorb_img_bulk_batch` `{after_id, again}`: 10 images per batch (stops early at 15 s), then
 * queues the next batch while `eorb_state_images_bulk.state = running`. Images done with the
 * current settings and restored images are skipped; per-image failures are recorded and the run
 * carries on. A batch that throws is retried after 1, 5 and 30 minutes, then the run pauses with
 * "Optimising stopped after repeated errors."
 *
 * @phpstan-type BulkState array{state: string, after_id: int, done: int, skipped: int, failed: int, total: int, saved_bytes: int, before_bytes: int, started_at: string, eta: int, again: bool, retries: int, error: string, seconds: float, latest: list<array{attachment_id: int, title: string, before_bytes: int, after_bytes: int}>}
 */
final class BulkOptimiser {

	public const JOB     = 'eorb_img_bulk_batch';
	public const OPTION  = 'eorb_state_images_bulk';
	public const BATCH   = 10;
	public const SECONDS = 15;
	public const RETRIES = array( 60, 300, 1800 );
	public const LATEST  = 10;

	/**
	 * Optimiser.
	 *
	 * @var Optimiser
	 */
	private Optimiser $optimiser;

	/**
	 * Image attachments.
	 *
	 * @var ImageRepository
	 */
	private ImageRepository $images;

	/**
	 * Settings reader.
	 *
	 * @var ImagesSettings
	 */
	private ImagesSettings $settings;

	/**
	 * Job scheduler.
	 *
	 * @var JobScheduler|null
	 */
	private ?JobScheduler $jobs;

	/**
	 * Build the optimiser.
	 *
	 * @param Optimiser         $optimiser Optimiser.
	 * @param ImageRepository   $images    Image attachments.
	 * @param ImagesSettings    $settings  Settings reader.
	 * @param JobScheduler|null $jobs      Job scheduler.
	 */
	public function __construct( Optimiser $optimiser, ImageRepository $images, ImagesSettings $settings, ?JobScheduler $jobs = null ) {
		$this->optimiser = $optimiser;
		$this->images    = $images;
		$this->settings  = $settings;
		$this->jobs      = $jobs;
	}

	/**
	 * Add the job hook.
	 */
	public function register(): void {
		add_action( self::JOB, array( $this, 'run_batch' ) );
	}

	/**
	 * The stored progress with every key.
	 *
	 * @return BulkState
	 */
	public static function state(): array {
		$raw   = get_option( self::OPTION, array() );
		$raw   = is_array( $raw ) ? $raw : array();
		$state = array(
			'state'        => in_array( $raw['state'] ?? '', array( 'idle', 'running', 'paused', 'done' ), true ) ? (string) $raw['state'] : 'idle',
			'after_id'     => (int) ( $raw['after_id'] ?? 0 ),
			'done'         => (int) ( $raw['done'] ?? 0 ),
			'skipped'      => (int) ( $raw['skipped'] ?? 0 ),
			'failed'       => (int) ( $raw['failed'] ?? 0 ),
			'total'        => (int) ( $raw['total'] ?? 0 ),
			'saved_bytes'  => (int) ( $raw['saved_bytes'] ?? 0 ),
			'before_bytes' => (int) ( $raw['before_bytes'] ?? 0 ),
			'started_at'   => (string) ( $raw['started_at'] ?? '' ),
			'eta'          => (int) ( $raw['eta'] ?? 0 ),
			'again'        => ! empty( $raw['again'] ),
			'retries'      => (int) ( $raw['retries'] ?? 0 ),
			'error'        => (string) ( $raw['error'] ?? '' ),
			'seconds'      => (float) ( $raw['seconds'] ?? 0 ),
			'latest'       => array(),
		);
		foreach ( (array) ( $raw['latest'] ?? array() ) as $row ) {
			if ( is_array( $row ) ) {
				$state['latest'][] = array(
					'attachment_id' => (int) ( $row['attachment_id'] ?? 0 ),
					'title'         => (string) ( $row['title'] ?? '' ),
					'before_bytes'  => (int) ( $row['before_bytes'] ?? 0 ),
					'after_bytes'   => (int) ( $row['after_bytes'] ?? 0 ),
				);
			}
		}

		return $state;
	}

	/**
	 * Save progress.
	 *
	 * @param array $state Progress.
	 * @phpstan-param BulkState $state
	 */
	private static function save( array $state ): void {
		update_option( self::OPTION, $state, false );
	}

	/**
	 * Counts of images by state with the current settings.
	 *
	 * @return array{total: int, never: int, stale: int, restored: int, failed: int}
	 */
	public function counts(): array {
		return $this->images->counts( ImagesSettings::hash( $this->settings->get() ) );
	}

	/**
	 * Start, pause, resume or cancel.
	 *
	 * @param string $action `start`, `pause`, `resume` or `cancel`.
	 * @param bool   $again  With `start`: also images done with older settings.
	 * @return BulkState
	 */
	public function act( string $action, bool $again = false ): array {
		$state = self::state();

		switch ( $action ) {
			case 'start':
				$counts = $this->counts();
				$state  = array(
					'state'        => 'running',
					'after_id'     => 0,
					'done'         => 0,
					'skipped'      => 0,
					'failed'       => 0,
					'total'        => $counts['never'] + ( $again ? $counts['stale'] : 0 ) + $counts['failed'],
					'saved_bytes'  => 0,
					'before_bytes' => 0,
					'started_at'   => gmdate( 'c' ),
					'eta'          => 0,
					'again'        => $again,
					'retries'      => 0,
					'error'        => '',
					'seconds'      => 0.0,
					'latest'       => array(),
				);
				self::save( $state );
				$this->queue( $state['after_id'], $again, 0 );
				break;
			case 'resume':
				$state['state']   = 'running';
				$state['retries'] = 0;
				$state['error']   = '';
				self::save( $state );
				$this->queue( $state['after_id'], $state['again'], 0 );
				break;
			case 'pause':
				if ( 'running' === $state['state'] ) {
					$state['state'] = 'paused';
					self::save( $state );
				}
				break;
			case 'cancel':
				$state['state'] = 'idle';
				self::save( $state );
				$this->jobs?->unschedule_matching( self::JOB, array(), 'images' );
				break;
		}

		return self::state();
	}

	/**
	 * Queue a batch.
	 *
	 * @param int  $after_id Last ID done.
	 * @param bool $again    Re-run older settings.
	 * @param int  $delay    Seconds from now.
	 */
	private function queue( int $after_id, bool $again, int $delay ): void {
		$this->jobs?->schedule_single(
			time() + $delay,
			self::JOB,
			array(
				'after_id' => $after_id,
				'again'    => $again,
			),
			'images',
			false
		);
	}

	/**
	 * The job: one batch, then the next one is queued.
	 *
	 * @param mixed $payload `{after_id, again}`.
	 */
	public function run_batch( $payload ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- progress lives in the option; the payload is for the log.
		$state = self::state();
		if ( 'running' !== $state['state'] ) {
			return;
		}

		try {
			$state = $this->batch( $state, $this->images->ids_after( $state['after_id'], self::BATCH ), self::SECONDS, 'bulk' );
		} catch ( Throwable $error ) {
			$state = self::state();
			if ( $state['retries'] >= count( self::RETRIES ) ) {
				$state['state'] = 'paused';
				$state['error'] = 'repeated_errors';
				self::save( $state );
				return;
			}
			$delay = self::RETRIES[ $state['retries'] ];
			++$state['retries'];
			self::save( $state );
			$this->queue( $state['after_id'], $state['again'], $delay );
			return;
		}

		// Paused while this batch ran: stop after it.
		$current = self::state();
		if ( 'running' !== $current['state'] ) {
			$state['state'] = $current['state'];
		}
		self::save( $state );

		if ( 'running' === $state['state'] ) {
			$this->queue( $state['after_id'], $state['again'], 0 );
		}
	}

	/**
	 * Handle some images and update the progress. `state` becomes `done` when there are none left.
	 *
	 * @param array     $state   Progress.
	 * @param array     $ids     Image IDs, ascending.
	 * @phpstan-param list<int> $ids
	 * @param int       $seconds Stop after this long (0 = no limit).
	 * @param string    $by      `bulk` or `cli`.
	 * @param bool|null $dry_run When true nothing is written; skipped/done are still counted.
	 * @phpstan-param BulkState $state
	 * @return BulkState
	 */
	public function batch( array $state, array $ids, int $seconds, string $by, ?bool $dry_run = false ): array {
		if ( array() === $ids ) {
			$state['state'] = 'done';
			$state['eta']   = 0;
			return $state;
		}

		$hash    = ImagesSettings::hash( $this->settings->get() );
		$started = microtime( true );
		$handled = 0;

		foreach ( $ids as $id ) {
			if ( $seconds > 0 && $handled > 0 && microtime( true ) - $started > $seconds ) {
				break;
			}
			$state['after_id'] = $id;

			if ( ! self::needs_work( $id, $hash, $state['again'] ) ) {
				++$state['skipped'];
				continue;
			}
			++$handled;

			if ( $dry_run ) {
				++$state['done'];
				continue;
			}

			$result = $this->optimiser->optimise( $id, $by );
			if ( ! $result['ok'] ) {
				++$state['failed'];
				continue;
			}

			$img = ImageState::get( $id );
			++$state['done'];
			if ( null !== $img ) {
				$state['saved_bytes']  += $img['saved_bytes'];
				$state['before_bytes'] += $img['before_bytes'];
				array_unshift(
					$state['latest'],
					array(
						'attachment_id' => $id,
						'title'         => (string) get_the_title( $id ),
						'before_bytes'  => $img['before_bytes'],
						'after_bytes'   => $img['after_bytes'],
					)
				);
				$state['latest'] = array_slice( $state['latest'], 0, self::LATEST );
			}
		}

		$state['seconds'] += microtime( true ) - $started;
		$state['retries']  = 0;
		$processed         = $state['done'] + $state['failed'];
		$remaining         = max( 0, $state['total'] - $processed );
		$state['eta']      = $processed > 0 ? (int) ceil( $state['seconds'] / $processed * $remaining ) : 0;

		return $state;
	}

	/**
	 * Whether an image needs work: never optimised, failed, or (with `again`) done with other settings.
	 * Restored images are always skipped.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $hash          Current settings hash.
	 * @param bool   $again         Re-run older settings.
	 */
	public static function needs_work( int $attachment_id, string $hash, bool $again ): bool {
		$img = ImageState::get( $attachment_id );
		if ( null === $img || ImageState::FAILED === $img['state'] ) {
			return true;
		}
		if ( ImageState::RESTORED === $img['state'] || ImageState::SKIPPED === $img['state'] ) {
			return false;
		}

		return $again && $img['settings_hash'] !== $hash;
	}
}
