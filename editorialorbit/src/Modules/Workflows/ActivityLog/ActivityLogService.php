<?php
/**
 * The Activity log: filters, pages and the shape of each entry (EO-WF-017, SCR-CORE-03).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\ActivityLog;

use DateTimeImmutable;
use DateTimeZone;
use EditorialOrbit\Core\Activity\ActivityLabels;
use EditorialOrbit\Core\Activity\Rest\ActivityController;
use EditorialOrbit\Core\Refs;
use EditorialOrbit\Support\Dates;
use Exception;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the screen's filters (`from`, `to`, `user[]`, `action[]`, `type[]`, `workflow[]`,
 * `campaign[]`, `q`) into repository filters, and each stored row into the entry the screen
 * and the CSV show. System entries (actor 0) read "EditorialOrbit" (SCR-CORE-03).
 *
 * @phpstan-import-type LogFilters from ActivityLogRepository
 * @phpstan-import-type LogRow from ActivityLogRepository
 */
class ActivityLogService {

	/**
	 * Entries per page (EO-WF-017: 50).
	 */
	public const PER_PAGE = 50;

	/**
	 * Build the service.
	 *
	 * @param ActivityLogRepository $repository Storage.
	 * @param ActivityLabels        $labels     Action labels.
	 * @param ActivityController    $history    Free's per-object shape, reused for each entry.
	 */
	public function __construct( private ActivityLogRepository $repository, private ActivityLabels $labels, private ActivityController $history ) {}

	/**
	 * Repository filters from the screen's parameters. Dates without a time are whole days
	 * in the site's time zone.
	 *
	 * @param array<string, mixed> $params Parameters.
	 * @return LogFilters
	 */
	public function filters( array $params ): array {
		$search  = isset( $params['q'] ) && is_scalar( $params['q'] ) ? trim( (string) $params['q'] ) : '';
		$filters = array(
			'from'         => self::date_param( $params['from'] ?? null, false ),
			'to'           => self::date_param( $params['to'] ?? null, true ),
			'actor_ids'    => self::ints( $params['user'] ?? array(), true ),
			'actions'      => self::action_list( $params['action'] ?? array() ),
			'workflow_ids' => self::ints( $params['workflow'] ?? array(), false ),
			'campaign_ids' => self::ints( $params['campaign'] ?? array(), false ),
			'search'       => '' === $search ? null : $search,
			'sources'      => array_values( array_intersect( self::strings( $params['source'] ?? array() ), \EditorialOrbit\Core\Activity\ActivityLogger::SOURCES ) ),
		);

		$types    = array_values( array_intersect( self::strings( $params['type'] ?? array() ), ActivityLogTypes::keys() ) );
		$filters += ActivityLogTypes::filters( $types );

		if ( '' !== $search ) {
			$needle                    = function_exists( 'mb_strtolower' ) ? mb_strtolower( $search ) : strtolower( $search );
			$filters['search_actions'] = array();
			foreach ( $this->labels->all() as $action => $label ) {
				$haystack = function_exists( 'mb_strtolower' ) ? mb_strtolower( $label ) : strtolower( $label );
				if ( false !== strpos( $haystack, $needle ) ) {
					$filters['search_actions'][] = $action;
				}
			}
		}

		return $filters;
	}

	/**
	 * One page of entries and the total.
	 *
	 * @param array<string, mixed> $params   Parameters.
	 * @param int                  $page     Page, from 1.
	 * @param int                  $per_page Entries per page.
	 * @return array{entries: list<array<string, mixed>>, total: int}
	 */
	public function page( array $params, int $page, int $per_page ): array {
		$filters = $this->filters( $params );
		$rows    = $this->repository->search( $filters, $per_page, ( max( 1, $page ) - 1 ) * $per_page );

		return array(
			'entries' => array_map( array( $this, 'entry' ), $rows ),
			'total'   => $this->repository->count( $filters ),
		);
	}

	/**
	 * The public shape of one entry: free's `GET /activity` shape plus `type`, `type_label`,
	 * `task` and `campaign` (rest-api.md: `ActivityEntry + task:{id,title}`).
	 *
	 * @param array $row Stored row with titles.
	 * @phpstan-param LogRow $row
	 * @return array<string, mixed>
	 */
	public function entry( array $row ): array {
		$entry = $this->history->prepare_entry( $row );

		if ( $row['actor_id'] <= 0 && null === $row['actor_label'] ) {
			$entry['actor'] = array( 'label' => __( 'EditorialOrbit', 'editorialorbit' ) );
		}

		$type                  = ActivityLogTypes::of( $row['action'] );
		$entry['type']         = $type;
		$entry['type_label']   = ActivityLogTypes::label( $type );
		$entry['source_label'] = self::source_label( $row['source'] );

		$entry['task'] = null === $row['task_id'] ? null : array(
			'id'    => $row['task_id'],
			'ref'   => Refs::task( $row['task_id'] ),
			'title' => null === $row['task_title'] ? '' : $row['task_title'],
			'url'   => esc_url_raw( admin_url( 'admin.php?page=eorb-task&id=' . $row['task_id'] ) ),
		);

		$entry['campaign'] = null === $row['campaign_id'] ? null : array(
			'id'    => $row['campaign_id'],
			'ref'   => Refs::campaign( $row['campaign_id'] ),
			'title' => null === $row['campaign_title'] ? '' : $row['campaign_title'],
		);

		return $entry;
	}

	/**
	 * What the filters offer: people in the log, event types, sets of steps and campaigns.
	 *
	 * @return array{people: list<array{id: int, name: string}>, types: list<array{key: string, label: string}>, workflows: list<array{id: int, name: string}>, campaigns: list<array{id: int, title: string}>}
	 */
	public function options(): array {
		$people = array();
		foreach ( $this->repository->actors() as $actor ) {
			$people[] = array(
				'id'   => $actor['actor_id'],
				'name' => self::actor_name( $actor['actor_id'], $actor['actor_label'] ),
			);
		}
		usort( $people, static fn( array $a, array $b ): int => strcasecmp( $a['name'], $b['name'] ) );

		$types = array();
		foreach ( ActivityLogTypes::labels() as $key => $label ) {
			$types[] = array(
				'key'   => $key,
				'label' => $label,
			);
		}

		return array(
			'people'    => $people,
			'types'     => $types,
			'workflows' => $this->repository->workflows(),
			'campaigns' => $this->repository->campaigns(),
		);
	}

	/**
	 * A person's name for lists and the CSV: the stored label wins (agents, deleted users),
	 * then the display name; actor 0 is EditorialOrbit.
	 *
	 * @param int         $actor_id    User ID.
	 * @param string|null $actor_label Stored label.
	 */
	public static function actor_name( int $actor_id, ?string $actor_label ): string {
		if ( null !== $actor_label && '' !== $actor_label ) {
			return $actor_label;
		}
		if ( $actor_id <= 0 ) {
			return __( 'EditorialOrbit', 'editorialorbit' );
		}

		$user = get_userdata( $actor_id );

		return $user instanceof WP_User ? (string) $user->display_name : __( 'Deleted user', 'editorialorbit' );
	}

	/**
	 * Where a change came from, in plain words ("Details for support").
	 *
	 * @param string $source Stored source.
	 */
	public static function source_label( string $source ): string {
		$labels = array(
			'ui'     => __( 'Web', 'editorialorbit' ),
			'rest'   => __( 'REST', 'editorialorbit' ),
			'cli'    => __( 'WP-CLI', 'editorialorbit' ),
			'cron'   => __( 'Scheduled', 'editorialorbit' ),
			'import' => __( 'Import', 'editorialorbit' ),
			'xmlrpc' => __( 'XML-RPC', 'editorialorbit' ),
			'hub'    => __( 'Site', 'editorialorbit' ),
			'agent'  => __( 'Agent', 'editorialorbit' ),
		);

		return $labels[ $source ] ?? $source;
	}

	/**
	 * A UTC database value from `Y-m-d` (a whole day in the site's time zone: its start, or
	 * its end when `$end_of_day`) or a full date and time.
	 *
	 * @param mixed $value      Parameter.
	 * @param bool  $end_of_day Whether a bare date means the end of that day.
	 */
	public static function date_param( $value, bool $end_of_day ): ?string {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return null;
		}

		$value = trim( $value );
		if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			try {
				$day = new DateTimeImmutable( $value . ( $end_of_day ? ' 23:59:59' : ' 00:00:00' ), wp_timezone() );
			} catch ( Exception $e ) {
				return null;
			}

			return $day->setTimezone( new DateTimeZone( 'UTC' ) )->format( Dates::DB_FORMAT );
		}

		return Dates::to_utc( $value );
	}

	/**
	 * Whole numbers from a list (or one value).
	 *
	 * @param mixed $value     Parameter.
	 * @param bool  $with_zero Whether 0 is allowed (actor 0 is EditorialOrbit).
	 * @return list<int>
	 */
	private static function ints( $value, bool $with_zero ): array {
		$ints = array();
		foreach ( is_array( $value ) ? $value : array( $value ) as $item ) {
			if ( is_numeric( $item ) && (int) $item >= ( $with_zero ? 0 : 1 ) ) {
				$ints[] = (int) $item;
			}
		}

		return array_values( array_unique( $ints ) );
	}

	/**
	 * Strings from a list (or one value).
	 *
	 * @param mixed $value Parameter.
	 * @return list<string>
	 */
	private static function strings( $value ): array {
		$strings = array();
		foreach ( is_array( $value ) ? $value : array( $value ) as $item ) {
			if ( is_string( $item ) && '' !== $item ) {
				$strings[] = $item;
			}
		}

		return array_values( array_unique( $strings ) );
	}

	/**
	 * Valid action names.
	 *
	 * @param mixed $value Parameter.
	 * @return list<string>
	 */
	private static function action_list( $value ): array {
		return array_values(
			array_filter(
				self::strings( $value ),
				static fn( string $action ): bool => 1 === preg_match( '/^[a-z0-9_]+(\.[a-z0-9_]+)+$/', $action ) && strlen( $action ) <= 64
			)
		);
	}
}
