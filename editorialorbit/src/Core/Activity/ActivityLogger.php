<?php
/**
 * Writes activity entries: one per change, append-only (EO-CORE-007).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Activity;

use EditorialOrbit\Support\Dates;
use EditorialOrbit\Support\Json;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Every service logs through log(). Action names come from hooks.md § Activity actions.
 *
 * The entry passes the `eorb_activity_entry` filter before it is written and fires
 * `eorb_activity_logged` after. A filter may drop an entry (return `false`) only for
 * non-transition noise: transition actions (see is_transition()) are always written.
 *
 * @phpstan-type LogArgs array{task_id?: int|null, campaign_id?: int|null, workflow_id?: int|null, before?: mixed, after?: mixed, meta?: array<string, mixed>|null, actor_id?: int, actor_label?: string|null, source?: string, source_event_id?: string|null}
 */
final class ActivityLogger {

	/**
	 * Where a change came from (`eorb_activity.source`, data-model.md §3.11).
	 *
	 * @var list<string>
	 */
	public const SOURCES = array( 'ui', 'rest', 'cli', 'cron', 'import', 'xmlrpc', 'hub', 'agent' );

	/**
	 * Action prefixes that are status or workflow transitions (EO-CORE-007, TC-CORE-007f).
	 *
	 * @var list<string>
	 */
	private const TRANSITION_PREFIXES = array( 'run.', 'step.', 'gate.' );

	/**
	 * Single actions that are status or workflow transitions.
	 *
	 * @var list<string>
	 */
	private const TRANSITION_ACTIONS = array(
		'task.status_changed',
		'task.submitted',
		'task.withdrawn',
		'approval.reset',
		'scheduled.reverted',
	);

	/**
	 * Keys a filter may not change: what happened, to what, and when.
	 *
	 * @var list<string>
	 */
	private const PROTECTED_KEYS = array( 'object_type', 'object_id', 'action', 'created_at' );

	/**
	 * Storage.
	 *
	 * @var ActivityRepository
	 */
	private ActivityRepository $repository;

	/**
	 * Build the logger.
	 *
	 * @param ActivityRepository $repository Storage.
	 */
	public function __construct( ActivityRepository $repository ) {
		$this->repository = $repository;
	}

	/**
	 * Write one entry.
	 *
	 * `task_id`, `campaign_id` and `workflow_id` default to the object ID when the object is a
	 * task, campaign or workflow. The actor defaults to the current user (0 = "System"); the
	 * source defaults to detect_source(). `before`, `after` and `meta` are stored as JSON; never
	 * pass secrets in them (security.md §2).
	 *
	 * @param string $action      Action, e.g. `team.created`.
	 * @param string $object_type Object type, e.g. `team`.
	 * @param int    $object_id   Object ID (0 when there is none, e.g. `db.migrated`).
	 * @param array  $args        Optional values.
	 * @phpstan-param LogArgs $args
	 * @return int The entry ID; the existing ID for a repeated `source_event_id`; 0 when skipped or not written.
	 */
	public function log( string $action, string $object_type, int $object_id, array $args = array() ): int {
		if ( 1 !== preg_match( '/^[a-z0-9_]+(\.[a-z0-9_]+)+$/', $action ) || strlen( $action ) > 64 ) {
			_doing_it_wrong( __METHOD__, esc_html( sprintf( 'Invalid activity action "%s".', $action ) ), '1.0.0' );
			return 0;
		}

		if ( 1 !== preg_match( '/^[a-z_]{1,20}$/', $object_type ) ) {
			_doing_it_wrong( __METHOD__, esc_html( sprintf( 'Invalid activity object type "%s".', $object_type ) ), '1.0.0' );
			return 0;
		}

		$entry = $this->build_entry( $action, $object_type, max( 0, $object_id ), $args );

		$filtered = self::filter_entry( $entry );

		if ( false === $filtered ) {
			if ( ! self::is_transition( $action ) ) {
				return 0;
			}
		} elseif ( is_array( $filtered ) ) {
			$entry = $this->merge_filtered( $entry, $filtered );
		}

		if ( null !== $entry['source_event_id'] ) {
			try {
				$existing = $this->repository->find_id_by_source_event( $entry['source_event_id'] );
			} catch ( Throwable $error ) {
				$existing = null;
			}
			if ( null !== $existing ) {
				return $existing;
			}
		}

		try {
			$id = $this->repository->insert(
				array(
					'object_type'     => $entry['object_type'],
					'object_id'       => $entry['object_id'],
					'task_id'         => $entry['task_id'],
					'campaign_id'     => $entry['campaign_id'],
					'workflow_id'     => $entry['workflow_id'],
					'action'          => $entry['action'],
					'actor_id'        => $entry['actor_id'],
					'actor_label'     => $entry['actor_label'],
					'source'          => $entry['source'],
					'before_value'    => self::encode( $entry['before'] ),
					'after_value'     => self::encode( $entry['after'] ),
					'meta'            => null === $entry['meta'] || array() === $entry['meta'] ? null : Json::encode( $entry['meta'] ),
					'source_event_id' => $entry['source_event_id'],
					'created_at'      => $entry['created_at'],
				)
			);
		} catch ( Throwable $error ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a lost audit entry must reach the server log.
			error_log( sprintf( 'EditorialOrbit: activity entry "%s" was not written: %s', $action, $error->getMessage() ) );
			return 0;
		}

		/**
		 * Fires after an activity entry is written.
		 *
		 * @param int                  $id    Entry ID.
		 * @param array<string, mixed> $entry The entry.
		 */
		do_action( 'eorb_activity_logged', $id, $entry );

		return $id;
	}

	/**
	 * Run the `eorb_activity_entry` filter.
	 *
	 * @param array<string, mixed> $entry The entry.
	 * @return mixed What the filter returned.
	 */
	private static function filter_entry( array $entry ) {
		/**
		 * Filters an activity entry before it is written.
		 *
		 * Return `false` to skip it; that is honoured only for non-transition noise.
		 *
		 * @param array<string, mixed> $entry The entry.
		 */
		return apply_filters( 'eorb_activity_entry', $entry );
	}

	/**
	 * Whether an action is a status or workflow transition, which filters can't drop.
	 *
	 * @param string $action Action name.
	 */
	public static function is_transition( string $action ): bool {
		if ( in_array( $action, self::TRANSITION_ACTIONS, true ) ) {
			return true;
		}

		foreach ( self::TRANSITION_PREFIXES as $prefix ) {
			if ( str_starts_with( $action, $prefix ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Where the current request comes from, in `eorb_activity.source` terms.
	 *
	 * WP-CLI → `cli`; cron → `cron`; XML-RPC → `xmlrpc`; REST signed in with an application
	 * password (outside tools) → `rest`; anything else, including the EditorialOrbit screens
	 * (cookie and nonce), → `ui`. Imports, connected sites and agents pass their source explicitly.
	 */
	public static function detect_source(): string {
		/**
		 * Filters the source before it is detected: Agent access returns `agent` while an
		 * ability runs (agents.md §6). Anything not in SOURCES is ignored.
		 *
		 * @param string|null $source Source, or null to detect it.
		 */
		$forced = apply_filters( 'eorb_detect_source', null );
		if ( is_string( $forced ) && in_array( $forced, self::SOURCES, true ) ) {
			return $forced;
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return 'cli';
		}

		if ( wp_doing_cron() ) {
			return 'cron';
		}

		if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
			return 'xmlrpc';
		}

		if ( defined( 'REST_REQUEST' ) && REST_REQUEST && null !== rest_get_authenticated_app_password() ) {
			return 'rest';
		}

		return 'ui';
	}

	/**
	 * Build the entry from the arguments.
	 *
	 * @param string $action      Action.
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @param array  $args        Optional values.
	 * @phpstan-param LogArgs $args
	 * @return array{object_type: string, object_id: int, task_id: int|null, campaign_id: int|null, workflow_id: int|null, action: string, actor_id: int, actor_label: string|null, source: string, before: mixed, after: mixed, meta: array<string, mixed>|null, source_event_id: string|null, created_at: string}
	 */
	private function build_entry( string $action, string $object_type, int $object_id, array $args ): array {
		$own = static fn( string $type ): ?int => $type === $object_type && $object_id > 0 ? $object_id : null;

		$source = isset( $args['source'] ) && in_array( $args['source'], self::SOURCES, true ) ? $args['source'] : self::detect_source();
		$label  = isset( $args['actor_label'] ) && '' !== $args['actor_label'] ? mb_substr( $args['actor_label'], 0, 191 ) : null;
		$event  = isset( $args['source_event_id'] ) && '' !== $args['source_event_id'] ? mb_substr( $args['source_event_id'], 0, 191 ) : null;

		return array(
			'object_type'     => $object_type,
			'object_id'       => $object_id,
			'task_id'         => self::positive_or_null( $args['task_id'] ?? null ) ?? $own( 'task' ),
			'campaign_id'     => self::positive_or_null( $args['campaign_id'] ?? null ) ?? $own( 'campaign' ),
			'workflow_id'     => self::positive_or_null( $args['workflow_id'] ?? null ) ?? $own( 'workflow' ),
			'action'          => $action,
			'actor_id'        => max( 0, $args['actor_id'] ?? get_current_user_id() ),
			'actor_label'     => $label,
			'source'          => $source,
			'before'          => $args['before'] ?? null,
			'after'           => $args['after'] ?? null,
			'meta'            => $args['meta'] ?? null,
			'source_event_id' => $event,
			'created_at'      => Dates::now_utc(),
		);
	}

	/**
	 * Take a filter's changes, keeping the protected keys and the value types.
	 *
	 * @param array<string, mixed> $entry    The entry built here.
	 * @param array<mixed>         $filtered What the filter returned.
	 * @return array{object_type: string, object_id: int, task_id: int|null, campaign_id: int|null, workflow_id: int|null, action: string, actor_id: int, actor_label: string|null, source: string, before: mixed, after: mixed, meta: array<string, mixed>|null, source_event_id: string|null, created_at: string}
	 */
	private function merge_filtered( array $entry, array $filtered ): array {
		$merged = array_merge( $entry, array_intersect_key( $filtered, $entry ) );
		foreach ( self::PROTECTED_KEYS as $key ) {
			$merged[ $key ] = $entry[ $key ];
		}

		$label = $merged['actor_label'];
		$event = $merged['source_event_id'];
		$meta  = $merged['meta'];

		return array(
			'object_type'     => (string) $merged['object_type'],
			'object_id'       => (int) $merged['object_id'],
			'task_id'         => self::positive_or_null( $merged['task_id'] ),
			'campaign_id'     => self::positive_or_null( $merged['campaign_id'] ),
			'workflow_id'     => self::positive_or_null( $merged['workflow_id'] ),
			'action'          => (string) $merged['action'],
			'actor_id'        => is_numeric( $merged['actor_id'] ) ? max( 0, (int) $merged['actor_id'] ) : (int) $entry['actor_id'],
			'actor_label'     => is_string( $label ) && '' !== $label ? mb_substr( $label, 0, 191 ) : null,
			'source'          => in_array( $merged['source'], self::SOURCES, true ) ? (string) $merged['source'] : (string) $entry['source'],
			'before'          => $merged['before'],
			'after'           => $merged['after'],
			'meta'            => is_array( $meta ) ? $meta : null,
			'source_event_id' => is_string( $event ) && '' !== $event ? mb_substr( $event, 0, 191 ) : null,
			'created_at'      => (string) $merged['created_at'],
		);
	}

	/**
	 * A positive integer, or null.
	 *
	 * @param mixed $value Value.
	 */
	private static function positive_or_null( $value ): ?int {
		return is_numeric( $value ) && (int) $value > 0 ? (int) $value : null;
	}

	/**
	 * JSON for a before/after value; null stays NULL.
	 *
	 * @param mixed $value Value.
	 */
	private static function encode( $value ): ?string {
		return null === $value ? null : Json::encode( $value );
	}
}
