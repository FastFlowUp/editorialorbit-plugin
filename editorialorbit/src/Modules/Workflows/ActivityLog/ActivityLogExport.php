<?php
/**
 * The `activity_log` CSV export (EO-WF-017).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\ActivityLog;

use DateTimeImmutable;
use DateTimeZone;
use EditorialOrbit\Core\Activity\ActivityLabels;
use EditorialOrbit\Core\Exports\ExportType;
use EditorialOrbit\Core\Refs;
use EditorialOrbit\Support\Dates;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * The filtered Activity log as CSV, newest first, one row per entry. Only people with
 * `eorb_manage_settings` may export it, the same as reading the log.
 *
 * @phpstan-import-type LogRow from ActivityLogRepository
 */
final class ActivityLogExport implements ExportType {

	/**
	 * The `eorb_exports.type` key.
	 */
	public const TYPE = 'activity_log';

	/**
	 * Build the export.
	 *
	 * @param ActivityLogRepository $repository Storage.
	 * @param ActivityLogService    $log        Filters.
	 * @param ActivityLabels        $labels     Action labels.
	 */
	public function __construct( private ActivityLogRepository $repository, private ActivityLogService $log, private ActivityLabels $labels ) {}

	/**
	 * Same as reading the log.
	 */
	public function capability(): string {
		return 'eorb_manage_settings';
	}

	/**
	 * The header row.
	 *
	 * @return list<string>
	 */
	public function columns(): array {
		return array(
			__( 'Date and time', 'editorialorbit' ),
			__( 'Who', 'editorialorbit' ),
			__( 'Event', 'editorialorbit' ),
			__( 'Type', 'editorialorbit' ),
			__( 'Task', 'editorialorbit' ),
			__( 'Task title', 'editorialorbit' ),
			__( 'Campaign', 'editorialorbit' ),
			__( 'Source', 'editorialorbit' ),
			__( 'By agent', 'editorialorbit' ),
			__( 'Action', 'editorialorbit' ),
			__( 'Before', 'editorialorbit' ),
			__( 'After', 'editorialorbit' ),
			__( 'Details', 'editorialorbit' ),
		);
	}

	/**
	 * `activity-log-YYYY-MM-DD.csv`, dated in the site's time zone.
	 *
	 * @param array<string, mixed> $params Stored parameters.
	 */
	public function file_name( array $params ): string {
		return 'activity-log-' . wp_date( 'Y-m-d' ) . '.csv';
	}

	/**
	 * One batch, newest first, after the cursor `created_at|id`.
	 *
	 * @param array<string, mixed> $params  Stored parameters.
	 * @param string|null          $cursor  Cursor.
	 * @param int                  $limit   Batch size.
	 * @param int                  $user_id Requesting user (the capability is checked by the job).
	 * @return array{rows: list<list<string|int|float|null>>, cursor: string|null}
	 */
	public function rows( array $params, ?string $cursor, int $limit, int $user_id ): array {
		$created_at = '';
		$id         = 0;
		if ( null !== $cursor && 1 === preg_match( '/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\|(\d+)$/', $cursor, $match ) ) {
			$created_at = $match[1];
			$id         = (int) $match[2];
		}

		$found = $this->repository->search_before( $this->log->filters( $params ), $created_at, $id, $limit );
		$rows  = array_map( array( $this, 'row' ), $found );
		$last  = end( $found );

		return array(
			'rows'   => $rows,
			'cursor' => count( $found ) < $limit || false === $last ? null : $last['created_at'] . '|' . $last['id'],
		);
	}

	/**
	 * One CSV row.
	 *
	 * @param array $row Stored row.
	 * @phpstan-param LogRow $row
	 * @return list<string|int|float|null>
	 */
	public function row( array $row ): array {
		$type = ActivityLogTypes::of( $row['action'] );

		return array(
			self::site_time( $row['created_at'] ),
			ActivityLogService::actor_name( $row['actor_id'], $row['actor_label'] ),
			$this->labels->label( $row['action'] ),
			ActivityLogTypes::label( $type ),
			null === $row['task_id'] ? '' : Refs::task( $row['task_id'] ),
			null === $row['task_title'] ? '' : $row['task_title'],
			null === $row['campaign_title'] ? '' : $row['campaign_title'],
			ActivityLogService::source_label( $row['source'] ),
			self::agent_name( $row ),
			$row['action'],
			self::compact( $row['before_value'] ),
			self::compact( $row['after_value'] ),
			self::compact( $row['meta'] ),
		);
	}

	/**
	 * The agent's name for an agent's change, else empty ("By agent" column, EO-AGT-009).
	 *
	 * @param array $row Stored row.
	 * @phpstan-param LogRow $row
	 */
	private static function agent_name( array $row ): string {
		if ( 'agent' !== $row['source'] ) {
			return '';
		}
		$meta = null === $row['meta'] ? null : json_decode( $row['meta'], true );

		return is_array( $meta ) && isset( $meta['agent_name'] ) && is_string( $meta['agent_name'] ) ? $meta['agent_name'] : __( 'Agent', 'editorialorbit' );
	}

	/**
	 * A stored UTC time in the site's time zone, `Y-m-d H:i:s`.
	 *
	 * @param string $utc Stored time.
	 */
	private static function site_time( string $utc ): string {
		$date = DateTimeImmutable::createFromFormat( Dates::DB_FORMAT, $utc, new DateTimeZone( 'UTC' ) );

		return false === $date ? $utc : $date->setTimezone( wp_timezone() )->format( Dates::DB_FORMAT );
	}

	/**
	 * A stored JSON value as short text: a plain string stays as it is.
	 *
	 * @param string|null $json Stored JSON.
	 */
	private static function compact( ?string $json ): string {
		if ( null === $json || '' === $json ) {
			return '';
		}

		$value = Json::decode_or( $json, $json );
		if ( is_string( $value ) || is_int( $value ) || is_float( $value ) ) {
			return (string) $value;
		}
		if ( null === $value ) {
			return '';
		}

		return Json::encode( $value );
	}
}
