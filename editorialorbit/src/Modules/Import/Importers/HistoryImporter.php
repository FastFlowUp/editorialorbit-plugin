<?php
/**
 * Past events into the Activity log (importer-bundle.md §4.4, EO-IMP-009).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import\Importers;

use EditorialOrbit\Core\Activity\ActivityRepository;
use EditorialOrbit\Modules\Import\ImportContext;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go to the report and REST JSON; screens escape them where they show them.

/**
 * Each event becomes an `eorb_activity` row with its original time and actor (an unmatched
 * actor shows "Imported user: name"), `source = import` and `source_event_id =
 * "{platform}:{source_id}"`, so a re-run never writes it twice (EO-IMP-006). Written straight
 * to the repository: history never notifies anyone (IMP rule 7).
 */
final class HistoryImporter extends LinkingImporter {

	/**
	 * Bundle steps by source ID (names for the entries), read once.
	 *
	 * @var array<string, array{name: string, key: string, workflow: string}>|null
	 */
	private ?array $steps = null;

	/**
	 * Build it.
	 *
	 * @param ActivityRepository $activity Activity.
	 */
	public function __construct( private ActivityRepository $activity ) {
	}

	/**
	 * {@inheritDoc}
	 */
	public function entity(): string {
		return 'history';
	}

	/**
	 * {@inheritDoc}
	 */
	public function plans(): bool {
		return true;
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param array<string, mixed> $record  Record.
	 * @param ImportContext        $context Run.
	 */
	public function plan( array $record, ImportContext $context ): string {
		return null === $this->activity->find_id_by_source_event( self::event_id( $record, $context ) ) ? self::CREATE : self::SKIP;
	}

	/**
	 * The unique event ID.
	 *
	 * @param array<string, mixed> $record  Record.
	 * @param ImportContext        $context Run.
	 */
	public static function event_id( array $record, ImportContext $context ): string {
		return mb_substr( $context->platform() . ':' . (string) $record['source_id'], 0, 191 );
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param array<string, mixed> $record  Record.
	 * @param string               $file    Bundle file.
	 * @param ImportContext        $context Run.
	 */
	public function import( array $record, string $file, ImportContext $context ): void {
		$this->guard(
			$context,
			$record,
			$file,
			function () use ( $record, $context ): void {
				$event = self::event_id( $record, $context );
				if ( null !== $this->activity->find_id_by_source_event( $event ) ) {
					$context->report->count( 'history', 'skipped' );
					return;
				}

				$task_id = $context->local( 'tasks', self::str( $record['task_source_id'] ?? null ) );
				if ( null === $task_id ) {
					throw new ImportFailure( 'eorb_missing_task', __( 'Its task wasn\'t imported.', 'editorialorbit' ) );
				}

				$action = strtolower( (string) ( $record['action'] ?? '' ) );
				if ( 1 !== preg_match( '/^[a-z0-9_]+(\.[a-z0-9_]+)+$/', $action ) || strlen( $action ) > 64 ) {
					$action = 'task.imported_event';
				}

				$actor = $context->user( self::str( $record['actor_user_source_id'] ?? null ) );
				$step  = $this->step( self::str( $record['step_source_id'] ?? null ), $context );
				$to    = $this->step( self::str( $record['to_step_source_id'] ?? null ), $context );
				$after = array_filter(
					array(
						'step'     => $step['name'] ?? null,
						'step_key' => $step['key'] ?? null,
						'to_step'  => $to['name'] ?? null,
						'comment'  => is_string( $record['comment'] ?? null ) ? sanitize_textarea_field( $record['comment'] ) : null,
						'after'    => $record['after'] ?? null,
					),
					static fn( $value ): bool => null !== $value && '' !== $value
				);

				$this->activity->insert(
					array(
						'object_type'     => 'task',
						'object_id'       => $task_id,
						'task_id'         => $task_id,
						'workflow_id'     => null === $step ? null : $context->local( 'workflows', $step['workflow'] ),
						'action'          => $action,
						'actor_id'        => $actor ?? 0,
						'actor_label'     => null === $actor ? $context->user_label( self::str( $record['actor_user_source_id'] ?? null ), self::str( $record['actor_name'] ?? null ) ) : null,
						'source'          => 'import',
						'before_value'    => isset( $record['before'] ) ? Json::encode( $record['before'] ) : null,
						'after_value'     => array() === $after ? null : Json::encode( $after ),
						'meta'            => Json::encode( array( 'imported' => true ) ),
						'source_event_id' => $event,
						'created_at'      => self::utc( $record['occurred_at'] ?? null ) ?? gmdate( 'Y-m-d H:i:s' ),
					)
				);
				$context->report->count( 'history', 'created' );
			}
		);
	}

	/**
	 * A bundle step by source ID: `{name, key, workflow}`.
	 *
	 * @param string|null   $source_id Step source ID.
	 * @param ImportContext $context   Run.
	 * @return array{name: string, key: string, workflow: string}|null
	 */
	private function step( ?string $source_id, ImportContext $context ): ?array {
		if ( null === $this->steps ) {
			$this->steps = array();
			foreach ( $context->bundle->records( 'workflows' ) as $workflow ) {
				foreach ( (array) ( $workflow['steps'] ?? array() ) as $step ) {
					if ( is_array( $step ) && isset( $step['source_id'] ) ) {
						$this->steps[ (string) $step['source_id'] ] = array(
							'name'     => sanitize_text_field( (string) ( $step['name'] ?? '' ) ),
							'key'      => WorkflowsImporter::step_key( (string) $step['source_id'] ),
							'workflow' => (string) $workflow['source_id'],
						);
					}
				}
			}
		}

		return null === $source_id ? null : ( $this->steps[ $source_id ] ?? null );
	}
}
