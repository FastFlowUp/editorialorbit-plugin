<?php
/**
 * Raw sync JSON to the customer's bucket (EO-ANA-007, analytics.md §9; needs Storage & CDN, R3).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Sync;

use Closure;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Modules\Analytics\AnalyticsSettings;
use EditorialOrbit\Providers\Contracts\StorageProvider;
use EditorialOrbit\Support\Json;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * After a day is stored, its raw responses wait in a transient and `eorb_analytics_archive`
 * writes `analytics/{date}/{source}.json` (bucket root, private ACL, overwritten on re-fetch).
 * Nothing is queued when the archive is off or Storage isn't configured (TC-ANA-007f). A failed
 * write never fails the sync: the error shows on Settings › Analytics and the next run retries
 * (TC-ANA-007e).
 */
class Archive {

	public const JOB = 'eorb_analytics_archive';

	/**
	 * Archive writes waiting in this request (inline runs).
	 *
	 * @var list<array{source: string, date: string, key: string}>
	 */
	private array $pending = array();

	/**
	 * Build the archive.
	 *
	 * @param AnalyticsSettings $settings Settings.
	 * @param SyncState         $state    State (last error).
	 * @param Closure           $storage  Returns the configured StorageProvider, or null when Storage is off or unconfigured.
	 * @param JobScheduler|null $jobs     Queues the job; null writes in the same request.
	 * @phpstan-param Closure(): ?StorageProvider $storage
	 */
	public function __construct( private AnalyticsSettings $settings, private SyncState $state, private Closure $storage, private ?JobScheduler $jobs = null ) {}

	/**
	 * Whether archiving can run: Storage on and configured (R3).
	 */
	public function available(): bool {
		return null !== ( $this->storage )();
	}

	/**
	 * Whether archiving is on and can run.
	 */
	public function enabled(): bool {
		return (bool) $this->settings->get( 'archive_enabled' ) && $this->available();
	}

	/**
	 * Keep a day's raw responses and queue the write.
	 *
	 * @param string               $source Source.
	 * @param string               $date   Day.
	 * @param array<string, mixed> $raw    Query => `{request, responses}`.
	 */
	public function queue( string $source, string $date, array $raw ): void {
		if ( ! $this->enabled() ) {
			return;
		}

		$key = 'eorb_analytics_archive_' . md5( $source . $date );
		set_transient(
			$key,
			array(
				'source'     => $source,
				'date'       => $date,
				'property'   => 'ga4' === $source ? $this->settings->ga4_property() : $this->settings->gsc_site(),
				'fetched_at' => gmdate( 'c' ),
				'queries'    => $raw,
			),
			DAY_IN_SECONDS
		);

		$payload = array(
			'source'        => $source,
			'date'          => $date,
			'transient_key' => $key,
		);
		if ( null !== $this->jobs && $this->jobs->is_ready() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			$this->jobs->schedule_single( time(), self::JOB, $payload, 'analytics', false );
			return;
		}
		$this->pending[] = array(
			'source' => $source,
			'date'   => $date,
			'key'    => $key,
		);
	}

	/**
	 * Write the writes kept in this request (inline runs).
	 */
	public function flush(): void {
		foreach ( $this->pending as $item ) {
			$this->write(
				array(
					'source'        => $item['source'],
					'date'          => $item['date'],
					'transient_key' => $item['key'],
				)
			);
		}
		$this->pending = array();
	}

	/**
	 * The `eorb_analytics_archive` job: write one object.
	 *
	 * @param array<string, mixed> $payload `{source, date, transient_key}`.
	 */
	public function write( array $payload ): bool {
		$storage = ( $this->storage )();
		$data    = get_transient( (string) ( $payload['transient_key'] ?? '' ) );
		if ( null === $storage || ! is_array( $data ) ) {
			return false;
		}

		$object = 'analytics/' . (string) $payload['date'] . '/' . (string) $payload['source'] . '.json';
		$body   = array(
			'source'     => $data['source'],
			'date'       => $data['date'],
			'property'   => $data['property'],
			'fetched_at' => $data['fetched_at'],
			'request'    => array_map( static fn( $q ) => is_array( $q ) ? ( $q['request'] ?? array() ) : array(), (array) $data['queries'] ),
			'responses'  => array_map( static fn( $q ) => is_array( $q ) ? ( $q['responses'] ?? array() ) : array(), (array) $data['queries'] ),
		);

		try {
			$storage->put(
				$object,
				Json::encode( $body ),
				array(
					'content_type' => 'application/json',
					'acl'          => 'private',
					'root'         => true,
				),
				false
			);
		} catch ( Throwable $error ) {
			$this->state->put(
				array(
					'archive' => array(
						'last_error' => $error->getMessage(),
						'at'         => gmdate( 'Y-m-d H:i:s' ),
					),
				)
			);
			return false;
		}

		delete_transient( (string) $payload['transient_key'] );
		$this->state->put(
			array(
				'archive' => array(
					'last_error' => null,
					'at'         => gmdate( 'Y-m-d H:i:s' ),
				),
			)
		);

		return true;
	}
}
