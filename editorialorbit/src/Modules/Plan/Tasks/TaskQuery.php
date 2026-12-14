<?php
/**
 * The filters of `GET /tasks`, cleaned into one value the repository turns into SQL.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Tasks;

use EditorialOrbit\Core\Refs;
use EditorialOrbit\Support\Dates;

defined( 'ABSPATH' ) || exit;

/**
 * One query API for every Plan view (Plan rule 1, EO-PLAN-007). Built from the request
 * arguments after the `eorb_task_query_args` filter. Run-based filters (`workflow[]`, `step`,
 * `assignee_current_step_only`, `my_tasks`, `team`) and `site[]` arrive with the modules that
 * own that data; `campaign_ids` is filled by Pro (sub-campaigns already expanded).
 */
final class TaskQuery {

	public const ORDERBY = array( 'title', 'status', 'post_type', 'assignee', 'step', 'planned_at', 'due_at', 'campaign', 'updated_at' );

	/**
	 * Range start on the planned (or, in Scheduled mode, publish) date, UTC.
	 *
	 * @var string|null
	 */
	public ?string $start = null;

	/**
	 * Range end, UTC.
	 *
	 * @var string|null
	 */
	public ?string $end = null;

	/**
	 * Only tasks without a planned date.
	 *
	 * @var bool
	 */
	public bool $unscheduled = false;

	/**
	 * Statuses; `needs-changes` means a sent-back draft and `draft` the others.
	 *
	 * @var list<string>
	 */
	public array $statuses = array();

	/**
	 * Post types.
	 *
	 * @var list<string>
	 */
	public array $post_types = array();

	/**
	 * Assignees.
	 *
	 * @var list<int>
	 */
	public array $assignees = array();

	/**
	 * Creators.
	 *
	 * @var list<int>
	 */
	public array $authors = array();

	/**
	 * Category term IDs of the linked post.
	 *
	 * @var list<int>
	 */
	public array $categories = array();

	/**
	 * Campaign IDs (primary or linked), sub-campaigns already expanded (Pro).
	 *
	 * @var list<int>
	 */
	public array $campaign_ids = array();

	/**
	 * Only overdue tasks.
	 *
	 * @var bool
	 */
	public bool $overdue = false;

	/**
	 * AI-assisted tasks only (true), tasks without AI help only (false), or both (null) (EO-AI-015).
	 *
	 * @var bool|null
	 */
	public ?bool $ai_assisted = null;

	/**
	 * Only tasks without a linked post.
	 *
	 * @var bool
	 */
	public bool $no_post = false;

	/**
	 * Only tasks without a campaign.
	 *
	 * @var bool
	 */
	public bool $no_campaign = false;

	/**
	 * Only tasks waiting on an open dependency.
	 *
	 * @var bool
	 */
	public bool $waiting = false;

	/**
	 * Assigned to this user ("mine").
	 *
	 * @var int|null
	 */
	public ?int $assigned_to = null;

	/**
	 * Created by this user.
	 *
	 * @var int|null
	 */
	public ?int $created_by = null;

	/**
	 * Watched by this user.
	 *
	 * @var int|null
	 */
	public ?int $watched_by = null;

	/**
	 * Date = scheduled/published date instead of the planned date (EO-PLAN-040).
	 *
	 * @var bool
	 */
	public bool $scheduled_mode = false;

	/**
	 * Title search (2+ characters), or a `TSK-n` reference.
	 *
	 * @var string
	 */
	public string $search = '';

	/**
	 * Task ID when the search is a `TSK-n` reference.
	 *
	 * @var int|null
	 */
	public ?int $ref_id = null;

	/**
	 * Only these task IDs (e.g. Home's My work for `my_tasks=1`), or null for no limit.
	 *
	 * @var array<int, int>|null
	 */
	public ?array $ids = null;

	/**
	 * Archived tasks instead of live ones.
	 *
	 * @var bool
	 */
	public bool $archived = false;

	/**
	 * Sort column.
	 *
	 * @var string
	 */
	public string $orderby = 'planned_at';

	/**
	 * Sort direction.
	 *
	 * @var string
	 */
	public string $order = 'ASC';

	/**
	 * Build from request arguments.
	 *
	 * @param array<string, mixed> $args    Arguments, after `eorb_task_query_args`.
	 * @param int                  $user_id Current user, for "mine", "created by me", "watched".
	 */
	public static function from_args( array $args, int $user_id ): self {
		$query = new self();

		$query->start       = self::date( $args['start'] ?? null );
		$query->end         = self::date( $args['end'] ?? null );
		$query->unscheduled = self::flag( $args['unscheduled'] ?? false );
		$query->statuses    = self::strings( $args['status'] ?? array() );
		$query->post_types  = self::strings( $args['post_type'] ?? array() );
		$query->assignees   = self::ints( $args['assignee'] ?? array() );
		$query->authors     = self::ints( $args['author'] ?? array() );
		$query->categories  = self::ints( $args['category'] ?? array() );
		$query->overdue     = self::flag( $args['overdue'] ?? false );
		if ( isset( $args['ai_assisted'] ) && '' !== $args['ai_assisted'] ) {
			$query->ai_assisted = in_array( $args['ai_assisted'], array( true, 1, '1', 'true', 'yes' ), true );
		}
		$query->no_post     = self::flag( $args['no_post'] ?? false );
		$query->no_campaign = self::flag( $args['no_campaign'] ?? false );
		$query->waiting     = self::flag( $args['waiting'] ?? false );
		$query->archived    = self::flag( $args['archived'] ?? false );

		$query->campaign_ids   = self::ints( $args['campaign_ids'] ?? array() );
		$query->ids            = isset( $args['ids'] ) && is_array( $args['ids'] ) ? self::ints( $args['ids'] ) : null;
		$query->scheduled_mode = self::flag( $args['scheduled_mode'] ?? false );

		if ( self::flag( $args['mine'] ?? false ) ) {
			$query->assigned_to = $user_id;
		}
		if ( self::flag( $args['created_by_me'] ?? false ) ) {
			$query->created_by = $user_id;
		}
		if ( self::flag( $args['watched'] ?? false ) ) {
			$query->watched_by = $user_id;
		}

		$search = isset( $args['search'] ) && is_string( $args['search'] ) ? trim( $args['search'] ) : '';
		if ( '' !== $search ) {
			$ref = Refs::parse( $search );
			if ( null !== $ref && 'task' === $ref['type'] ) {
				$query->ref_id = $ref['id'];
			} else {
				$query->search = $search;
			}
		}

		$orderby = isset( $args['orderby'] ) && is_string( $args['orderby'] ) ? $args['orderby'] : 'planned_at';
		if ( in_array( $orderby, self::ORDERBY, true ) ) {
			$query->orderby = $orderby;
		}
		$query->order = isset( $args['order'] ) && is_string( $args['order'] ) && 'desc' === strtolower( $args['order'] ) ? 'DESC' : 'ASC';

		return $query;
	}

	/**
	 * Whether a date range was asked for.
	 */
	public function has_range(): bool {
		return null !== $this->start || null !== $this->end;
	}

	/**
	 * A UTC database date, or null.
	 *
	 * @param mixed $value Raw value.
	 */
	private static function date( $value ): ?string {
		return is_string( $value ) && '' !== trim( $value ) ? Dates::to_utc( $value ) : null;
	}

	/**
	 * A boolean flag (`1`, `true`, `"true"`).
	 *
	 * @param mixed $value Raw value.
	 */
	private static function flag( $value ): bool {
		return in_array( $value, array( true, 1, '1', 'true' ), true );
	}

	/**
	 * A list of non-empty strings.
	 *
	 * @param mixed $value Raw value (array or comma list).
	 * @return list<string>
	 */
	private static function strings( $value ): array {
		if ( is_string( $value ) ) {
			$value = explode( ',', $value );
		}

		if ( ! is_array( $value ) ) {
			return array();
		}

		$out = array();
		foreach ( $value as $item ) {
			if ( is_string( $item ) && '' !== trim( $item ) ) {
				$out[] = sanitize_key( $item );
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * A list of positive integers.
	 *
	 * @param mixed $value Raw value (array or comma list).
	 * @return list<int>
	 */
	private static function ints( $value ): array {
		if ( is_string( $value ) || is_int( $value ) ) {
			$value = explode( ',', (string) $value );
		}

		if ( ! is_array( $value ) ) {
			return array();
		}

		$out = array();
		foreach ( $value as $item ) {
			if ( is_numeric( $item ) && (int) $item > 0 ) {
				$out[] = (int) $item;
			}
		}

		return array_values( array_unique( $out ) );
	}
}
