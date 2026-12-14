<?php
/**
 * Briefs (`eorb_briefs`, data-model.md §3.9).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Briefs;

use EditorialOrbit\Core\Database\DatabaseException;
use EditorialOrbit\Core\Database\Repository;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * The only SQL for briefs. Task briefs are found by `task_id` (unique); rows are kept in a
 * per-request cache because the capability map and the task shape read them repeatedly.
 */
class BriefRepository extends Repository {

	/**
	 * Briefs read in this request, by task ID (null = the task has none).
	 *
	 * @var array<int, Brief|null>
	 */
	private array $by_task = array();

	/**
	 * The brief of a task.
	 *
	 * @param int $task_id Task ID.
	 */
	public function find_by_task( int $task_id ): ?Brief {
		if ( $task_id <= 0 ) {
			return null;
		}

		if ( ! array_key_exists( $task_id, $this->by_task ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- per-request cache above.
			$row = $this->db->get_row(
				$this->db->prepare( 'SELECT * FROM %i WHERE task_id = %d', $this->table( 'briefs' ), $task_id ),
				ARRAY_A
			);

			$this->by_task[ $task_id ] = is_array( $row ) ? Brief::from_row( $row ) : null;
		}

		return $this->by_task[ $task_id ];
	}

	/**
	 * One brief by ID.
	 *
	 * @param int $id Brief ID.
	 */
	public function find( int $id ): ?Brief {
		if ( $id <= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single-row read.
		$row = $this->db->get_row(
			$this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table( 'briefs' ), $id ),
			ARRAY_A
		);

		return is_array( $row ) ? Brief::from_row( $row ) : null;
	}

	/**
	 * Insert a task brief and return its ID.
	 *
	 * @param int                                     $task_id      Task ID.
	 * @param string                                  $template_key Template key.
	 * @param array<string, string|int>               $sections     Section values.
	 * @param list<array{url: string, label: string}> $links        Reference links.
	 * @param array<string, array<string, mixed>>     $section_meta AI markers.
	 * @param int                                     $user_id      Author.
	 * @throws DatabaseException When the insert fails (e.g. the task already has a brief).
	 */
	public function insert_for_task( int $task_id, string $template_key, array $sections, array $links, array $section_meta, int $user_id ): int {
		$now = $this->now();
		unset( $this->by_task[ $task_id ] );

		$suppress = $this->db->suppress_errors( true );
		try {
			return $this->insert_row(
				'briefs',
				array(
					'task_id'      => $task_id,
					'kind'         => 'structured',
					'template_key' => $template_key,
					'sections'     => Json::encode( (object) $sections ),
					'links'        => Json::encode( $links ),
					'section_meta' => Json::encode( (object) $section_meta ),
					'version'      => 1,
					'author_id'    => $user_id,
					'updated_by'   => $user_id,
					'created_at'   => $now,
					'updated_at'   => $now,
				),
				array( '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s' )
			);
		} finally {
			$this->db->suppress_errors( $suppress );
		}
	}

	/**
	 * Save new contents and bump the version, only if the version is still `$version`
	 * (two saves at once can't both win).
	 *
	 * @param Brief                                   $brief        The brief as read.
	 * @param array<string, string|int>               $sections     Section values.
	 * @param list<array{url: string, label: string}> $links        Reference links.
	 * @param array<string, array<string, mixed>>     $section_meta AI markers.
	 * @param int                                     $user_id      Editor.
	 * @return bool Whether the row was updated.
	 */
	public function update_contents( Brief $brief, array $sections, array $links, array $section_meta, int $user_id ): bool {
		if ( null !== $brief->task_id ) {
			unset( $this->by_task[ $brief->task_id ] );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single-row write.
		$result = $this->db->query(
			(string) $this->db->prepare(
				'UPDATE %i SET sections = %s, links = %s, section_meta = %s, version = version + 1, updated_by = %d, updated_at = %s WHERE id = %d AND version = %d',
				$this->table( 'briefs' ),
				Json::encode( (object) $sections ),
				Json::encode( $links ),
				Json::encode( (object) $section_meta ),
				$user_id,
				$this->now(),
				$brief->id,
				$brief->version
			)
		);

		return is_int( $result ) && $result > 0;
	}

	/**
	 * Delete a brief.
	 *
	 * @param Brief $brief The brief.
	 */
	public function delete( Brief $brief ): void {
		if ( null !== $brief->task_id ) {
			unset( $this->by_task[ $brief->task_id ] );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single-row write.
		$this->db->delete( $this->table( 'briefs' ), array( 'id' => $brief->id ), array( '%d' ) );
	}

	/**
	 * The brief version recorded when drafting started (`eorb_tasks.brief_version_at_draft`,
	 * EO-BRF-004), or null when drafting hasn't started.
	 *
	 * @param int $task_id Task ID.
	 */
	public function version_at_draft( int $task_id ): ?int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single-value read.
		$value = $this->db->get_var(
			$this->db->prepare( 'SELECT brief_version_at_draft FROM %i WHERE id = %d', $this->table( 'tasks' ), $task_id )
		);

		return is_numeric( $value ) ? (int) $value : null;
	}

	/**
	 * Record the brief version drafting started from, only if drafting hasn't started yet
	 * (two clicks at once can't both start it, EO-BRF-004).
	 *
	 * @param int $task_id Task ID.
	 * @param int $version Brief version.
	 * @return bool Whether this call recorded it.
	 */
	public function start_drafting( int $task_id, int $version ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single-row conditional write.
		$result = $this->db->query(
			(string) $this->db->prepare(
				'UPDATE %i SET brief_version_at_draft = %d, updated_at = %s WHERE id = %d AND brief_version_at_draft IS NULL',
				$this->table( 'tasks' ),
				$version,
				$this->now(),
				$task_id
			)
		);

		return is_int( $result ) && $result > 0;
	}

	/**
	 * Forget cached rows (after writes made elsewhere, and between tests).
	 */
	public function forget(): void {
		$this->by_task = array();
	}
}
