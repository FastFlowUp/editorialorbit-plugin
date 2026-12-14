<?php
/**
 * Workflows as templates (importer-bundle.md §4.3, R8, EO-IMP-009).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import\Importers;

use EditorialOrbit\Modules\Import\IdMap;
use EditorialOrbit\Modules\Import\ImportContext;
use EditorialOrbit\Modules\Workflows\Templates\DefaultWorkflowInstaller;
use EditorialOrbit\Modules\Workflows\Templates\StepActions;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go to the report and REST JSON; screens escape them where they show them.

/**
 * Each bundle workflow becomes `eorb_workflows` + version 1 + one `eorb_steps` row per CMP
 * substep, in order. Assignees: a CMP person → the matched user, a CMP team → the imported
 * team, a role → the role, the author → the author. Steps are mapped as entity `steps` (by
 * `step_key`, which is derived from the step's source ID) so tasks can start at their step.
 * A changed workflow gets a new version; tasks already running keep theirs.
 */
final class WorkflowsImporter extends AbstractImporter {

	/**
	 * Build it.
	 *
	 * @param WorkflowRepository $workflows Workflows.
	 */
	public function __construct( private WorkflowRepository $workflows ) {
	}

	/**
	 * {@inheritDoc}
	 */
	public function entity(): string {
		return 'workflows';
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param int $local_id Local ID.
	 */
	protected function exists( int $local_id ): bool {
		$workflow = $this->workflows->find( $local_id );

		return null !== $workflow && null !== $workflow->current_version_id;
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param int $local_id Local ID.
	 */
	protected function fingerprint( int $local_id ): ?array {
		$workflow = $this->workflows->find( $local_id );
		if ( null === $workflow || null === $workflow->current_version_id ) {
			return null;
		}

		return array(
			'name'    => $workflow->name,
			'version' => $workflow->current_version,
		);
	}

	/**
	 * The step key of a source step (≤ 64 characters, unique per source step).
	 *
	 * @param string $source_id Step source ID.
	 */
	public static function step_key( string $source_id ): string {
		$key = (string) preg_replace( '/[^a-z0-9_-]+/', '-', strtolower( $source_id ) );
		$key = trim( $key, '-' );
		if ( '' === $key || strlen( $key ) > 52 ) {
			$key = substr( $key, 0, 40 ) . '-' . substr( md5( $source_id ), 0, 10 );
		}

		return 'imp-' . $key;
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
				$decision = $this->decide( $record, $context );
				$action   = $decision['action'];
				$id       = $decision['local_id'];

				$name  = $this->fit( $context, sanitize_text_field( (string) $record['name'] ), 100, __( 'Names of sets of steps', 'editorialorbit' ) );
				$steps = $this->steps( $record, $context );

				if ( self::CREATE === $action ) {
					$id = $this->workflows->insert_workflow( $name, false, false, $context->run_as() );
					$this->workflows->add_version( $id, $name, sanitize_textarea_field( (string) ( $record['description'] ?? '' ) ), $this->settings( $record ), $steps, $context->run_as() );
				} elseif ( self::UPDATE === $action && null !== $id ) {
					$this->workflows->add_version( $id, $name, sanitize_textarea_field( (string) ( $record['description'] ?? '' ) ), $this->settings( $record ), $steps, $context->run_as() );
				} elseif ( self::CONFLICT === $action && null !== $id ) {
					$this->conflicted( $context, $record, $id );
				}

				if ( null === $id ) {
					throw new ImportFailure( 'eorb_import_failed', __( 'The set of steps could not be saved.', 'editorialorbit' ) );
				}

				if ( self::CREATE === $action || self::UPDATE === $action ) {
					$this->flags( $record, $id );
					$this->remember( $context, $record, 'workflow', $id, $decision['source_hash'] );
				}
				$this->map_steps( $record, $id, $context );
				$this->notes( $record, $context );
				$this->counted( $context, $action );
			}
		);
	}

	/**
	 * Step definitions for WorkflowRepository::add_version().
	 *
	 * @param array<string, mixed> $record  Workflow record.
	 * @param ImportContext        $context Run.
	 * @return list<array<string, mixed>>
	 */
	private function steps( array $record, ImportContext $context ): array {
		$source = array_values( array_filter( (array) ( $record['steps'] ?? array() ), 'is_array' ) );
		usort( $source, static fn( array $a, array $b ): int => (int) ( $a['position'] ?? 0 ) <=> (int) ( $b['position'] ?? 0 ) );

		$skip_default = ! empty( $record['settings']['require_skip_comment_default'] );
		$steps        = array();
		foreach ( $source as $step ) {
			$approval = ! empty( $step['is_approval'] ) || in_array( 'approve', (array) ( $step['actions'] ?? array() ), true );
			$actions  = array();
			foreach ( (array) ( $step['actions'] ?? array() ) as $key ) {
				if ( is_string( $key ) && StepActions::is_key( $key ) ) {
					$actions[] = $key;
				} elseif ( is_string( $key ) ) {
					/* translators: %s: CMP step action name. */
					$context->report->notice( sprintf( __( 'The CMP step action "%s" has no match in EditorialOrbit and was left out.', 'editorialorbit' ), $key ) );
				}
			}
			$required = is_array( $step['required_fields'] ?? null ) ? $step['required_fields'] : array();

			$steps[] = array(
				'step_key'             => self::step_key( (string) $step['source_id'] ),
				'name'                 => mb_substr( sanitize_text_field( (string) $step['name'] ), 0, 100 ),
				'description'          => sanitize_textarea_field( (string) ( $step['description'] ?? '' ) ),
				'assignees'            => $this->assignees( (array) ( $step['assignees'] ?? array() ), $approval, (string) $record['name'], $context ),
				'assignee_locked'      => ! empty( $step['assignee_locked'] ),
				'actions'              => array_values( array_unique( $actions ) ),
				'required_fields'      => array(
					'labels' => array_values( array_map( array( LabelsImporter::class, 'slug' ), array_filter( (array) ( $required['labels'] ?? array() ), 'is_string' ) ) ),
					'fields' => array_values( array_map( array( FieldsImporter::class, 'key' ), array_filter( (array) ( $required['fields'] ?? array() ), 'is_string' ) ) ),
				),
				'is_approval'          => $approval,
				'due_offset_days'      => isset( $step['due_offset_days'] ) && is_int( $step['due_offset_days'] ) ? $step['due_offset_days'] : null,
				'require_skip_comment' => array_key_exists( 'require_skip_comment', $step ) ? ! empty( $step['require_skip_comment'] ) : $skip_default,
			);
		}

		return $steps;
	}

	/**
	 * Map step assignees; unmatched people fall back to the author (or approvers on an
	 * approval step) and are reported.
	 *
	 * @param array<int, mixed> $assignees Bundle assignees.
	 * @param bool              $approval  Approval step.
	 * @param string            $workflow  Workflow name (for notices).
	 * @param ImportContext     $context   Run.
	 * @return list<array<string, mixed>>
	 */
	private function assignees( array $assignees, bool $approval, string $workflow, ImportContext $context ): array {
		$out = array();
		foreach ( $assignees as $assignee ) {
			if ( ! is_array( $assignee ) ) {
				continue;
			}
			switch ( $assignee['type'] ?? '' ) {
				case 'user':
					$user = $context->user( self::str( $assignee['user_source_id'] ?? null ) );
					if ( null !== $user ) {
						$out[] = array(
							'type'  => 'user',
							'value' => $user,
						);
					} else {
						/* translators: %s: name of the set of steps. */
						$context->report->notice( sprintf( __( 'A step of "%s" was assigned to someone without a WordPress account; it goes to the author instead.', 'editorialorbit' ), $workflow ) );
					}
					break;
				case 'team':
					$team = $context->local( 'teams', self::str( $assignee['team_source_id'] ?? null ) );
					if ( null !== $team ) {
						$out[] = array(
							'type'  => 'team',
							'value' => $team,
						);
					}
					break;
				case 'role':
					$role = sanitize_key( (string) ( $assignee['role'] ?? '' ) );
					if ( '' !== $role && null !== get_role( $role ) ) {
						$out[] = array(
							'type'  => 'role',
							'value' => $role,
						);
					}
					break;
				case 'author':
					$out[] = array( 'type' => 'author' );
					break;
			}
		}

		if ( array() === $out ) {
			$out[] = $approval ? array(
				'type'  => 'role',
				'value' => 'eorb_approver',
			) : array( 'type' => 'author' );
		}

		return $out;
	}

	/**
	 * Version settings: the built-in defaults plus what the bundle says.
	 *
	 * @param array<string, mixed> $record Record.
	 * @return array<string, mixed>
	 */
	private function settings( array $record ): array {
		$settings = DefaultWorkflowInstaller::default_settings();
		$source   = is_array( $record['settings'] ?? null ) ? $record['settings'] : array();

		$settings['require_skip_comment_default'] = ! empty( $source['require_skip_comment_default'] );
		$settings['imported_post_types']          = array_values( array_filter( (array) ( $source['post_types'] ?? array() ), 'is_string' ) );

		return $settings;
	}

	/**
	 * Active and default flags (only one default is kept).
	 *
	 * @param array<string, mixed> $record Record.
	 * @param int                  $id     Workflow.
	 */
	private function flags( array $record, int $id ): void {
		if ( array_key_exists( 'is_active', $record ) && empty( $record['is_active'] ) ) {
			$this->workflows->update_flags( $id, array( 'is_active' => false ) );
		}
		if ( ! empty( $record['is_default'] ) ) {
			$this->workflows->make_default( $id );
		}
	}

	/**
	 * Map each source step to its row in the current version.
	 *
	 * @param array<string, mixed> $record      Record.
	 * @param int                  $workflow_id Workflow.
	 * @param ImportContext        $context     Run.
	 */
	private function map_steps( array $record, int $workflow_id, ImportContext $context ): void {
		$workflow = $this->workflows->find( $workflow_id );
		if ( null === $workflow || null === $workflow->current_version_id ) {
			return;
		}
		$by_key = array();
		foreach ( $this->workflows->steps( $workflow->current_version_id ) as $step ) {
			$by_key[ $step->step_key ] = $step->id;
		}
		foreach ( (array) ( $record['steps'] ?? array() ) as $step ) {
			if ( ! is_array( $step ) ) {
				continue;
			}
			$key = self::step_key( (string) $step['source_id'] );
			if ( isset( $by_key[ $key ] ) ) {
				$row = $context->map->find( $context->platform(), 'steps', (string) $step['source_id'] );
				if ( null === $row || $row['local_id'] !== $by_key[ $key ] ) {
					$context->map->put( $context->platform(), 'steps', (string) $step['source_id'], 'step', $by_key[ $key ], IdMap::hash( $step ), null, $context->run->id );
				}
			}
		}
	}

	/**
	 * Report notes: no approval step, post types used in CMP.
	 *
	 * @param array<string, mixed> $record  Record.
	 * @param ImportContext        $context Run.
	 */
	private function notes( array $record, ImportContext $context ): void {
		$approval = false;
		foreach ( (array) ( $record['steps'] ?? array() ) as $step ) {
			if ( is_array( $step ) && ( ! empty( $step['is_approval'] ) || in_array( 'approve', (array) ( $step['actions'] ?? array() ), true ) ) ) {
				$approval = true;
			}
		}
		if ( ! $approval ) {
			/* translators: %s: name of the set of steps. */
			$context->report->notice( sprintf( __( '"%s" has no approval step. Add one before using it for content that needs approval.', 'editorialorbit' ), (string) $record['name'] ) );
		}

		$types = array_values( array_filter( (array) ( $record['settings']['post_types'] ?? array() ), 'is_string' ) );
		if ( array() !== $types ) {
			/* translators: 1: name of the set of steps, 2: comma-separated content types. */
			$context->report->notice( sprintf( __( 'In CMP, "%1$s" was used for %2$s. Choose it for those content types in Settings › Steps if you want the same here.', 'editorialorbit' ), (string) $record['name'], implode( ', ', $types ) ) );
		}
	}
}
