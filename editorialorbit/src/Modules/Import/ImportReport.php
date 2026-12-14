<?php
/**
 * What a run did, kept between batches (EO-IMP-008).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import;

use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * Totals per entity (created, updated, skipped, failed, conflicts), failures with source ID
 * and reason, user-mapping gaps, conflicts, records missing in the source, asset checksum
 * results, notices, content kept as HTML and sites to pair. Saved as `state.json` in the run
 * folder after every batch; ReportWriter turns it into `report.json` and `report.html`.
 */
final class ImportReport {

	/**
	 * Most entries kept in each list.
	 */
	public const LIST_MAX = 2000;

	/**
	 * Report data.
	 *
	 * @var array<string, mixed>
	 */
	private array $data;

	/**
	 * Start an empty report.
	 */
	public function __construct() {
		$this->data = self::blank();
	}

	/**
	 * Empty report data.
	 *
	 * @return array<string, mixed>
	 */
	public static function blank(): array {
		return array(
			'totals'            => array(),
			'failures'          => array(),
			'conflicts'         => array(),
			'missing_in_source' => array(),
			'user_mapping'      => array(
				'matched'          => 0,
				'unmatched'        => array(),
				'role_suggestions' => array(),
			),
			'assets'            => array(
				'verified'        => 0,
				'checksum_failed' => 0,
				'reused'          => 0,
			),
			'notices'           => array(),
			'kept_as_html'      => array(),
			'unmatched_sites'   => array(),
			'validation'        => array(
				'errors'   => array(),
				'warnings' => array(),
			),
			'source_warnings'   => array(),
			'phases'            => array(),
		);
	}

	/**
	 * Load from `state.json`, or a blank report.
	 *
	 * @param string $path File.
	 */
	public static function load( string $path ): self {
		$report = new self();
		if ( '' !== $path && is_readable( $path ) ) {
			$data = Json::decode_or( (string) file_get_contents( $path ), null ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
			if ( is_array( $data ) ) {
				$report->data = array_replace( self::blank(), $data );
			}
		}

		return $report;
	}

	/**
	 * Save to `state.json`.
	 *
	 * @param string $path File.
	 */
	public function save( string $path ): void {
		if ( '' === $path || ! is_dir( dirname( $path ) ) ) {
			return;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- run state in our own folder.
		file_put_contents( $path, Json::encode( $this->data ) );
	}

	/**
	 * The data.
	 *
	 * @return array<string, mixed>
	 */
	public function data(): array {
		return $this->data;
	}

	/**
	 * Count one record's outcome.
	 *
	 * @param string $entity Entity (report key).
	 * @param string $action `created`, `updated`, `skipped`, `failed` or `conflicts`.
	 * @param int    $by     How many.
	 */
	public function count( string $entity, string $action, int $by = 1 ): void {
		$totals = $this->data['totals'][ $entity ] ?? array();
		$totals = array_merge(
			array(
				'created'   => 0,
				'updated'   => 0,
				'skipped'   => 0,
				'failed'    => 0,
				'conflicts' => 0,
			),
			is_array( $totals ) ? $totals : array()
		);

		$totals[ $action ]               = (int) ( $totals[ $action ] ?? 0 ) + $by;
		$this->data['totals'][ $entity ] = $totals;
	}

	/**
	 * Make sure an entity has a totals row (zeros).
	 *
	 * @param string $entity Entity.
	 */
	public function touch( string $entity ): void {
		$this->count( $entity, 'created', 0 );
	}

	/**
	 * Totals per entity.
	 *
	 * @return array<string, array<string, int>>
	 */
	public function totals(): array {
		return is_array( $this->data['totals'] ) ? $this->data['totals'] : array();
	}

	/**
	 * How many records failed in all.
	 */
	public function failed_count(): int {
		$failed = 0;
		foreach ( $this->totals() as $row ) {
			$failed += (int) ( $row['failed'] ?? 0 );
		}

		return $failed;
	}

	/**
	 * Record a failure (and count it).
	 *
	 * @param string      $entity    Entity.
	 * @param string|null $source_id Source ID.
	 * @param string      $code      Machine code.
	 * @param string      $reason    Plain reason.
	 * @param string|null $file      Bundle file.
	 */
	public function fail( string $entity, ?string $source_id, string $code, string $reason, ?string $file = null ): void {
		$this->count( $entity, 'failed' );
		$this->push(
			'failures',
			array(
				'entity'    => $entity,
				'source_id' => $source_id,
				'file'      => $file,
				'code'      => $code,
				'reason'    => $reason,
			)
		);
	}

	/**
	 * Record a conflict (local edit kept) and count it.
	 *
	 * @param string $entity    Entity.
	 * @param string $source_id Source ID.
	 * @param int    $local_id  Local ID.
	 */
	public function conflict( string $entity, string $source_id, int $local_id ): void {
		$this->count( $entity, 'conflicts' );
		$this->push(
			'conflicts',
			array(
				'entity'    => $entity,
				'source_id' => $source_id,
				'local_id'  => $local_id,
			)
		);
	}

	/**
	 * Records imported before that the bundle no longer has.
	 *
	 * @param string $entity    Entity.
	 * @param string $source_id Source ID.
	 * @param int    $local_id  Local ID.
	 */
	public function missing_in_source( string $entity, string $source_id, int $local_id ): void {
		$this->push(
			'missing_in_source',
			array(
				'entity'    => $entity,
				'source_id' => $source_id,
				'local_id'  => $local_id,
			)
		);
	}

	/**
	 * Add a notice once.
	 *
	 * @param string $notice Plain sentence.
	 */
	public function notice( string $notice ): void {
		if ( ! in_array( $notice, (array) $this->data['notices'], true ) ) {
			$this->push( 'notices', $notice );
		}
	}

	/**
	 * Content kept as an HTML node (EO-IMP-011).
	 *
	 * @param string   $source_id Task source ID.
	 * @param int      $task_id   Task.
	 * @param string[] $nodes     What was kept (element names).
	 */
	public function kept_as_html( string $source_id, int $task_id, array $nodes ): void {
		$this->push(
			'kept_as_html',
			array(
				'source_id' => $source_id,
				'task_id'   => $task_id,
				'ref'       => 'TSK-' . $task_id,
				'nodes'     => array_values( array_unique( $nodes ) ),
			)
		);
	}

	/**
	 * A destination site that isn't paired (EO-IMP-010).
	 *
	 * @param string $url       Site URL.
	 * @param string $source_id Task source ID.
	 * @param string $message   Plain message.
	 */
	public function unmatched_site( string $url, string $source_id, string $message ): void {
		$sites = is_array( $this->data['unmatched_sites'] ) ? $this->data['unmatched_sites'] : array();
		foreach ( $sites as $index => $site ) {
			if ( ( $site['url'] ?? null ) === $url ) {
				$tasks                         = (array) ( $site['tasks'] ?? array() );
				$tasks[]                       = $source_id;
				$sites[ $index ]['tasks']      = array_values( array_unique( array_slice( $tasks, 0, 200 ) ) );
				$this->data['unmatched_sites'] = $sites;
				return;
			}
		}
		$sites[]                       = array(
			'url'     => $url,
			'message' => $message,
			'tasks'   => array( $source_id ),
		);
		$this->data['unmatched_sites'] = $sites;
	}

	/**
	 * Asset counters.
	 *
	 * @param string $key `verified`, `checksum_failed` or `reused`.
	 */
	public function asset( string $key ): void {
		$this->data['assets'][ $key ] = (int) ( $this->data['assets'][ $key ] ?? 0 ) + 1;
	}

	/**
	 * Set the user mapping section.
	 *
	 * @param array<string, mixed> $mapping `{matched, unmatched, role_suggestions}`.
	 */
	public function set_user_mapping( array $mapping ): void {
		$this->data['user_mapping'] = $mapping;
	}

	/**
	 * Set validation errors and warnings.
	 *
	 * @param list<array<string, mixed>> $errors   Errors.
	 * @param list<array<string, mixed>> $warnings Warnings.
	 */
	public function set_validation( array $errors, array $warnings ): void {
		$this->data['validation'] = array(
			'errors'   => array_slice( $errors, 0, self::LIST_MAX ),
			'warnings' => array_slice( $warnings, 0, self::LIST_MAX ),
		);
	}

	/**
	 * The manifest's `warnings[]` (dropped and skipped data, R415).
	 *
	 * @param array<int, mixed> $warnings Warnings.
	 */
	public function set_source_warnings( array $warnings ): void {
		$this->data['source_warnings'] = array_values( array_filter( $warnings, 'is_array' ) );
	}

	/**
	 * Mark a phase start or end (the phase log, TC-IMP-004g).
	 *
	 * @param string $phase Phase.
	 * @param string $what  `started` or `finished`.
	 * @param string $when  UTC date.
	 */
	public function phase( string $phase, string $what, string $when ): void {
		if ( ! isset( $this->data['phases'][ $phase ][ $what ] ) ) {
			$this->data['phases'][ $phase ][ $what ] = $when;
		}
	}

	/**
	 * Set a top-level value.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 */
	public function set( string $key, $value ): void {
		$this->data[ $key ] = $value;
	}

	/**
	 * Read a top-level value.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public function get( string $key ) {
		return $this->data[ $key ] ?? null;
	}

	/**
	 * Append to a list, up to LIST_MAX.
	 *
	 * @param string $key   List.
	 * @param mixed  $entry Entry.
	 */
	private function push( string $key, $entry ): void {
		$list = is_array( $this->data[ $key ] ?? null ) ? $this->data[ $key ] : array();
		if ( count( $list ) < self::LIST_MAX ) {
			$list[] = $entry;
		}
		$this->data[ $key ] = $list;
	}
}
