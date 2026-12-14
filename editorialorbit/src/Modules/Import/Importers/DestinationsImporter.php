<?php
/**
 * Publishing destinations (importer-bundle.md §4.2 `distributions`, EO-IMP-010, M2-T23).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import\Importers;

use EditorialOrbit\Modules\Import\ImportContext;
use EditorialOrbit\Modules\Sites\Site;
use EditorialOrbit\Modules\Sites\SiteRepository;
use EditorialOrbit\Modules\Sites\Targets\PublishTarget;
use EditorialOrbit\Modules\Sites\Targets\PublishTargetRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Runs after tasks. With the Sites module on, each `destinations[]` entry whose site URL
 * matches this site or a paired site becomes an `eorb_publish_targets` row (remote post ID,
 * permalink, status, published date, `seo_overrides`) linked to that site, **without pushing**;
 * a re-run updates the same row (unique task + site). Unmatched sites are reported "Pair <url>
 * and re-run". With Sites off, the master destination is covered by the task's own post and
 * SEO (TasksImporter) and every other site is reported.
 */
final class DestinationsImporter extends LinkingImporter {

	/**
	 * Bundle status → target status.
	 */
	private const STATUSES = array(
		'published'   => PublishTarget::LIVE,
		'scheduled'   => PublishTarget::SCHEDULED,
		'draft'       => PublishTarget::DRAFT,
		'unpublished' => PublishTarget::REMOVED,
		'failed'      => PublishTarget::FAILED,
	);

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
		return 'publish_targets';
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param array<string, mixed> $record  Record.
	 * @param string               $file    Bundle file.
	 * @param ImportContext        $context Run.
	 */
	public function import( array $record, string $file, ImportContext $context ): void {
		$destinations = array_values( array_filter( (array) ( $record['destinations'] ?? array() ), 'is_array' ) );
		if ( array() === $destinations ) {
			return;
		}
		$task_id = $context->local( 'tasks', (string) $record['source_id'] );
		if ( null === $task_id ) {
			return;
		}

		$sites = $context->has( SiteRepository::class ) && $context->has( PublishTargetRepository::class ) ? $context->get( SiteRepository::class ) : null;

		foreach ( $destinations as $destination ) {
			$url = (string) ( $destination['site_url'] ?? '' );
			if ( null === $sites ) {
				if ( ! TasksImporter::is_this_site( $url ) ) {
					/* translators: %s: site address. */
					$context->report->unmatched_site( $url, (string) $record['source_id'], sprintf( __( 'Pair %s and re-run', 'editorialorbit' ), $url ) );
				}
				continue;
			}

			$site = TasksImporter::is_this_site( $url ) ? ( $sites->local() ?? $sites->ensure_local() ) : $sites->find_by_url( $url );
			if ( ! $site instanceof Site || ( ! $site->is_local && ! $site->is_connected() ) ) {
				/* translators: %s: site address. */
				$context->report->unmatched_site( $url, (string) $record['source_id'], sprintf( __( 'Pair %s and re-run', 'editorialorbit' ), $url ) );
				continue;
			}

			$this->guard(
				$context,
				$record,
				$file,
				function () use ( $context, $task_id, $site, $destination ): void {
					$this->target( $context, $task_id, $site, $destination );
				}
			);
		}
	}

	/**
	 * Create or update the target row.
	 *
	 * @param ImportContext        $context     Run.
	 * @param int                  $task_id     Task.
	 * @param Site                 $site        Site.
	 * @param array<string, mixed> $destination Bundle destination.
	 */
	private function target( ImportContext $context, int $task_id, Site $site, array $destination ): void {
		$targets = $context->get( PublishTargetRepository::class );
		$seo     = is_array( $destination['seo'] ?? null ) ? array_filter( TasksImporter::clean_seo( $destination['seo'] ) ) : array();
		$remote  = is_numeric( $destination['remote_post_id'] ?? null ) ? (int) $destination['remote_post_id'] : null;
		$link    = esc_url_raw( (string) ( $destination['permalink'] ?? '' ) );
		$data    = array(
			'task_id'       => $task_id,
			'target_type'   => 'site',
			'site_id'       => $site->id,
			'seo_overrides' => $seo,
			'status'        => self::STATUSES[ (string) ( $destination['status'] ?? 'draft' ) ] ?? PublishTarget::DRAFT,
			'remote_id'     => $site->is_local ? null : $remote,
			'remote_url'    => '' === $link ? null : $link,
			'permalink'     => '' === $link ? null : $link,
			'published_at'  => self::utc( $destination['published_at'] ?? null ),
		);
		$slug    = self::str( $destination['slug'] ?? null );
		if ( null !== $slug ) {
			$data['overrides'] = array( 'slug' => sanitize_title( $slug ) );
		}

		$existing = $targets->find_for_site( $task_id, $site->id );
		if ( null === $existing ) {
			$targets->create( $data );
			$context->report->count( 'publish_targets', 'created' );
			return;
		}
		$targets->update( $existing->id, $data );
		$context->report->count( 'publish_targets', 'updated' );
	}
}
