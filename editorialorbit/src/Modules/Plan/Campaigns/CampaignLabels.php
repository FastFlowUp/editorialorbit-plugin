<?php
/**
 * Labels on campaigns (`eorb_object_terms`, object type `campaign`).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Campaigns;

use EditorialOrbit\Core\Labels\LabelType;
use EditorialOrbit\Core\Labels\LabelTypeRegistry;
use EditorialOrbit\Core\Labels\ObjectTermsRepository;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Input and output are `{label type slug: [term slug, …]}`, as on tasks (rest-api.md §3).
 * Only label types whose object types include `campaign` apply (EO-SET-006).
 *
 * Reads give the labels that apply: while a sub-campaign inherits, its parent's (through
 * CampaignRepository::inheritance_source(), EO-PLAN-024). save() and own_for_many() work on
 * the campaign's own labels, which are kept but not used while it inherits.
 */
class CampaignLabels {

	/**
	 * Label types.
	 *
	 * @var LabelTypeRegistry
	 */
	private LabelTypeRegistry $types;

	/**
	 * Object terms storage.
	 *
	 * @var ObjectTermsRepository
	 */
	private ObjectTermsRepository $terms;

	/**
	 * Campaign storage, for inheritance (null: own labels only).
	 *
	 * @var CampaignRepository|null
	 */
	private ?CampaignRepository $campaigns;

	/**
	 * Build the helper.
	 *
	 * @param LabelTypeRegistry       $types     Label types.
	 * @param ObjectTermsRepository   $terms     Object terms storage.
	 * @param CampaignRepository|null $campaigns Campaign storage, for inheritance.
	 */
	public function __construct( LabelTypeRegistry $types, ObjectTermsRepository $terms, ?CampaignRepository $campaigns = null ) {
		$this->types     = $types;
		$this->terms     = $terms;
		$this->campaigns = $campaigns;
	}

	/**
	 * Resolve the input to term taxonomy IDs per taxonomy, or an error message.
	 *
	 * @param mixed $input `{type slug: term slug[]}`.
	 * @return array<string, list<int>>|string Taxonomy => term taxonomy IDs, or the message.
	 */
	public function resolve( $input ) {
		if ( ! is_array( $input ) ) {
			return __( 'Labels must be a list of terms per label type.', 'editorialorbit' );
		}

		$types = array();
		foreach ( $this->types->all( 'campaign' ) as $type ) {
			$types[ $type->slug ] = $type;
		}

		$out = array();
		foreach ( $input as $slug => $term_slugs ) {
			$type = $types[ (string) $slug ] ?? null;
			if ( ! $type instanceof LabelType ) {
				/* translators: %s: label type slug. */
				return sprintf( __( 'The label type %s doesn\'t apply to campaigns.', 'editorialorbit' ), (string) $slug );
			}

			$term_slugs = is_array( $term_slugs ) ? $term_slugs : array( $term_slugs );
			if ( $type->single_value && count( $term_slugs ) > 1 ) {
				/* translators: %s: label type name. */
				return sprintf( __( '%s takes one value only.', 'editorialorbit' ), $type->name );
			}

			$ids = array();
			foreach ( $term_slugs as $term_slug ) {
				$term = is_string( $term_slug ) ? get_term_by( 'slug', $term_slug, $type->taxonomy ) : false;
				if ( ! $term instanceof WP_Term ) {
					/* translators: 1: term slug, 2: label type name. */
					return sprintf( __( 'There is no %1$s in %2$s.', 'editorialorbit' ), is_scalar( $term_slug ) ? (string) $term_slug : '?', $type->name );
				}
				$ids[] = (int) $term->term_taxonomy_id;
			}

			$out[ $type->taxonomy ] = array_values( array_unique( $ids ) );
		}

		return $out;
	}

	/**
	 * Save resolved labels; taxonomies not in the input keep their terms.
	 *
	 * @param int                      $campaign_id Campaign ID.
	 * @param array<string, list<int>> $resolved    From resolve().
	 */
	public function save( int $campaign_id, array $resolved ): void {
		foreach ( $resolved as $taxonomy => $ids ) {
			$this->terms->set( 'campaign', $campaign_id, $taxonomy, $ids );
		}
	}

	/**
	 * Labels that apply to campaigns (inherited ones while a sub-campaign inherits), as
	 * `{type slug: [{id, slug, name}]}`.
	 *
	 * @param int[] $campaign_ids Campaign IDs.
	 * @return array<int, array<string, list<array{id: int, slug: string, name: string}>>>
	 */
	public function for_many( array $campaign_ids ): array {
		if ( null === $this->campaigns || array() === $campaign_ids ) {
			return $this->own_for_many( $campaign_ids );
		}

		$source_of = array();
		foreach ( $campaign_ids as $campaign_id ) {
			$campaign                        = $this->campaigns->get( (int) $campaign_id );
			$source_of[ (int) $campaign_id ] = null === $campaign ? (int) $campaign_id : $this->campaigns->inheritance_source( $campaign )->id;
		}

		$own = $this->own_for_many( array_values( array_unique( $source_of ) ) );
		$out = array();
		foreach ( $source_of as $campaign_id => $source_id ) {
			if ( isset( $own[ $source_id ] ) ) {
				$out[ $campaign_id ] = $own[ $source_id ];
			}
		}

		return $out;
	}

	/**
	 * A campaign's own labels, as `{type slug: [{id, slug, name}]}`.
	 *
	 * @param int[] $campaign_ids Campaign IDs.
	 * @return array<int, array<string, list<array{id: int, slug: string, name: string}>>>
	 */
	public function own_for_many( array $campaign_ids ): array {
		if ( array() === $campaign_ids ) {
			return array();
		}

		$by_taxonomy = array();
		foreach ( $this->types->all( 'campaign' ) as $type ) {
			$by_taxonomy[ $type->taxonomy ] = $type->slug;
		}

		$out = array();
		foreach ( $this->terms->term_taxonomy_ids_for( 'campaign', $campaign_ids ) as $campaign_id => $tt_ids ) {
			foreach ( $tt_ids as $tt_id ) {
				$term = get_term_by( 'term_taxonomy_id', (int) $tt_id );
				if ( ! $term instanceof WP_Term || ! isset( $by_taxonomy[ $term->taxonomy ] ) ) {
					continue;
				}
				$out[ (int) $campaign_id ][ $by_taxonomy[ $term->taxonomy ] ][] = array(
					'id'   => (int) $term->term_id,
					'slug' => $term->slug,
					'name' => $term->name,
				);
			}
		}

		return $out;
	}

	/**
	 * Make one campaign's own labels those of another, for every label type that applies to
	 * campaigns (types the source has none of are emptied).
	 *
	 * @param int $from_id Campaign whose own labels are copied.
	 * @param int $to_id   Campaign that gets them.
	 */
	public function copy( int $from_id, int $to_id ): void {
		if ( $from_id === $to_id ) {
			return;
		}

		$ids         = $this->terms->term_taxonomy_ids_for( 'campaign', array( $from_id ) )[ $from_id ] ?? array();
		$by_taxonomy = array();
		foreach ( $this->types->all( 'campaign' ) as $type ) {
			$by_taxonomy[ $type->taxonomy ] = array();
		}
		foreach ( $ids as $tt_id ) {
			$term = get_term_by( 'term_taxonomy_id', (int) $tt_id );
			if ( $term instanceof WP_Term && isset( $by_taxonomy[ $term->taxonomy ] ) ) {
				$by_taxonomy[ $term->taxonomy ][] = (int) $tt_id;
			}
		}

		$this->save( $to_id, $by_taxonomy );
	}

	/**
	 * The label types that apply to campaigns, with their terms, for the campaign form.
	 *
	 * @param int $max_terms Most terms per type.
	 * @return list<array{slug: string, name: string, single: bool, required: bool, terms: list<array{slug: string, name: string}>}>
	 */
	public function form_types( int $max_terms = 200 ): array {
		$out = array();
		foreach ( $this->types->all( 'campaign' ) as $type ) {
			$terms = get_terms(
				array(
					'taxonomy'   => $type->taxonomy,
					'hide_empty' => false,
					'number'     => $max_terms,
				)
			);

			$list = array();
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				if ( $term instanceof WP_Term ) {
					$list[] = array(
						'slug' => $term->slug,
						'name' => $term->name,
					);
				}
			}

			$out[] = array(
				'slug'     => $type->slug,
				'name'     => $type->name,
				'single'   => $type->single_value,
				'required' => $type->required,
				'terms'    => $list,
			);
		}

		return $out;
	}

	/**
	 * Remove every label of a campaign.
	 *
	 * @param int $campaign_id Campaign ID.
	 */
	public function forget( int $campaign_id ): void {
		$this->terms->delete_for_object( 'campaign', $campaign_id );
	}
}
