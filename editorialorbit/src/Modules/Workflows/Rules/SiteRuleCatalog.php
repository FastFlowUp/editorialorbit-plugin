<?php
/**
 * RuleCatalog on this site's data (EO-WF-037).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Rules;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Modules\Plan\Labels\TaskLabels;
use EditorialOrbit\Core\Fields\FieldRepository;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Label types and labels (taxonomy terms), WordPress categories, campaigns (Plan Pro), content
 * types, custom fields (Fields) and sites (`eorb_rule_site_names`, filled by the Sites module in
 * M2). Services are resolved when first asked, so a module that is off simply makes its
 * conditions "can't be checked".
 */
final class SiteRuleCatalog implements RuleCatalog {

	/**
	 * Build the catalog.
	 *
	 * @param Container $container The plugin container.
	 */
	public function __construct( private Container $container ) {}

	/**
	 * The name of what a condition tests.
	 *
	 * @param string      $field RuleShape field.
	 * @param string|null $key   Label type slug or custom field key.
	 */
	public function key_name( string $field, ?string $key ): ?string {
		switch ( $field ) {
			case RuleShape::LABEL:
				$type = $this->label_types()[ (string) $key ] ?? null;
				return null === $type ? null : $type->name;
			case RuleShape::FIELD:
				$found = $this->fields()?->find_by_key( (string) $key );
				return null === $found || ! $found->is_active ? null : $found->label;
		}

		return self::field_names()[ $field ] ?? null;
	}

	/**
	 * The name of one value.
	 *
	 * @param string                $field RuleShape field.
	 * @param string|null           $key   Label type slug or custom field key.
	 * @param int|string|float|bool $value The value.
	 */
	public function value_name( string $field, ?string $key, $value ): ?string {
		switch ( $field ) {
			case RuleShape::LABEL:
				$type = $this->label_types()[ (string) $key ] ?? null;
				$term = null === $type ? null : get_term_by( 'slug', (string) $value, $type->taxonomy );
				return $term instanceof WP_Term ? $term->name : null;
			case RuleShape::CATEGORY:
				$term = get_term( (int) $value, 'category' );
				return $term instanceof WP_Term ? $term->name : null;
			case RuleShape::CAMPAIGN:
				$campaign = $this->campaigns()?->get( (int) $value );
				return null === $campaign ? null : $campaign->title;
			case RuleShape::POST_TYPE:
				$object = get_post_type_object( (string) $value );
				return null === $object ? null : (string) $object->labels->singular_name;
			case RuleShape::FIELD:
				return null === $this->key_name( $field, $key ) ? null : ( true === $value ? '1' : (string) $value );
			case RuleShape::SITE:
				$names = self::site_names();
				return $names[ (int) $value ] ?? null;
		}

		return null;
	}

	/**
	 * Sites "Where to publish" can name: site ID → name. Empty until the Sites module (M2).
	 *
	 * @return array<int, string>
	 */
	public static function site_names(): array {
		/**
		 * Filters the sites an "Only when…" rule can name (EO-WF-037): site ID → name. The
		 * Sites module (M2, EO-HUB) fills it; until then site conditions can't be checked and
		 * apply (fail closed).
		 *
		 * @param array<int, string> $names Site ID → name.
		 */
		$names = (array) apply_filters( 'eorb_rule_site_names', array() );

		$out = array();
		foreach ( $names as $id => $name ) {
			if ( (int) $id > 0 && is_scalar( $name ) ) {
				$out[ (int) $id ] = (string) $name;
			}
		}

		return $out;
	}

	/**
	 * The names of the fields that have no key, in the UI's words (R48).
	 *
	 * @return array<string, string>
	 */
	public static function field_names(): array {
		return array(
			RuleShape::LABEL     => __( 'Label', 'editorialorbit' ),
			RuleShape::CATEGORY  => __( 'Category', 'editorialorbit' ),
			RuleShape::CAMPAIGN  => __( 'Campaign', 'editorialorbit' ),
			RuleShape::POST_TYPE => __( 'Content type', 'editorialorbit' ),
			RuleShape::FIELD     => __( 'Custom field', 'editorialorbit' ),
			RuleShape::SITE      => __( 'Where to publish', 'editorialorbit' ),
		);
	}

	/**
	 * Live label types by slug.
	 *
	 * @return array<string, \EditorialOrbit\Core\Labels\LabelType>
	 */
	public function label_types(): array {
		return $this->container->has( TaskLabels::class ) ? $this->container->get( TaskLabels::class )->types() : array();
	}

	/**
	 * Custom fields, when the Fields extension is on.
	 */
	public function fields(): ?FieldRepository {
		return $this->container->has( FieldRepository::class ) ? $this->container->get( FieldRepository::class ) : null;
	}

	/**
	 * Campaigns, when Plan Pro is on.
	 */
	public function campaigns(): ?CampaignRepository {
		return $this->container->has( CampaignRepository::class ) ? $this->container->get( CampaignRepository::class ) : null;
	}
}
