<?php
/**
 * Raw sync JSON to the bucket (M4-T07).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Analytics;

use EditorialOrbit\Modules\Analytics\AnalyticsSettings;
use EditorialOrbit\Modules\Analytics\MetricsRepository;
use EditorialOrbit\Modules\Analytics\Sync\Archive;
use EditorialOrbit\Modules\Analytics\Sync\SyncService;
use EditorialOrbit\Modules\Analytics\Sync\SyncState;
use EditorialOrbit\Providers\Contracts\ProviderException;
use EditorialOrbit\Providers\Contracts\StorageObject;
use EditorialOrbit\Providers\Contracts\StorageProvider;

/**
 * EO-ANA-007.
 */
final class ArchiveTest extends AnalyticsTestCase {

	/**
	 * A bucket that keeps objects in memory.
	 *
	 * @var StorageProvider
	 */
	private StorageProvider $bucket;

	/**
	 * Set up: connected, a one-day window, the archive bound to the in-memory bucket.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->connect();
		$this->container()->get( AnalyticsSettings::class )->put(
			array(
				'backfill_days'    => 1,
				'refetch_days_ga4' => 1,
				'archive_enabled'  => true,
			)
		);
		$this->bucket = new class() implements StorageProvider {
			/**
			 * Objects.
			 *
			 * @var array<string, array{body: string, options: array<string, mixed>}>
			 */
			public array $objects = array();
			/**
			 * Fail writes.
			 *
			 * @var bool
			 */
			public bool $down = false;
			public function id(): string {
				return 'memory';
			}
			public function is_configured(): bool {
				return true;
			}
			public function put( string $key, string $body, array $options = array(), bool $is_path = true ): StorageObject {
				if ( $this->down ) {
					throw new ProviderException( 'Bucket unreachable', 'network' );
				}
				$this->objects[ $key ] = array(
					'body'    => $body,
					'options' => $options,
				);
				return new StorageObject( $key, strlen( $body ) );
			}
			public function get( string $key, ?string $to_path = null ): ?string {
				return $this->objects[ $key ]['body'] ?? null;
			}
			public function delete( string $key ): void {
				unset( $this->objects[ $key ] );
			}
			public function delete_many( array $keys ): void {
			}
			public function exists( string $key ): bool {
				return isset( $this->objects[ $key ] );
			}
			public function signed_url( string $key, int $ttl_seconds = 900 ): string {
				return '';
			}
			public function public_url( string $key ): string {
				return '';
			}
			public function test( ?string $cdn_base_url = null ): array {
				return array();
			}
		};
		$this->bind_archive( $this->bucket );
	}

	/**
	 * Bind an Archive and a SyncService that use a storage closure.
	 *
	 * @param StorageProvider|null $bucket Bucket, or null for Storage off.
	 */
	private function bind_archive( ?StorageProvider $bucket ): void {
		$c       = $this->container();
		$archive = new Archive( $c->get( AnalyticsSettings::class ), $c->get( SyncState::class ), static fn(): ?StorageProvider => $bucket );
		$c->instance( Archive::class, $archive );
		$c->instance(
			SyncService::class,
			new SyncService(
				$c->get( AnalyticsSettings::class ),
				static fn() => \EditorialOrbit\Modules\Analytics\AnalyticsServiceProvider::provider_for( $c ),
				$c->get( MetricsRepository::class ),
				$c->get( \EditorialOrbit\Modules\Analytics\DimsRepository::class ),
				$c->get( SyncState::class ),
				null,
				$archive
			)
		);
	}

	/**
	 * Each day's raw answers land at `analytics/{date}/{source}.json`, private; a re-fetch
	 * overwrites the same key.
	 *
	 * @covers TC-ANA-007
	 */
	public function test_archive_writes_the_raw_answers(): void {
		$this->google->ga4_row( '2026-10-30', 'base', '/x/', array( 'screenPageViews' => 3 ) );
		$this->container()->get( SyncService::class )->run_inline( 'ga4' );
		$this->container()->get( SyncService::class )->run_inline( 'ga4' );

		$this->assertSame( array( 'analytics/2026-10-30/ga4.json' ), array_keys( $this->bucket->objects ) );
		$object = $this->bucket->objects['analytics/2026-10-30/ga4.json'];
		$this->assertSame( 'private', $object['options']['acl'] );
		$body = json_decode( $object['body'], true );
		$this->assertSame( 'ga4', $body['source'] );
		$this->assertSame( '2026-10-30', $body['date'] );
		$this->assertArrayHasKey( 'base', $body['responses'] );
	}

	/**
	 * A failed write doesn't fail the sync; the error is shown and the next run retries.
	 *
	 * @covers TC-ANA-007e
	 */
	public function test_archive_failure_keeps_the_sync(): void {
		$this->bucket->down = true;
		$this->container()->get( SyncService::class )->run_inline( 'ga4' );
		$this->assertSame( 'success', $this->container()->get( SyncState::class )->entries()[0]['status'] );
		$this->assertSame( 'Bucket unreachable', $this->container()->get( SyncState::class )->all()['archive']['last_error'] );

		$this->bucket->down = false;
		$this->container()->get( SyncService::class )->run_inline( 'ga4' );
		$this->assertNull( $this->container()->get( SyncState::class )->all()['archive']['last_error'] );
	}

	/**
	 * With Storage off nothing is archived and the sync still works.
	 *
	 * @covers TC-ANA-007f
	 */
	public function test_storage_off_archives_nothing(): void {
		$this->bind_archive( null );
		$this->container()->get( SyncService::class )->run_inline( 'ga4' );
		$this->assertSame( array(), $this->bucket->objects );
		$this->assertFalse( $this->container()->get( Archive::class )->enabled() );
		$this->assertSame( 'success', $this->container()->get( SyncState::class )->entries()[0]['status'] );
	}
}
