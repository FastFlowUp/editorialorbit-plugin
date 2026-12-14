<?php
/**
 * Question-style operations charts with a label picker (EO-ANA-016, R42).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Reports;

use EditorialOrbit\Core\Labels\LabelType;
use EditorialOrbit\Core\Labels\LabelTypeRepository;
use EditorialOrbit\Core\Refs;
use EditorialOrbit\Core\Rest\RestError;

defined( 'ABSPATH' ) || exit;

/**
 * "How much content did we produce for each [label type]?" (`produced_per_label`) and "What
 * content was produced for [label type]:[value]?" (`produced_for_value`). Every label type
 * that applies to tasks or posts is offered without configuration (TC-ANA-016c).
 */
class QuestionCharts {

	public const QUESTIONS = array( 'produced_per_label', 'produced_for_value' );

	/**
	 * Build the charts.
	 *
	 * @param OpsReportsRepository $repository  Reads.
	 * @param LabelTypeRepository  $label_types Label types.
	 */
	public function __construct( private OpsReportsRepository $repository, private LabelTypeRepository $label_types ) {}

	/**
	 * Label types for the picker: `[{id, slug, name}]`.
	 *
	 * @return list<array{id: int, slug: string, name: string}>
	 */
	public function label_types(): array {
		$out = array();
		foreach ( $this->label_types->all() as $type ) {
			if ( null !== $type->deleted_at ) {
				continue;
			}
			$out[] = array(
				'id'   => $type->id,
				'slug' => $type->slug,
				'name' => $type->name,
			);
		}

		return $out;
	}

	/**
	 * Answer a question.
	 *
	 * @param string        $question   `produced_per_label` or `produced_for_value`.
	 * @param string        $label_type Label type slug or ID.
	 * @param int           $term       term_taxonomy ID (for `produced_for_value`).
	 * @param ReportFilters $filters    Filters.
	 * @return array<string, mixed>
	 * @throws RestError `400` for an unknown question, label type or value.
	 */
	public function answer( string $question, string $label_type, int $term, ReportFilters $filters ): array {
		if ( ! in_array( $question, self::QUESTIONS, true ) ) {
			throw new RestError( 'rest_invalid_param', __( 'Choose a question.', 'editorialorbit' ), 400, array( 'params' => array( 'question' => __( 'Choose a question.', 'editorialorbit' ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON message, not HTML.
		}

		$type = $this->find_type( $label_type );
		if ( null === $type ) {
			throw new RestError( 'rest_invalid_param', __( 'Choose a label type.', 'editorialorbit' ), 400, array( 'params' => array( 'label_type' => __( 'Choose a label type.', 'editorialorbit' ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON message, not HTML.
		}

		$base = array(
			'question'   => $question,
			'label_type' => array(
				'id'   => $type->id,
				'slug' => $type->slug,
				'name' => $type->name,
			),
		);

		if ( 'produced_per_label' === $question ) {
			$rows = array();
			foreach ( $this->repository->produced_per_term( $filters, $type->taxonomy ) as $row ) {
				$term_object = get_term_by( 'term_taxonomy_id', $row['term_taxonomy_id'], $type->taxonomy );
				$rows[]      = array(
					'term'  => $row['term_taxonomy_id'],
					'label' => $term_object instanceof \WP_Term ? $term_object->name : '',
					'count' => $row['count'],
				);
			}

			return $base + array(
				'rows'  => $rows,
				'empty' => array() === $rows,
			);
		}

		$term_object = $term > 0 ? get_term_by( 'term_taxonomy_id', $term, $type->taxonomy ) : false;
		if ( ! $term_object instanceof \WP_Term ) {
			throw new RestError( 'rest_invalid_param', __( 'Choose a value.', 'editorialorbit' ), 400, array( 'params' => array( 'term' => __( 'Choose a value.', 'editorialorbit' ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON message, not HTML.
		}

		$scoped = $filters->with_labels( array( $term ) );

		$tasks = array();
		foreach ( $this->repository->published( $scoped ) as $row ) {
			$tasks[] = array(
				'id'           => $row['id'],
				'ref'          => Refs::task( $row['id'] ),
				'title'        => $row['title'],
				'post_id'      => $row['post_id'],
				'published_at' => ReportFilters::utc_to_site_day( $row['published_at'] ),
			);
		}

		return $base + array(
			'term'  => array(
				'id'    => $term,
				'label' => $term_object->name,
			),
			'tasks' => array_reverse( $tasks ),
			'empty' => array() === $tasks,
		);
	}

	/**
	 * A label type by slug or ID.
	 *
	 * @param string $key Slug or ID.
	 */
	private function find_type( string $key ): ?LabelType {
		foreach ( $this->label_types->all() as $type ) {
			if ( null === $type->deleted_at && ( $type->slug === $key || (string) $type->id === $key ) ) {
				return $type;
			}
		}

		return null;
	}
}
