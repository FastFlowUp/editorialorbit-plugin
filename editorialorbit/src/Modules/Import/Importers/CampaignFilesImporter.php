<?php
/**
 * Files attached to campaigns (EO-PLAN-028, importer-bundle.md §4.1).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import\Importers;

use EditorialOrbit\Modules\Import\ImportContext;
use EditorialOrbit\Modules\Plan\Attachments\AttachmentRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Runs after assets: each campaign's `attachment_asset_source_ids` become `eorb_attachments`
 * rows (`object_type = campaign`, kind `library`).
 */
final class CampaignFilesImporter extends LinkingImporter {

	/**
	 * Build it.
	 *
	 * @param AttachmentRepository $attachments Attachments.
	 */
	public function __construct( private AttachmentRepository $attachments ) {
	}

	/**
	 * {@inheritDoc}
	 */
	public function entity(): string {
		return 'campaigns';
	}

	/**
	 * {@inheritDoc}
	 */
	public function report_key(): string {
		return 'campaign_files';
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param array<string, mixed> $record  Record.
	 * @param string               $file    Bundle file.
	 * @param ImportContext        $context Run.
	 */
	public function import( array $record, string $file, ImportContext $context ): void {
		$campaign = $context->local( 'campaigns', (string) $record['source_id'] );
		if ( null === $campaign ) {
			return;
		}
		foreach ( (array) ( $record['attachment_asset_source_ids'] ?? array() ) as $asset ) {
			$attachment = $context->local( 'assets', is_scalar( $asset ) ? (string) $asset : null );
			if ( null === $attachment ) {
				continue;
			}
			$added = $this->attachments->add( 'campaign', $campaign, $attachment, AttachmentRepository::KIND_LIBRARY, $context->run_as() );
			$context->report->count( $this->report_key(), $added['created'] ? 'created' : 'skipped' );
		}
	}
}
