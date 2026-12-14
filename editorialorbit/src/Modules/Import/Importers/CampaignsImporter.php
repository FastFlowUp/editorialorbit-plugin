<?php
/**
 * Campaigns (importer-bundle.md §4.1, M2-T11).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import\Importers;

use EditorialOrbit\Modules\Import\ImportContext;
use EditorialOrbit\Modules\Plan\Campaigns\Campaign;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignHealth;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;
use EditorialOrbit\Support\Dates;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go to the report and REST JSON; screens escape them where they show them.

/**
 * Parents come first. A campaign deeper than five levels is placed at level five and reported.
 * Deleted CMP campaigns are imported as deleted (their tasks still resolve). Labels go to
 * `eorb_object_terms`, fields to `eorb_field_values` (`object_type = campaign`), health is
 * kept as a manual health (EO-PLAN-027). Files are linked once assets are in (CampaignFiles).
 */
final class CampaignsImporter extends AbstractImporter {

	/**
	 * Build it.
	 *
	 * @param CampaignRepository $campaigns Campaigns.
	 */
	public function __construct( private CampaignRepository $campaigns ) {
	}

	/**
	 * {@inheritDoc}
	 */
	public function entity(): string {
		return 'campaigns';
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param ImportContext $context Run.
	 */
	public function items( ImportContext $context ): array {
		$items = $context->bundle->items( 'campaigns' );
		$by_id = array();
		foreach ( $items as $item ) {
			$by_id[ (string) $item['record']['source_id'] ] = $item['record'];
		}
		$keyed = array();
		foreach ( $items as $index => $item ) {
			$keyed[] = array( self::depth( $item['record'], $by_id ), $index, $item );
		}
		usort( $keyed, static fn( array $a, array $b ): int => array( $a[0], $a[1] ) <=> array( $b[0], $b[1] ) );

		return array_map( static fn( array $row ): array => $row[2], $keyed );
	}

	/**
	 * Depth of a campaign inside the bundle.
	 *
	 * @param array<string, mixed>                $record Record.
	 * @param array<string, array<string, mixed>> $by_id  Records by source ID.
	 */
	private static function depth( array $record, array $by_id ): int {
		$depth  = 0;
		$parent = $record['parent_source_id'] ?? null;
		while ( is_string( $parent ) && isset( $by_id[ $parent ] ) && $depth < 100 ) {
			++$depth;
			$parent = $by_id[ $parent ]['parent_source_id'] ?? null;
		}

		return $depth;
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param int $local_id Local ID.
	 */
	protected function exists( int $local_id ): bool {
		return null !== $this->campaigns->get( $local_id, true );
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param int $local_id Local ID.
	 */
	protected function fingerprint( int $local_id ): ?array {
		$this->campaigns->forget();
		$campaign = $this->campaigns->get( $local_id, true );

		return null === $campaign ? null : array(
			'title'       => $campaign->title,
			'description' => $campaign->description,
			'color'       => $campaign->color,
			'start_date'  => $campaign->start_date,
			'end_date'    => $campaign->end_date,
			'owner_id'    => $campaign->owner_id,
		);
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

				if ( self::CONFLICT === $action && null !== $id ) {
					$this->conflicted( $context, $record, $id );
				} elseif ( self::CREATE === $action ) {
					$id = $this->campaigns->insert( $this->columns( $record, $context ), $this->parent( $record, $context ) );
				} elseif ( self::UPDATE === $action && null !== $id ) {
					$this->campaigns->update( $id, $this->columns( $record, $context ) );
				}

				if ( null === $id ) {
					throw new ImportFailure( 'eorb_import_failed', __( 'The campaign could not be saved.', 'editorialorbit' ) );
				}

				if ( self::CREATE === $action || self::UPDATE === $action ) {
					if ( ! empty( $record['deleted'] ) ) {
						$this->campaigns->update( $id, array( 'deleted_at' => Dates::now_utc() ) );
					}
					LabelWriter::write( is_array( $record['labels'] ?? null ) ? $record['labels'] : array(), 'campaign', $id, null, $context );
					FieldsImporter::write( is_array( $record['fields'] ?? null ) ? $record['fields'] : array(), 'campaign', $id, '', null, $context );
					$this->campaigns->forget();
					$this->remember( $context, $record, 'campaign', $id, $decision['source_hash'] );
				}
				$this->counted( $context, $action );
			}
		);
	}

	/**
	 * Columns of a campaign.
	 *
	 * @param array<string, mixed> $record  Record.
	 * @param ImportContext        $context Run.
	 * @return array<string, string|int|null>
	 */
	private function columns( array $record, ImportContext $context ): array {
		$color     = is_string( $record['color'] ?? null ) && 1 === preg_match( '/^#[0-9a-fA-F]{6}$/', $record['color'] ) ? strtolower( $record['color'] ) : Campaign::DEFAULT_COLOR;
		$completed = self::utc( $record['completed_at'] ?? null );
		$health    = $record['health'] ?? null;
		$columns   = array(
			'title'               => $this->fit( $context, sanitize_text_field( (string) $record['title'] ), 200, __( 'Campaign titles', 'editorialorbit' ) ),
			'description'         => wp_kses_post( (string) ( $record['description_html'] ?? '' ) ),
			'color'               => $color,
			'start_date'          => self::date( $record['start_date'] ?? null ),
			'end_date'            => self::date( $record['end_date'] ?? null ),
			'owner_id'            => $context->user( self::str( $record['owner_user_source_id'] ?? null ) ),
			'status'              => null === $completed ? Campaign::STATUS_ACTIVE : Campaign::STATUS_COMPLETED,
			'completed_at'        => $completed,
			'inherit_from_parent' => array_key_exists( 'inherit_from_parent', $record ) ? ( empty( $record['inherit_from_parent'] ) ? 0 : 1 ) : 1,
			'created_by'          => $context->run_as(),
		);
		if ( is_int( $health ) ) {
			$columns['health']            = $health > 0 ? CampaignHealth::ON_TRACK : ( $health < 0 ? CampaignHealth::OFF_TRACK : CampaignHealth::AT_RISK );
			$columns['health_manual']     = 1;
			$columns['health_updated_at'] = Dates::now_utc();
		}

		return $columns;
	}

	/**
	 * The local parent, flattened at level five.
	 *
	 * @param array<string, mixed> $record  Record.
	 * @param ImportContext        $context Run.
	 */
	private function parent( array $record, ImportContext $context ): ?Campaign {
		$parent_id = $context->local( 'campaigns', self::str( $record['parent_source_id'] ?? null ) );
		$parent    = null === $parent_id ? null : $this->campaigns->get( $parent_id, true );
		if ( null === $parent ) {
			return null;
		}

		while ( null !== $parent && $parent->depth >= Campaign::MAX_DEPTH ) {
			$parent = null === $parent->parent_id ? null : $this->campaigns->get( $parent->parent_id, true );
		}
		if ( null === $parent || $parent->id !== $parent_id ) {
			/* translators: %s: campaign title. */
			$context->report->notice( sprintf( __( '"%s" was more than five levels deep, so it sits at level five.', 'editorialorbit' ), (string) $record['title'] ) );
		}

		return $parent;
	}

	/**
	 * A date (Y-m-d) or null.
	 *
	 * @param mixed $value Value.
	 */
	private static function date( $value ): ?string {
		return is_string( $value ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ? $value : null;
	}
}
