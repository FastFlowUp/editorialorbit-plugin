<?php
/**
 * Task links and watchers (importer-bundle.md §2.3: "task links and watchers").
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import\Importers;

use EditorialOrbit\Modules\Import\ImportContext;
use EditorialOrbit\Modules\Plan\Links\TaskLinkRepository;
use EditorialOrbit\Modules\Plan\Watchers\WatcherRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Runs once every task is in: `links[]` → `eorb_task_links` (EO-PLAN-037),
 * `watcher_user_source_ids[]` → `eorb_watchers` (`source = manual`, EO-PLAN-036).
 */
final class TaskLinksImporter extends LinkingImporter {

	/**
	 * Build it.
	 *
	 * @param TaskLinkRepository $links    Task links.
	 * @param WatcherRepository  $watchers Watchers.
	 */
	public function __construct( private TaskLinkRepository $links, private WatcherRepository $watchers ) {
	}

	/**
	 * {@inheritDoc}
	 */
	public function entity(): string {
		return 'tasks';
	}

	/**
	 * {@inheritDoc}
	 */
	public function report_key(): string {
		return 'task_links';
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param array<string, mixed> $record  Record.
	 * @param string               $file    Bundle file.
	 * @param ImportContext        $context Run.
	 */
	public function import( array $record, string $file, ImportContext $context ): void {
		$task = $context->local( 'tasks', (string) $record['source_id'] );
		if ( null === $task ) {
			return;
		}

		foreach ( (array) ( $record['links'] ?? array() ) as $link ) {
			$other = is_array( $link ) ? $context->local( 'tasks', self::str( $link['task_source_id'] ?? null ) ) : null;
			$type  = is_array( $link ) && TaskLinkRepository::RELATED === ( $link['type'] ?? null ) ? TaskLinkRepository::RELATED : TaskLinkRepository::DEPENDS_ON;
			if ( null === $other || $other === $task ) {
				continue;
			}
			if ( $this->links->exists( $task, $other, $type ) || ( TaskLinkRepository::RELATED === $type && $this->links->exists( $other, $task, $type ) ) ) {
				$context->report->count( 'task_links', 'skipped' );
				continue;
			}
			$this->links->insert( $task, $other, $type, $context->run_as() );
			$context->report->count( 'task_links', 'created' );
		}

		foreach ( (array) ( $record['watcher_user_source_ids'] ?? array() ) as $source_id ) {
			$user = $context->user( is_scalar( $source_id ) ? (string) $source_id : null );
			if ( null !== $user && null === $this->watchers->source( 'task', $task, $user ) ) {
				$this->watchers->set( 'task', $task, $user, WatcherRepository::SOURCE_MANUAL );
				$context->report->count( 'watchers', 'created' );
			}
		}
	}
}
