<?php
/**
 * `eorb_network_migrate`: migrates a network's sites 50 at a time (EO-CORE-004, data-model.md §9),
 * after a network activation and after an update of a network-active plugin.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Jobs;

use EditorialOrbit\Core\Database\Migrator;

defined( 'ABSPATH' ) || exit;

/**
 * Payload `{offset}`. Each run migrates up to 50 sites from the offset and queues the next batch.
 * A site whose migration fails keeps its version and retries on its next admin request.
 *
 * An update doesn't run activation, so without this each site of a network would migrate (and
 * start its custom field move, schema version 4) only when someone opened its dashboard. The
 * network option `eorb_network_migrate` records the version the network was last brought to:
 * maybe_start() (admin and cron requests of the main site, network admin) queues a pass over
 * every site when the code's version is newer, once; a pass that stopped (no batch for 10
 * minutes, nothing queued) is queued again from where it was. Each site's migration queues
 * that site's own background work on its own Action Scheduler queue.
 */
class NetworkMigrateJob {

	public const HOOK  = 'eorb_network_migrate';
	public const BATCH = 50;

	/**
	 * Network option: `{version, state: running|done, offset, touched_at}`.
	 */
	public const OPTION = 'eorb_network_migrate';

	/**
	 * Seconds without a batch after which a running pass counts as stopped.
	 */
	public const STALE_SECONDS = 600;

	/**
	 * Migrates the current site.
	 *
	 * @var Migrator
	 */
	private Migrator $migrator;

	/**
	 * Queues the next batch.
	 *
	 * @var JobScheduler
	 */
	private JobScheduler $scheduler;

	/**
	 * Build the job.
	 *
	 * @param Migrator     $migrator  Migrates the current site.
	 * @param JobScheduler $scheduler Queues the next batch.
	 */
	public function __construct( Migrator $migrator, JobScheduler $scheduler ) {
		$this->migrator  = $migrator;
		$this->scheduler = $scheduler;
	}

	/**
	 * Queue a batch starting at an offset.
	 *
	 * @param int $offset Sites to skip (ordered by ID).
	 */
	public function schedule( int $offset ): void {
		$this->scheduler->enqueue_async( self::HOOK, array( 'offset' => $offset ), 'core' );
	}

	/**
	 * Queue a pass over every site of the network when this code's schema is newer than the
	 * one the network was last brought to (or a pass stopped). Cheap otherwise: one network
	 * option read, on multisite only.
	 *
	 * @param bool $network_active Whether the plugin is network-active (only then are the other
	 *                             sites ours to migrate).
	 * @return bool Whether a pass was queued.
	 */
	public function maybe_start( bool $network_active ): bool {
		if ( ! is_multisite() || ! $network_active ) {
			return false;
		}

		$target = $this->migrator->target_version();
		$status = self::status();
		if ( 'done' === $status['state'] && $status['version'] >= $target ) {
			return false;
		}
		if ( 'running' === $status['state'] && $status['version'] >= $target ) {
			if ( $status['touched_at'] > time() - self::STALE_SECONDS || $this->scheduler->has_pending( self::HOOK ) || $this->scheduler->has_running( self::HOOK ) ) {
				return false;
			}
			$this->save( $target, 'running', $status['offset'] );
			$this->schedule( $status['offset'] );

			return true;
		}

		// A pass for an older version may still have a batch queued: this one starts over.
		$this->scheduler->unschedule_matching( self::HOOK, array() );
		$this->save( $target, 'running', 0 );
		$this->schedule( 0 );

		return true;
	}

	/**
	 * Record that every site is at this code's version (a network activation migrated them all).
	 */
	public function mark_done(): void {
		if ( is_multisite() ) {
			$this->save( $this->migrator->target_version(), 'done', 0 );
		}
	}

	/**
	 * The stored pass: `{version, state: none|running|done, offset, touched_at}`.
	 *
	 * @return array{version: int, state: string, offset: int, touched_at: int}
	 */
	public static function status(): array {
		$stored = get_site_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		return array(
			'version'    => (int) ( $stored['version'] ?? 0 ),
			'state'      => in_array( $stored['state'] ?? null, array( 'running', 'done' ), true ) ? (string) $stored['state'] : 'none',
			'offset'     => max( 0, (int) ( $stored['offset'] ?? 0 ) ),
			'touched_at' => (int) ( $stored['touched_at'] ?? 0 ),
		);
	}

	/**
	 * Store the pass, stamped now.
	 *
	 * @param int    $version Version the pass brings sites to.
	 * @param string $state   `running` or `done`.
	 * @param int    $offset  Next offset.
	 */
	private function save( int $version, string $state, int $offset ): void {
		update_site_option(
			self::OPTION,
			array(
				'version'    => $version,
				'state'      => $state,
				'offset'     => $offset,
				'touched_at' => time(),
			)
		);
	}

	/**
	 * Migrate one batch and queue the next one when the batch was full.
	 *
	 * @param array<string, mixed> $payload `{offset}`.
	 * @return int Sites visited.
	 */
	public function run( array $payload = array() ): int {
		if ( ! is_multisite() ) {
			return 0;
		}

		$offset   = isset( $payload['offset'] ) && is_numeric( $payload['offset'] ) ? max( 0, (int) $payload['offset'] ) : 0;
		$site_ids = get_sites(
			array(
				'fields'  => 'ids',
				'number'  => self::BATCH,
				'offset'  => $offset,
				'orderby' => 'id',
				'order'   => 'ASC',
			)
		);

		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );
			$this->migrator->maybe_run();
			restore_current_blog();
		}

		$full = self::BATCH === count( $site_ids );
		$this->save( $this->migrator->target_version(), $full ? 'running' : 'done', $full ? $offset + self::BATCH : 0 );
		if ( $full ) {
			$this->schedule( $offset + self::BATCH );
		}

		return count( $site_ids );
	}
}
