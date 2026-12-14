<?php
/**
 * Campaign briefs in `eorb_briefs` (`campaign_id` set, data-model.md §3.9, EO-BRF-008).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\CampaignBrief;

use EditorialOrbit\Core\Database\DatabaseException;
use EditorialOrbit\Core\Database\Repository;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * The only SQL for campaign briefs. `campaign_id` is unique, so a campaign never has two rows
 * (TC-BRF-008h): a second insert fails and the service updates the row instead.
 *
 * @phpstan-type BriefData array{kind: string, template_key: string, sections: array<string, string|int>, links: list<array{url: string, label: string}>, document_attachment_id: int|null, document_html: string}
 */
class CampaignBriefRepository extends Repository {

	/**
	 * Briefs read in this request, by campaign ID (null = none).
	 *
	 * @var array<int, CampaignBrief|null>
	 */
	private array $by_campaign = array();

	/**
	 * The brief of a campaign.
	 *
	 * @param int $campaign_id Campaign.
	 */
	public function find_by_campaign( int $campaign_id ): ?CampaignBrief {
		if ( $campaign_id <= 0 ) {
			return null;
		}

		if ( ! array_key_exists( $campaign_id, $this->by_campaign ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- per-request cache above.
			$row = $this->db->get_row(
				$this->db->prepare( 'SELECT * FROM %i WHERE campaign_id = %d', $this->table( 'briefs' ), $campaign_id ),
				ARRAY_A
			);

			$this->by_campaign[ $campaign_id ] = is_array( $row ) ? CampaignBrief::from_row( $row ) : null;
		}

		return $this->by_campaign[ $campaign_id ];
	}

	/**
	 * Which of these campaigns have a brief.
	 *
	 * @param int[] $campaign_ids Campaigns.
	 * @return list<int>
	 */
	public function campaigns_with_brief( array $campaign_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $campaign_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $ids ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$sql          = "SELECT campaign_id FROM %i WHERE campaign_id IN ($placeholders)";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- placeholders built above.
		$found = $this->db->get_col( $this->db->prepare( $sql, array_merge( array( $this->table( 'briefs' ) ), $ids ) ) );

		return array_values( array_map( 'intval', $found ) );
	}

	/**
	 * Insert a campaign brief.
	 *
	 * @param int   $campaign_id Campaign.
	 * @param array $data        Contents.
	 * @param int   $user_id     Author.
	 * @phpstan-param BriefData $data
	 * @return bool Whether a row was added (false when the campaign already has one).
	 */
	public function insert( int $campaign_id, array $data, int $user_id ): bool {
		unset( $this->by_campaign[ $campaign_id ] );
		$now = $this->now();

		$suppress = $this->db->suppress_errors( true );
		try {
			$this->insert_row(
				'briefs',
				array(
					'campaign_id'            => $campaign_id,
					'kind'                   => $data['kind'],
					'document_attachment_id' => $data['document_attachment_id'],
					'document_html'          => $data['document_html'],
					'template_key'           => $data['template_key'],
					'sections'               => Json::encode( (object) $data['sections'] ),
					'links'                  => Json::encode( $data['links'] ),
					'section_meta'           => Json::encode( (object) array() ),
					'version'                => 1,
					'author_id'              => $user_id,
					'updated_by'             => $user_id,
					'created_at'             => $now,
					'updated_at'             => $now,
				),
				array( '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s' )
			);
		} catch ( DatabaseException $e ) {
			return false;
		} finally {
			$this->db->suppress_errors( $suppress );
		}

		return true;
	}

	/**
	 * Replace the contents and bump the version, only if the version is still the one read
	 * (two saves at once can't both win).
	 *
	 * @param CampaignBrief $brief   The brief as read.
	 * @param array         $data    New contents.
	 * @param int           $user_id Editor.
	 * @phpstan-param BriefData $data
	 * @return bool Whether the row changed.
	 */
	public function update( CampaignBrief $brief, array $data, int $user_id ): bool {
		unset( $this->by_campaign[ $brief->campaign_id ] );

		$attachment = null === $data['document_attachment_id'] ? 'NULL' : '%d';
		$args       = array(
			$this->table( 'briefs' ),
			$data['kind'],
			$data['template_key'],
			Json::encode( (object) $data['sections'] ),
			Json::encode( $data['links'] ),
		);
		if ( null !== $data['document_attachment_id'] ) {
			$args[] = $data['document_attachment_id'];
		}
		array_push( $args, $data['document_html'], $user_id, $this->now(), $brief->id, $brief->version );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- `$attachment` is NULL or a placeholder; single-row write.
		$result = $this->db->query( (string) $this->db->prepare( "UPDATE %i SET kind = %s, template_key = %s, sections = %s, links = %s, document_attachment_id = {$attachment}, document_html = %s, version = version + 1, updated_by = %d, updated_at = %s WHERE id = %d AND version = %d", $args ) );

		return is_int( $result ) && $result > 0;
	}

	/**
	 * Forget cached rows (after writes made elsewhere, and between tests).
	 */
	public function forget(): void {
		$this->by_campaign = array();
	}
}
