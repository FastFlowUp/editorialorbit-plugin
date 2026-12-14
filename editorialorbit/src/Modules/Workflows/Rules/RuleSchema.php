<?php
/**
 * What the "Only when…" editor can offer, and rules that name deleted things (EO-WF-037).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Rules;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Modules\Plan\Tasks\PostLinker;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * `GET /workflows/rule-schema` (M1-T117's builder reads it): the operators, every field with
 * its keys and values, and `problems`, the steps and reviewer rows of current workflow
 * versions whose rules name something deleted (Settings › Steps shows them as warnings).
 */
final class RuleSchema {

	/**
	 * Most values listed for one field or label type.
	 */
	public const MAX_OPTIONS = 500;

	/**
	 * Build the schema.
	 *
	 * @param SiteRuleCatalog    $catalog   Names and what exists.
	 * @param ConditionEvaluator $evaluator The evaluator.
	 * @param WorkflowRepository $workflows Templates.
	 * @param Container          $container The plugin container.
	 */
	public function __construct(
		private SiteRuleCatalog $catalog,
		private ConditionEvaluator $evaluator,
		private WorkflowRepository $workflows,
		private Container $container
	) {}

	/**
	 * The whole answer.
	 *
	 * @return array<string, mixed>
	 */
	public function get(): array {
		return array(
			'match'          => array(
				array(
					'value' => RuleShape::MATCH_ALL,
					'label' => __( 'All of these', 'editorialorbit' ),
				),
				array(
					'value' => RuleShape::MATCH_ANY,
					'label' => __( 'Any of these', 'editorialorbit' ),
				),
			),
			'max_conditions' => RuleShape::MAX_CONDITIONS,
			'max_values'     => RuleShape::MAX_VALUES,
			'operators'      => self::operators(),
			'fields'         => $this->fields(),
			'problems'       => $this->problems(),
		);
	}

	/**
	 * Operators in the UI's words.
	 *
	 * @return list<array{value: string, label: string, takes: string}>
	 */
	public static function operators(): array {
		return array(
			array(
				'value' => RuleShape::IS,
				'label' => __( 'is', 'editorialorbit' ),
				'takes' => 'one',
			),
			array(
				'value' => RuleShape::IS_NOT,
				'label' => __( 'is not', 'editorialorbit' ),
				'takes' => 'one',
			),
			array(
				'value' => RuleShape::IN,
				'label' => __( 'is any of', 'editorialorbit' ),
				'takes' => 'many',
			),
			array(
				'value' => RuleShape::SET,
				'label' => __( 'is set', 'editorialorbit' ),
				'takes' => 'none',
			),
		);
	}

	/**
	 * Every field: `{field, label, available, keyed, keys?, values?, includes_sub_campaigns?}`.
	 * Keyed fields (label, custom field) list `keys[]` each with its `values[]`.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function fields(): array {
		$names = SiteRuleCatalog::field_names();
		$ops   = array_column( self::operators(), 'value' );
		$out   = array();

		$out[] = array(
			'field'     => RuleShape::LABEL,
			'label'     => $names[ RuleShape::LABEL ],
			'available' => true,
			'keyed'     => true,
			'operators' => $ops,
			'keys'      => $this->label_keys(),
		);
		$out[] = array(
			'field'     => RuleShape::CATEGORY,
			'label'     => $names[ RuleShape::CATEGORY ],
			'available' => true,
			'keyed'     => false,
			'operators' => $ops,
			'values'    => $this->categories(),
		);
		$out[] = array(
			'field'                  => RuleShape::CAMPAIGN,
			'label'                  => $names[ RuleShape::CAMPAIGN ],
			'available'              => null !== $this->catalog->campaigns(),
			'keyed'                  => false,
			'operators'              => $ops,
			'includes_sub_campaigns' => true,
			'values'                 => $this->campaign_values(),
		);
		$out[] = array(
			'field'     => RuleShape::POST_TYPE,
			'label'     => $names[ RuleShape::POST_TYPE ],
			'available' => true,
			'keyed'     => false,
			'operators' => array( RuleShape::IS, RuleShape::IS_NOT, RuleShape::IN ),
			'values'    => $this->post_types(),
		);
		$out[] = array(
			'field'     => RuleShape::FIELD,
			'label'     => $names[ RuleShape::FIELD ],
			'available' => null !== $this->catalog->fields(),
			'keyed'     => true,
			'operators' => $ops,
			'keys'      => $this->field_keys(),
		);

		$sites = SiteRuleCatalog::site_names();
		$list  = array();
		foreach ( $sites as $id => $name ) {
			$list[] = array(
				'value' => $id,
				'label' => $name,
			);
		}
		$out[] = array(
			'field'     => RuleShape::SITE,
			'label'     => $names[ RuleShape::SITE ],
			'available' => array() !== $sites,
			'keyed'     => false,
			'operators' => array( RuleShape::IS, RuleShape::IS_NOT, RuleShape::IN ),
			'values'    => $list,
		);

		return $out;
	}

	/**
	 * Label types with their labels.
	 *
	 * @return list<array{key: string, label: string, values: list<array{value: string, label: string}>}>
	 */
	private function label_keys(): array {
		$out = array();
		foreach ( $this->catalog->label_types() as $slug => $type ) {
			$terms  = get_terms(
				array(
					'taxonomy'   => $type->taxonomy,
					'hide_empty' => false,
					'number'     => self::MAX_OPTIONS,
					'orderby'    => 'name',
				)
			);
			$values = array();
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				if ( $term instanceof WP_Term ) {
					$values[] = array(
						'value' => $term->slug,
						'label' => $term->name,
					);
				}
			}
			$out[] = array(
				'key'    => (string) $slug,
				'label'  => $type->name,
				'values' => $values,
			);
		}

		return $out;
	}

	/**
	 * WordPress categories.
	 *
	 * @return list<array{value: int, label: string}>
	 */
	private function categories(): array {
		$terms = get_terms(
			array(
				'taxonomy'   => 'category',
				'hide_empty' => false,
				'number'     => self::MAX_OPTIONS,
				'orderby'    => 'name',
			)
		);
		$out   = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( $term instanceof WP_Term ) {
				$out[] = array(
					'value' => $term->term_id,
					'label' => $term->name,
				);
			}
		}

		return $out;
	}

	/**
	 * Live campaigns, top-level ones first, with their depth for indenting.
	 *
	 * @return list<array{value: int, label: string, depth: int, parent_id: int|null}>
	 */
	private function campaign_values(): array {
		$repository = $this->catalog->campaigns();
		$out        = array();
		foreach ( null === $repository ? array() : array_slice( $repository->all_live(), 0, self::MAX_OPTIONS ) as $campaign ) {
			$out[] = array(
				'value'     => $campaign->id,
				'label'     => $campaign->title,
				'depth'     => $campaign->depth,
				'parent_id' => $campaign->parent_id,
			);
		}

		return $out;
	}

	/**
	 * Content types that have tasks (the gated post types).
	 *
	 * @return list<array{value: string, label: string}>
	 */
	private function post_types(): array {
		$types = $this->container->has( PostLinker::class ) ? $this->container->get( PostLinker::class )->gated_post_types() : array( 'post' );
		$out   = array();
		foreach ( $types as $type ) {
			$object = get_post_type_object( (string) $type );
			if ( null !== $object ) {
				$out[] = array(
					'value' => (string) $type,
					'label' => (string) $object->labels->singular_name,
				);
			}
		}

		return $out;
	}

	/**
	 * Turned-on custom fields, with their choices as values (empty for free-text fields).
	 *
	 * @return list<array{key: string, label: string, type: string, values: list<array{value: string, label: string}>}>
	 */
	private function field_keys(): array {
		$repository = $this->catalog->fields();
		$out        = array();
		foreach ( null === $repository ? array() : $repository->all() as $field ) {
			if ( ! $field->is_active ) {
				continue;
			}
			$out[] = array(
				'key'    => $field->key,
				'label'  => $field->label,
				'type'   => $field->type,
				'values' => array_map(
					static fn( string $choice ): array => array(
						'value' => $choice,
						'label' => $choice,
					),
					array_values( $field->choices )
				),
			);
		}

		return $out;
	}

	/**
	 * Rules of current workflow versions that name something deleted.
	 *
	 * @return list<array{workflow_id: int, workflow: string, step_key: string, step: string, reviewer_key: string|null, reviewer: string|null, missing: list<string>, message: string}>
	 */
	public function problems(): array {
		$out = array();
		foreach ( $this->workflows->all() as $workflow ) {
			if ( null === $workflow->current_version_id ) {
				continue;
			}
			foreach ( $this->workflows->steps( $workflow->current_version_id ) as $step ) {
				$missing = $this->evaluator->problems( $step->condition );
				if ( array() !== $missing ) {
					$out[] = self::problem( $workflow->id, $workflow->name, $step->step_key, $step->name, null, null, $missing );
				}
				foreach ( (array) $step->reviewers as $reviewer ) {
					$missing = $this->evaluator->problems( $reviewer['condition'] ?? null );
					if ( array() !== $missing ) {
						$out[] = self::problem( $workflow->id, $workflow->name, $step->step_key, $step->name, (string) ( $reviewer['key'] ?? '' ), (string) ( $reviewer['name'] ?? '' ), $missing );
					}
				}
			}
		}

		return $out;
	}

	/**
	 * One warning.
	 *
	 * @param int         $workflow_id  Workflow.
	 * @param string      $workflow     Its name.
	 * @param string      $step_key     Step key.
	 * @param string      $step         Step name.
	 * @param string|null $reviewer_key Reviewer key, null for the step's own rule.
	 * @param string|null $reviewer     Reviewer name.
	 * @param string[]    $missing      What can't be checked.
	 * @return array{workflow_id: int, workflow: string, step_key: string, step: string, reviewer_key: string|null, reviewer: string|null, missing: list<string>, message: string}
	 */
	private static function problem( int $workflow_id, string $workflow, string $step_key, string $step, ?string $reviewer_key, ?string $reviewer, array $missing ): array {
		$words = array(
			RuleShape::LABEL     => __( 'a label', 'editorialorbit' ),
			RuleShape::CATEGORY  => __( 'a category', 'editorialorbit' ),
			RuleShape::CAMPAIGN  => __( 'a campaign', 'editorialorbit' ),
			RuleShape::POST_TYPE => __( 'a content type', 'editorialorbit' ),
			RuleShape::FIELD     => __( 'a custom field', 'editorialorbit' ),
			RuleShape::SITE      => __( 'a site', 'editorialorbit' ),
		);
		$thing = $words[ explode( ' ', $missing[0] )[0] ] ?? __( 'something', 'editorialorbit' );

		$message = null === $reviewer_key
			/* translators: %s: what was deleted, e.g. "a label". */
			? sprintf( __( 'A rule uses %s that was deleted. The step always runs until you fix it.', 'editorialorbit' ), $thing )
			/* translators: %s: what was deleted, e.g. "a label". */
			: sprintf( __( 'A rule uses %s that was deleted. The reviewer is always asked until you fix it.', 'editorialorbit' ), $thing );

		return array(
			'workflow_id'  => $workflow_id,
			'workflow'     => $workflow,
			'step_key'     => $step_key,
			'step'         => $step,
			'reviewer_key' => $reviewer_key,
			'reviewer'     => $reviewer,
			'missing'      => $missing,
			'message'      => $message,
		);
	}
}
