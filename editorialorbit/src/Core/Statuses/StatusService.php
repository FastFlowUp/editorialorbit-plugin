<?php
/**
 * Status rules: save the list, delete a custom status with a replacement (EO-SET-002).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Statuses;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestError;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

/**
 * Every write validates first, so a refused request stores nothing. Saves log
 * `settings.saved` and fire `eorb_settings_saved` (`general`, `statuses`).
 *
 * @phpstan-import-type StatusRow from StatusRegistry
 * @phpstan-import-type Status from StatusRegistry
 */
final class StatusService {

	/**
	 * Status list.
	 *
	 * @var StatusRegistry
	 */
	private StatusRegistry $registry;

	/**
	 * Storage.
	 *
	 * @var StatusRepository
	 */
	private StatusRepository $repository;

	/**
	 * Moves tasks off a deleted status (resolved on use, so a later binding wins).
	 *
	 * @var \Closure(): TaskStatusMover
	 */
	private \Closure $mover;

	/**
	 * Activity log.
	 *
	 * @var ActivityLogger
	 */
	private ActivityLogger $activity;

	/**
	 * Build the service.
	 *
	 * @param StatusRegistry   $registry   Status list.
	 * @param StatusRepository $repository Storage.
	 * @param \Closure         $mover      Returns the mover.
	 * @param ActivityLogger   $activity   Activity log.
	 */
	public function __construct( StatusRegistry $registry, StatusRepository $repository, \Closure $mover, ActivityLogger $activity ) {
		$this->registry   = $registry;
		$this->repository = $repository;
		$this->mover      = $mover;
		$this->activity   = $activity;
	}

	/**
	 * Every status with its live task count (`GET /statuses`).
	 *
	 * @return list<array<string, mixed>>
	 */
	public function list_with_counts(): array {
		$counts = $this->repository->task_counts();

		return array_map(
			static fn( array $status ): array => array(
				'slug'        => $status['slug'],
				'label'       => $status['label'],
				'color'       => $status['color'],
				'builtin'     => $status['builtin'],
				'derived'     => $status['derived'],
				'post_status' => $status['post_status'],
				'position'    => $status['position'],
				'task_count'  => $counts[ $status['slug'] ] ?? 0,
			),
			$this->registry->all()
		);
	}

	/**
	 * Replace the list (`PUT /statuses`): add, rename, recolour and reorder. Built-ins must
	 * all be present; a custom status left out is removed only when no task uses it.
	 *
	 * @param mixed $input List of `{slug, label, color, position}`.
	 * @throws RestError `400 rest_invalid_param`, `400 eorb_replacement_required`.
	 */
	public function save( $input ): void {
		$rows   = $this->validate( $input );
		$before = $this->registry->stored();

		$kept    = array_column( $rows, 'slug' );
		$removed = array();
		foreach ( $before as $old ) {
			if ( ! $old['builtin'] && ! in_array( $old['slug'], $kept, true ) ) {
				$removed[] = $old['slug'];
			}
		}

		$in_use = array_values(
			array_filter( $removed, fn( string $slug ): bool => array() !== $this->repository->task_ids_with( $slug ) )
		);
		if ( array() !== $in_use ) {
			throw new RestError(
				'eorb_replacement_required',
				__( 'Tasks use a status you removed. Delete it on its own and choose where its tasks go.', 'editorialorbit' ),
				400,
				array( 'slugs' => $in_use )
			);
		}

		$this->repository->store( $rows );
		$this->registry->flush();
		$this->registry->register_post_statuses();

		$this->saved( $before, $rows );
	}

	/**
	 * Delete a custom status, moving its tasks to the replacement (`DELETE /statuses/{slug}`).
	 *
	 * @param string $slug        Status to delete.
	 * @param string $replacement Status its tasks move to ('' when none).
	 * @return array{deleted: string, moved: int}
	 * @throws RestError `404 eorb_not_found`, `409 eorb_status_builtin`, `400 eorb_replacement_required`, `400 rest_invalid_param`.
	 */
	public function delete( string $slug, string $replacement ): array {
		$stored = $this->registry->stored();
		$status = null;
		foreach ( $stored as $row ) {
			if ( $row['slug'] === $slug ) {
				$status = $row;
			}
		}

		if ( null === $status ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that status.', 'editorialorbit' ), 404 );
		}

		if ( $status['builtin'] ) {
			throw new RestError( 'eorb_status_builtin', __( 'Built-in statuses can be renamed and recoloured, but not deleted.', 'editorialorbit' ), 409 );
		}

		$task_ids = $this->repository->task_ids_with( $slug );
		if ( array() !== $task_ids ) {
			if ( '' === $replacement ) {
				throw new RestError(
					'eorb_replacement_required',
					__( 'Choose a status for the tasks that use this one.', 'editorialorbit' ),
					400,
					array( 'task_count' => count( $task_ids ) )
				);
			}

			if ( $replacement === $slug || ! $this->registry->is_selectable( $replacement ) || in_array( $replacement, StatusRegistry::GATED, true ) ) {
				throw new RestError(
					'rest_invalid_param',
					__( 'Invalid parameter(s): replacement', 'editorialorbit' ),
					400,
					array( 'params' => array( 'replacement' => __( 'Choose Draft, In review or another custom status.', 'editorialorbit' ) ) )
				);
			}
		}

		$rows = array_values( array_filter( $stored, static fn( array $row ): bool => $row['slug'] !== $slug ) );
		$this->repository->store( StatusRegistry::normalise( $rows ) );
		$this->registry->flush();

		$mover = ( $this->mover )();
		foreach ( $task_ids as $task_id ) {
			$mover->move_status( $task_id, $slug, $replacement, 'status_deleted' );
		}

		$this->saved( $stored, $this->registry->stored() );

		return array(
			'deleted' => $slug,
			'moved'   => count( $task_ids ),
		);
	}

	/**
	 * Check a PUT body and turn it into stored rows.
	 *
	 * @param mixed $input Raw `statuses`.
	 * @return list<array<string, mixed>>
	 * @phpstan-return list<StatusRow>
	 * @throws RestError `400 rest_invalid_param` with per-field messages.
	 */
	private function validate( $input ): array {
		if ( ! is_array( $input ) || array() === $input ) {
			throw self::invalid( array( 'statuses' => __( 'Send the full list of statuses.', 'editorialorbit' ) ) );
		}

		$errors = array();
		$seen   = array();
		$rows   = array();

		foreach ( array_values( $input ) as $index => $row ) {
			$field = 'statuses[' . $index . ']';
			if ( ! is_array( $row ) ) {
				$errors[ $field ] = __( 'Each status needs a slug, a name and a colour.', 'editorialorbit' );
				continue;
			}

			$slug    = isset( $row['slug'] ) && is_string( $row['slug'] ) ? $row['slug'] : '';
			$builtin = in_array( $slug, StatusRegistry::BUILTINS, true );

			if ( 1 !== preg_match( StatusRegistry::SLUG_PATTERN, $slug ) ) {
				$errors[ $field . '.slug' ] = __( 'Use 1 to 15 lower-case letters, numbers or hyphens.', 'editorialorbit' );
			} elseif ( isset( $seen[ $slug ] ) ) {
				$errors[ $field . '.slug' ] = __( 'Another status already uses this slug.', 'editorialorbit' );
			} elseif ( ! $builtin && in_array( $slug, StatusRegistry::RESERVED, true ) ) {
				$errors[ $field . '.slug' ] = __( 'This slug is reserved by WordPress or EditorialOrbit.', 'editorialorbit' );
			}
			$seen[ $slug ] = true;

			$label = isset( $row['label'] ) && is_string( $row['label'] ) ? trim( sanitize_text_field( $row['label'] ) ) : '';
			if ( '' === $label || mb_strlen( $label ) > StatusRegistry::LABEL_MAX ) {
				$errors[ $field . '.label' ] = __( 'Use a name of 1 to 40 characters.', 'editorialorbit' );
			}

			$color = isset( $row['color'] ) && is_string( $row['color'] ) ? $row['color'] : '';
			if ( 1 !== preg_match( StatusRegistry::COLOR_PATTERN, $color ) ) {
				$errors[ $field . '.color' ] = __( 'Use a colour like #2F80D0.', 'editorialorbit' );
			}

			$rows[] = array(
				'slug'     => $slug,
				'label'    => $label,
				'color'    => $color,
				'builtin'  => $builtin,
				'position' => isset( $row['position'] ) && is_numeric( $row['position'] ) ? (int) $row['position'] : $index,
			);
		}

		foreach ( StatusRegistry::BUILTINS as $builtin ) {
			if ( ! isset( $seen[ $builtin ] ) ) {
				$errors['statuses'] = __( 'Built-in statuses can\'t be removed.', 'editorialorbit' );
			}
		}

		if ( array() !== $errors ) {
			throw self::invalid( $errors );
		}

		// Stable order: position, then the order sent.
		$order = array_keys( $rows );
		array_multisort( array_column( $rows, 'position' ), SORT_ASC, $order, SORT_ASC, $rows );
		foreach ( $rows as $position => $row ) {
			$rows[ $position ]['position'] = $position;
		}

		return array_values( $rows );
	}

	/**
	 * Log the save and announce it.
	 *
	 * @param array<int, array<string, mixed>> $before Rows before.
	 * @param array<int, array<string, mixed>> $after  Rows after.
	 */
	private function saved( array $before, array $after ): void {
		$this->activity->log(
			'settings.saved',
			'settings',
			0,
			array(
				'before' => array( 'statuses' => $before ),
				'after'  => array( 'statuses' => $after ),
				'meta'   => array(
					'tab'  => 'general',
					'keys' => array( 'statuses' ),
				),
			)
		);

		/** This action is documented in hooks.md §1.5. */
		do_action( 'eorb_settings_saved', 'general', array( 'statuses' ), get_current_user_id() );
	}

	/**
	 * A `400 rest_invalid_param` error.
	 *
	 * @param array<string, string> $params Field => message.
	 */
	private static function invalid( array $params ): RestError {
		return new RestError(
			'rest_invalid_param',
			/* translators: %s: comma-separated field names. */
			sprintf( __( 'Invalid parameter(s): %s', 'editorialorbit' ), implode( ', ', array_keys( $params ) ) ),
			400,
			array( 'params' => $params )
		);
	}
}
