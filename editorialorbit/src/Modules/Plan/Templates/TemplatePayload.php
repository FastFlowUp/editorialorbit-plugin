<?php
/**
 * The template payload: its shape, its checks, date offsets and title placeholders
 * (EO-PLAN-029, data-model.md §3.34).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Templates;

use DateTimeImmutable;
use DateTimeZone;

defined( 'ABSPATH' ) || exit;

/**
 * Pure functions, no database. A payload is:
 *
 *     {
 *       version: 1,
 *       dates: "relative" | "none",          // SCR-PLAN-15 "Dates"
 *       visibility: "everyone" | "me",       // SCR-PLAN-15 "Who can use it"
 *       include: {tasks, brief, fields, assignees, sub_campaigns},
 *       campaign: Node,                      // type campaign
 *       task: Skeleton                       // type task
 *     }
 *     Node     = {title, description, color, start_offset, duration, owner_id, labels, fields,
 *                 brief, tasks: Skeleton[], children: Node[]}
 *     Skeleton = {title, post_type, workflow_id, create_post, planned_offset, planned_time,
 *                 planned_all_day, due_offset, due_time, assignee_id, labels, fields,
 *                 brief: {sections, links} | null}
 *
 * Offsets are whole days from the start date chosen when the template is used (site time);
 * times are `HH:MM` in site time. The workflow carries the steps and their checklist (R193).
 * Titles may hold the placeholders `{start_date}`, `{year}`, `{month}` and `{campaign}`.
 */
final class TemplatePayload {

	public const VERSION = 1;

	public const DATES_RELATIVE = 'relative';
	public const DATES_NONE     = 'none';

	public const VISIBILITY_EVERYONE = 'everyone';
	public const VISIBILITY_ME       = 'me';

	/**
	 * Most campaigns in one template (root and sub-campaigns).
	 */
	public const MAX_CAMPAIGNS = 100;

	/**
	 * Most task skeletons in one template.
	 */
	public const MAX_TASKS = 300;

	/**
	 * Levels of a campaign tree, root included (EO-PLAN-012: 5 levels).
	 */
	public const MAX_LEVELS = 5;

	/**
	 * Largest offset or duration in days, either way.
	 */
	public const MAX_DAYS = 3650;

	/**
	 * Title length (tasks and campaigns, 1–200).
	 */
	public const MAX_TITLE = 200;

	/**
	 * Placeholders a title may use.
	 *
	 * @var list<string>
	 */
	public const PLACEHOLDERS = array( '{start_date}', '{year}', '{month}', '{campaign}' );

	/**
	 * The "Include" choices of Save as template, with their defaults (SCR-PLAN-15).
	 *
	 * @var array<string, bool>
	 */
	public const INCLUDE_DEFAULTS = array(
		'tasks'         => true,
		'brief'         => true,
		'fields'        => true,
		'assignees'     => false,
		'sub_campaigns' => true,
	);

	/**
	 * Clean a whole payload of a type. Problems go to `$errors` keyed `payload.<path>`.
	 *
	 * @param string                $type   `campaign` or `task`.
	 * @param mixed                 $raw    Payload as sent or stored.
	 * @param array<string, string> $errors Errors so far.
	 * @return array<string, mixed>
	 */
	public static function clean( string $type, $raw, array &$errors ): array {
		$raw = is_array( $raw ) ? $raw : array();
		if ( array() === $raw ) {
			$errors['payload'] = __( 'Add what the template creates.', 'editorialorbit' );
		}

		$payload = array(
			'version'    => self::VERSION,
			'dates'      => self::DATES_NONE === ( $raw['dates'] ?? null ) ? self::DATES_NONE : self::DATES_RELATIVE,
			'visibility' => self::VISIBILITY_ME === ( $raw['visibility'] ?? null ) ? self::VISIBILITY_ME : self::VISIBILITY_EVERYONE,
			'include'    => self::clean_include( $raw['include'] ?? null ),
		);

		$counts = array(
			'campaigns' => 0,
			'tasks'     => 0,
		);
		if ( Template::TYPE_CAMPAIGN === $type ) {
			if ( ! isset( $raw['campaign'] ) || ! is_array( $raw['campaign'] ) ) {
				$errors['payload.campaign'] = __( 'Add the campaign the template creates.', 'editorialorbit' );
				$raw['campaign']            = array();
			}
			$payload['campaign'] = self::clean_node( $raw['campaign'], 1, 'payload.campaign', $counts, $errors );
		} else {
			if ( ! isset( $raw['task'] ) || ! is_array( $raw['task'] ) ) {
				$errors['payload.task'] = __( 'Add the task the template creates.', 'editorialorbit' );
				$raw['task']            = array();
			}
			$payload['task'] = self::clean_task( $raw['task'], 'payload.task', $counts, $errors );
		}

		if ( $counts['campaigns'] > self::MAX_CAMPAIGNS ) {
			/* translators: %d: most campaigns. */
			$errors['payload.campaign'] = sprintf( __( 'A template can hold up to %d campaigns.', 'editorialorbit' ), self::MAX_CAMPAIGNS );
		}
		if ( $counts['tasks'] > self::MAX_TASKS ) {
			/* translators: %d: most tasks. */
			$errors['payload'] = sprintf( __( 'A template can hold up to %d tasks.', 'editorialorbit' ), self::MAX_TASKS );
		}

		return self::DATES_NONE === $payload['dates'] ? self::without_dates( $payload ) : $payload;
	}

	/**
	 * The "Include" choices, with defaults for those left out.
	 *
	 * @param mixed $raw `{tasks?, brief?, fields?, assignees?, sub_campaigns?}`.
	 * @return array<string, bool>
	 */
	public static function clean_include( $raw ): array {
		$include = self::INCLUDE_DEFAULTS;
		if ( is_array( $raw ) ) {
			foreach ( array_keys( $include ) as $key ) {
				if ( array_key_exists( $key, $raw ) ) {
					$include[ $key ] = in_array( $raw[ $key ], array( true, 1, '1', 'true' ), true );
				}
			}
		}

		return $include;
	}

	/**
	 * One campaign node and everything under it.
	 *
	 * @param mixed                 $raw    Node.
	 * @param int                   $level  1 for the root.
	 * @param string                $path   Error key prefix.
	 * @param array<string, int>    $counts Campaign and task counts so far.
	 * @param array<string, string> $errors Errors so far.
	 * @return array<string, mixed>
	 */
	private static function clean_node( $raw, int $level, string $path, array &$counts, array &$errors ): array {
		$raw = is_array( $raw ) ? $raw : array();
		++$counts['campaigns'];

		$color = isset( $raw['color'] ) && is_string( $raw['color'] ) ? $raw['color'] : '';
		if ( '' !== $color && 1 !== preg_match( '/^#[0-9a-fA-F]{6}$/', $color ) ) {
			$errors[ $path . '.color' ] = __( 'Use a colour like #2271b1.', 'editorialorbit' );
			$color                      = '';
		}

		$node = array(
			'title'        => self::clean_title( $raw['title'] ?? null, $path . '.title', $errors ),
			'description'  => isset( $raw['description'] ) && is_string( $raw['description'] ) ? self::cut( $raw['description'], 5000 ) : '',
			'color'        => $color,
			'start_offset' => 1 === $level ? 0 : self::clean_days( $raw['start_offset'] ?? null, $path . '.start_offset', $errors ),
			'duration'     => self::clean_days( $raw['duration'] ?? null, $path . '.duration', $errors, 0 ),
			'owner_id'     => self::positive_int( $raw['owner_id'] ?? null ),
			'labels'       => self::clean_labels( $raw['labels'] ?? null, $path . '.labels', $errors ),
			'fields'       => self::clean_fields( $raw['fields'] ?? null, $path . '.fields', $errors ),
			'brief'        => isset( $raw['brief'] ) && is_array( $raw['brief'] ) ? $raw['brief'] : null,
			'tasks'        => array(),
			'children'     => array(),
		);

		foreach ( self::list_of( $raw['tasks'] ?? null ) as $i => $task ) {
			$node['tasks'][] = self::clean_task( $task, $path . '.tasks.' . $i, $counts, $errors );
		}

		$children = self::list_of( $raw['children'] ?? null );
		if ( array() !== $children && $level >= self::MAX_LEVELS ) {
			$errors[ $path . '.children' ] = __( 'Campaigns can be nested 5 levels deep.', 'editorialorbit' );
			$children                      = array();
		}
		foreach ( $children as $i => $child ) {
			$node['children'][] = self::clean_node( $child, $level + 1, $path . '.children.' . $i, $counts, $errors );
		}

		return $node;
	}

	/**
	 * One task skeleton.
	 *
	 * @param mixed                 $raw    Skeleton.
	 * @param string                $path   Error key prefix.
	 * @param array<string, int>    $counts Campaign and task counts so far.
	 * @param array<string, string> $errors Errors so far.
	 * @return array<string, mixed>
	 */
	private static function clean_task( $raw, string $path, array &$counts, array &$errors ): array {
		$raw = is_array( $raw ) ? $raw : array();
		++$counts['tasks'];

		$post_type = isset( $raw['post_type'] ) && is_string( $raw['post_type'] ) && 1 === preg_match( '/^[a-z0-9_-]{1,20}$/', $raw['post_type'] ) ? $raw['post_type'] : 'post';

		$brief = null;
		if ( isset( $raw['brief'] ) && is_array( $raw['brief'] ) ) {
			$sections = array();
			foreach ( is_array( $raw['brief']['sections'] ?? null ) ? $raw['brief']['sections'] : array() as $key => $value ) {
				if ( is_string( $key ) && 1 === preg_match( '/^[a-z0-9_]{1,64}$/', $key ) && ( is_string( $value ) || is_int( $value ) ) ) {
					$sections[ $key ] = is_string( $value ) ? self::cut( $value, 20000 ) : $value;
				}
			}
			$links = array();
			foreach ( self::list_of( $raw['brief']['links'] ?? null ) as $link ) {
				if ( is_array( $link ) && isset( $link['url'] ) && is_string( $link['url'] ) && count( $links ) < 20 ) {
					$links[] = array(
						'url'   => self::cut( $link['url'], 2000 ),
						'label' => isset( $link['label'] ) && is_string( $link['label'] ) ? self::cut( $link['label'], 200 ) : '',
					);
				}
			}
			$brief = array() === $sections && array() === $links ? null : array(
				'sections' => $sections,
				'links'    => $links,
			);
		}

		return array(
			'title'           => self::clean_title( $raw['title'] ?? null, $path . '.title', $errors ),
			'post_type'       => $post_type,
			'workflow_id'     => self::positive_int( $raw['workflow_id'] ?? null ),
			'create_post'     => ! array_key_exists( 'create_post', $raw ) || in_array( $raw['create_post'], array( true, 1, '1', 'true' ), true ),
			'planned_offset'  => self::clean_days( $raw['planned_offset'] ?? null, $path . '.planned_offset', $errors ),
			'planned_time'    => self::clean_time( $raw['planned_time'] ?? null ),
			'planned_all_day' => in_array( $raw['planned_all_day'] ?? false, array( true, 1, '1', 'true' ), true ),
			'due_offset'      => self::clean_days( $raw['due_offset'] ?? null, $path . '.due_offset', $errors ),
			'due_time'        => self::clean_time( $raw['due_time'] ?? null ),
			'assignee_id'     => self::positive_int( $raw['assignee_id'] ?? null ),
			'labels'          => self::clean_labels( $raw['labels'] ?? null, $path . '.labels', $errors ),
			'fields'          => self::clean_fields( $raw['fields'] ?? null, $path . '.fields', $errors ),
			'brief'           => $brief,
		);
	}

	/**
	 * The payload with every offset, duration and time taken out ("No dates").
	 *
	 * @param array<string, mixed> $payload Payload.
	 * @return array<string, mixed>
	 */
	public static function without_dates( array $payload ): array {
		$payload['dates'] = self::DATES_NONE;
		if ( isset( $payload['campaign'] ) && is_array( $payload['campaign'] ) ) {
			$payload['campaign'] = self::node_without_dates( $payload['campaign'] );
		}
		if ( isset( $payload['task'] ) && is_array( $payload['task'] ) ) {
			$payload['task'] = self::task_without_dates( $payload['task'] );
		}

		return $payload;
	}

	/**
	 * A node without dates.
	 *
	 * @param array<string, mixed> $node Node.
	 * @return array<string, mixed>
	 */
	private static function node_without_dates( array $node ): array {
		$node['start_offset'] = isset( $node['start_offset'] ) && 0 === $node['start_offset'] ? 0 : null;
		$node['duration']     = null;
		$node['tasks']        = array_map( array( self::class, 'task_without_dates' ), is_array( $node['tasks'] ?? null ) ? $node['tasks'] : array() );
		$node['children']     = array_map( array( self::class, 'node_without_dates' ), is_array( $node['children'] ?? null ) ? $node['children'] : array() );

		return $node;
	}

	/**
	 * A task skeleton without dates.
	 *
	 * @param array<string, mixed> $task Skeleton.
	 * @return array<string, mixed>
	 */
	private static function task_without_dates( array $task ): array {
		$task['planned_offset'] = null;
		$task['planned_time']   = null;
		$task['due_offset']     = null;
		$task['due_time']       = null;

		return $task;
	}

	/**
	 * What a template creates, for lists: counts, whether a brief comes with it, and the sets of
	 * steps it uses.
	 *
	 * @param array<string, mixed> $payload Payload.
	 * @return array{campaigns: int, tasks: int, brief: bool, workflow_ids: list<int>}
	 */
	public static function summary( array $payload ): array {
		$summary = array(
			'campaigns'    => 0,
			'tasks'        => 0,
			'brief'        => false,
			'workflow_ids' => array(),
		);

		$add_task = static function ( array $task ) use ( &$summary ): void {
			++$summary['tasks'];
			if ( null !== ( $task['brief'] ?? null ) ) {
				$summary['brief'] = true;
			}
			if ( isset( $task['workflow_id'] ) && is_int( $task['workflow_id'] ) && ! in_array( $task['workflow_id'], $summary['workflow_ids'], true ) ) {
				$summary['workflow_ids'][] = $task['workflow_id'];
			}
		};
		$walk     = static function ( array $node ) use ( &$walk, &$summary, $add_task ): void {
			++$summary['campaigns'];
			if ( null !== ( $node['brief'] ?? null ) ) {
				$summary['brief'] = true;
			}
			foreach ( is_array( $node['tasks'] ?? null ) ? $node['tasks'] : array() as $task ) {
				if ( is_array( $task ) ) {
					$add_task( $task );
				}
			}
			foreach ( is_array( $node['children'] ?? null ) ? $node['children'] : array() as $child ) {
				if ( is_array( $child ) ) {
					$walk( $child );
				}
			}
		};

		if ( isset( $payload['campaign'] ) && is_array( $payload['campaign'] ) ) {
			$walk( $payload['campaign'] );
		}
		if ( isset( $payload['task'] ) && is_array( $payload['task'] ) ) {
			$add_task( $payload['task'] );
		}

		return $summary;
	}

	/**
	 * Levels of a campaign node (1 without children).
	 *
	 * @param array<string, mixed> $node Node.
	 */
	public static function levels( array $node ): int {
		$deepest = 0;
		foreach ( is_array( $node['children'] ?? null ) ? $node['children'] : array() as $child ) {
			if ( is_array( $child ) ) {
				$deepest = max( $deepest, self::levels( $child ) );
			}
		}

		return 1 + $deepest;
	}

	/**
	 * Fill a title's placeholders. Unknown `{…}` stay as typed; an empty result is the fallback.
	 *
	 * @param string                $pattern  Title with placeholders.
	 * @param array<string, string> $vars     `start_date`, `year`, `month`, `campaign`.
	 * @param string                $fallback Title when nothing is left.
	 */
	public static function fill_title( string $pattern, array $vars, string $fallback ): string {
		$replace = array();
		foreach ( self::PLACEHOLDERS as $placeholder ) {
			$replace[ $placeholder ] = $vars[ trim( $placeholder, '{}' ) ] ?? '';
		}

		$title = strtr( $pattern, $replace );
		$title = (string) preg_replace( '/\s+/u', ' ', $title );
		$title = (string) preg_replace( '#^[\s\-–—:·|,/]+|[\s\-–—:·|,/]+$#u', '', $title );

		return self::cut( '' === $title ? $fallback : $title, self::MAX_TITLE );
	}

	/**
	 * A `YYYY-MM-DD` date moved by whole days.
	 *
	 * @param string $ymd  Date.
	 * @param int    $days Days, either way.
	 */
	public static function add_days( string $ymd, int $days ): string {
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd, new DateTimeZone( 'UTC' ) );
		if ( false === $date ) {
			return $ymd;
		}

		return $date->modify( sprintf( '%+d days', $days ) )->format( 'Y-m-d' );
	}

	/**
	 * Whole days from one `YYYY-MM-DD` date to another.
	 *
	 * @param string $from Start date.
	 * @param string $to   Later (or earlier) date.
	 */
	public static function days_between( string $from, string $to ): int {
		$utc = new DateTimeZone( 'UTC' );
		$a   = DateTimeImmutable::createFromFormat( '!Y-m-d', $from, $utc );
		$b   = DateTimeImmutable::createFromFormat( '!Y-m-d', $to, $utc );
		if ( false === $a || false === $b ) {
			return 0;
		}

		return (int) round( ( $b->getTimestamp() - $a->getTimestamp() ) / 86400 );
	}

	/**
	 * Whether a value is a real `YYYY-MM-DD` date.
	 *
	 * @param mixed $value Value.
	 */
	public static function is_date( $value ): bool {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			return false;
		}
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, new DateTimeZone( 'UTC' ) );

		return false !== $date && $date->format( 'Y-m-d' ) === $value;
	}

	/**
	 * A title (1–200 characters; placeholders allowed).
	 *
	 * @param mixed                 $raw    Title.
	 * @param string                $key    Error key.
	 * @param array<string, string> $errors Errors so far.
	 */
	private static function clean_title( $raw, string $key, array &$errors ): string {
		$title = is_string( $raw ) ? trim( $raw ) : '';
		if ( '' === $title ) {
			$errors[ $key ] = __( 'Add a title.', 'editorialorbit' );
		}

		return self::cut( $title, self::MAX_TITLE );
	}

	/**
	 * Days within ±MAX_DAYS, or null.
	 *
	 * @param mixed                 $raw    Days.
	 * @param string                $key    Error key.
	 * @param array<string, string> $errors Errors so far.
	 * @param int|null              $min    Smallest allowed.
	 */
	private static function clean_days( $raw, string $key, array &$errors, ?int $min = null ): ?int {
		if ( null === $raw || '' === $raw ) {
			return null;
		}
		if ( ! is_int( $raw ) && ! ( is_string( $raw ) && 1 === preg_match( '/^-?\d+$/', $raw ) ) ) {
			$errors[ $key ] = __( 'Use a whole number of days.', 'editorialorbit' );
			return null;
		}
		$days = (int) $raw;
		if ( abs( $days ) > self::MAX_DAYS || ( null !== $min && $days < $min ) ) {
			$errors[ $key ] = __( 'Use a whole number of days.', 'editorialorbit' );
			return null;
		}

		return $days;
	}

	/**
	 * `HH:MM` or null.
	 *
	 * @param mixed $raw Time.
	 */
	private static function clean_time( $raw ): ?string {
		return is_string( $raw ) && 1 === preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $raw ) ? $raw : null;
	}

	/**
	 * Labels as `{type slug: [term slug, …]}`.
	 *
	 * @param mixed                 $raw    Labels.
	 * @param string                $key    Error key.
	 * @param array<string, string> $errors Errors so far.
	 * @return array<string, list<string>>
	 */
	private static function clean_labels( $raw, string $key, array &$errors ): array {
		if ( null === $raw ) {
			return array();
		}
		if ( ! is_array( $raw ) ) {
			$errors[ $key ] = __( 'Labels go as {type: [label, …]}.', 'editorialorbit' );
			return array();
		}

		$labels = array();
		foreach ( $raw as $type => $slugs ) {
			if ( ! is_string( $type ) || 1 !== preg_match( '/^[a-z0-9_-]{1,32}$/', $type ) || ! is_array( $slugs ) ) {
				$errors[ $key ] = __( 'Labels go as {type: [label, …]}.', 'editorialorbit' );
				continue;
			}
			$clean = array();
			foreach ( $slugs as $slug ) {
				if ( is_string( $slug ) && 1 === preg_match( '/^[a-z0-9_%-]{1,200}$/', $slug ) ) {
					$clean[] = $slug;
				}
			}
			if ( array() !== $clean ) {
				$labels[ $type ] = array_values( array_unique( $clean ) );
			}
		}

		return $labels;
	}

	/**
	 * Custom field values as `{key: value}` (values are checked when the template is used).
	 *
	 * @param mixed                 $raw    Fields.
	 * @param string                $key    Error key.
	 * @param array<string, string> $errors Errors so far.
	 * @return array<string, mixed>
	 */
	private static function clean_fields( $raw, string $key, array &$errors ): array {
		if ( null === $raw ) {
			return array();
		}
		if ( ! is_array( $raw ) ) {
			$errors[ $key ] = __( 'Fields go as {key: value}.', 'editorialorbit' );
			return array();
		}

		$fields = array();
		foreach ( $raw as $field => $value ) {
			if ( is_string( $field ) && 1 === preg_match( '/^[a-z0-9_]{1,64}$/', $field ) && ( is_scalar( $value ) || is_array( $value ) ) ) {
				$fields[ $field ] = $value;
			}
		}

		return $fields;
	}

	/**
	 * A positive integer, or null.
	 *
	 * @param mixed $raw Value.
	 */
	private static function positive_int( $raw ): ?int {
		return is_numeric( $raw ) && (int) $raw > 0 ? (int) $raw : null;
	}

	/**
	 * The items of a list (an object's values are taken in order).
	 *
	 * @param mixed $raw Value.
	 * @return list<mixed>
	 */
	private static function list_of( $raw ): array {
		return is_array( $raw ) ? array_values( $raw ) : array();
	}

	/**
	 * Cut a string to a length in characters.
	 *
	 * @param string $value  Value.
	 * @param int    $length Most characters.
	 */
	private static function cut( string $value, int $length ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $length ) : substr( $value, 0, $length );
	}
}
